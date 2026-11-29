#!/usr/bin/env python3
#
# SynapseMail
# Copyright (c) 2026 SynapseCyber.io.
# Developed by Milad Ahmadipour (https://milad.io).
#
# This file is part of SynapseMail, which is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by the Free Software Foundation,
# either version 3 of the License, or (at your option) any later version. It is distributed WITHOUT
# ANY WARRANTY; see the GNU General Public License for details: https://www.gnu.org/licenses/
#
# SPDX-License-Identifier: GPL-3.0-or-later
#
# Component and source manifest of a built SynapseMail image (docker/SOURCE.md): the base image, PHP, and every
# Debian package with its source package, copyright file and Debian snapshot link, as Markdown and as a CycloneDX 1.5
# SBOM of the operating system packages (the application has its own SBOM, from the release zip). One run per
# architecture of the image; the file names end in it (amd64, arm64), as on the GitHub release page.
#   python3 tools/docker-manifest.py <image> <version> <output dir>
import hashlib, json, os, subprocess, sys, urllib.parse

if len(sys.argv) != 4:
    sys.exit('usage: docker-manifest.py <image> <version> <output dir>')
image, version, outdir = sys.argv[1:]
run = lambda *a: subprocess.run(a, check=True, capture_output=True, text=True).stdout
info = json.loads(run('docker', 'image', 'inspect', image))[0]
arch = info.get('Architecture') or 'unknown'
script = r'''set -e
cat /usr/local/share/synapsemail/BASE-IMAGE
echo ===
cat /usr/local/share/synapsemail/os-packages.tsv
echo ===
. /etc/os-release; echo "$ID $VERSION_ID $VERSION_CODENAME"
echo ===
for p in $(cut -f1 /usr/local/share/synapsemail/os-packages.tsv | sed 's/:.*//'); do
  f=/usr/share/doc/$p/copyright
  if [ -f "$f" ]; then printf '%s\t%s\t%s\n' "$p" "$f" "$(grep -h '^License:' "$f" | sed 's/^License: *//' | sort -u | tr '\n' ';')"; else printf '%s\t-\t\n' "$p"; fi
done
echo ===
test -f /usr/local/share/synapsemail/SOURCE.md && echo source-notice
for f in LICENSE THIRD-PARTY-LICENSES.md NOTICE.md COPYRIGHT.md licenses/README.md licenses/SOURCE.md; do test -f /var/www/synapsemail/$f && echo "app $f"; done
'''
base, pk, osr, cr, legal = run('docker', 'run', '--rm', '--entrypoint', 'sh', image, '-c', script).split('===\n')
base = dict(l.split(' ', 1) for l in base.strip().splitlines())
osid, osver, codename = osr.split()
copyright = {l.split('\t')[0]: l.split('\t')[1:] for l in cr.strip().splitlines()}
rows = []
for l in pk.strip().splitlines():
    name, ver, src, srcver, arch = l.split('\t')
    src = src or name
    srcver = srcver or ver
    short = name.split(':')[0]
    cf, lic = copyright.get(short, ['-', ''])
    rows.append(dict(name=name, version=ver, source=src, source_version=srcver, arch=arch, copyright=cf,
                     licences=[x for x in lic.split(';') if x],
                     snapshot=f'https://snapshot.debian.org/package/{urllib.parse.quote(src)}/{urllib.parse.quote(srcver)}/'))
os.makedirs(outdir, exist_ok=True)
digests = info.get('RepoDigests') or []
md = [f'# SynapseMail {version} Docker image: components and sources', '',
      f'- Image: `{image}` (image id `{info["Id"]}`){", repo digest `" + digests[0] + "`" if digests else ", not pushed (local build)"}',
      f'- Base image: `{base.get("base-image", "?")}`', f'- PHP: `{base.get("php", "?")}`',
      f'- Operating system: {osid} {osver} ({codename})', f'- Debian packages: {len(rows)}',
      f'- Legal and source files in the image: {", ".join(l for l in legal.strip().splitlines())}', '',
      'Source of each package: the Debian snapshot link (all versions stay there), or `apt-get source <source>=<version>`.',
      'Licences: the `License:` fields of the package copyright file (Debian short names, not SPDX ids).', '',
      '| Package | Version | Arch | Source package | Source version | Copyright file | Licences | Source |', '|---|---|---|---|---|---|---|---|']
for r in rows:
    md.append(f"| {r['name']} | {r['version']} | {r['arch']} | {r['source']} | {r['source_version']} | `{r['copyright']}` | "
              f"{', '.join(r['licences']) or 'see copyright file'} | {r['snapshot']} |")
open(os.path.join(outdir, f'SynapseMail_v{version}_docker-manifest-{arch}.md'), 'w').write('\n'.join(md) + '\n')

comps = []
for r in sorted(rows, key=lambda r: r['name']):
    c = {'type': 'library', 'bom-ref': f"deb:{r['name']}@{r['version']}", 'name': r['name'], 'version': r['version'],
         'purl': f"pkg:deb/{osid}/{urllib.parse.quote(r['name'].split(':')[0])}@{urllib.parse.quote(r['version'])}?arch={r['arch']}&distro={osid}-{osver}",
         'externalReferences': [{'type': 'distribution', 'url': r['snapshot']}],
         'properties': [{'name': 'debian:source', 'value': r['source']}, {'name': 'debian:source-version', 'value': r['source_version']},
                        {'name': 'debian:copyright-file', 'value': r['copyright']}]}
    if r['licences']:
        c['licenses'] = [{'license': {'name': l}} for l in r['licences']]
    comps.append(c)
h = hashlib.sha256(('synapsemail-docker-sbom|' + version + '|' + arch + '|' + info['Id']).encode()).hexdigest()
uuid = f'{h[:8]}-{h[8:12]}-5{h[13:16]}-{(int(h[16], 16) & 3 | 8):x}{h[17:20]}-{h[20:32]}'
bom = {'bomFormat': 'CycloneDX', 'specVersion': '1.5', 'serialNumber': 'urn:uuid:' + uuid, 'version': 1,
       'metadata': {'tools': {'components': [{'type': 'application', 'name': 'tools/docker-manifest.py', 'version': version}]},
                    'component': {'type': 'container', 'bom-ref': f'synapsemail-image@{version}', 'name': 'synapsemail', 'version': version,
                                  'hashes': [{'alg': 'SHA-256', 'content': info['Id'].split(':', 1)[1]}],
                                  'properties': [{'name': 'synapsemail:base-image', 'value': base.get('base-image', '')},
                                                 {'name': 'synapsemail:php', 'value': base.get('php', '')},
                                                 {'name': 'synapsemail:scope', 'value': 'operating system packages of the image; the application is described by SynapseMail_v' + version + '.sbom.json'}]}},
       'components': comps,
       'dependencies': [{'ref': f'synapsemail-image@{version}', 'dependsOn': [c['bom-ref'] for c in comps]}]}
open(os.path.join(outdir, f'SynapseMail_v{version}_docker-os-{arch}.sbom.json'), 'w').write(json.dumps(bom, indent=2) + '\n')
print(f'docker manifest ({arch}): {len(rows)} Debian packages, base {base.get("base-image", "?")}')
