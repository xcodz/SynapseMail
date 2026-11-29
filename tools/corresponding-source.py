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
# Builds the corresponding-source package of a release: the SynapseMail source of <commit> (git archive) plus every
# archive in tools/corresponding-source.lock, each checked against its SHA-256. Same commit and cache give the same
# file. Attach the result to the GitHub release next to the zip (app/licenses/SOURCE.md promises it there).
#   python3 tools/corresponding-source.py <commit> <version> <cache dir> <output .tar>
import gzip, hashlib, io, os, subprocess, sys, tarfile, urllib.request

if len(sys.argv) != 5:
    sys.exit('usage: corresponding-source.py <commit> <version> <cache dir> <output .tar>')
commit, version, cache, out = sys.argv[1:]
root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
git = lambda *a: subprocess.run(['git', '-C', root, *a], check=True, capture_output=True).stdout
commit = git('rev-parse', '--verify', commit + '^{commit}').decode().strip()
mtime = int(git('show', '-s', '--format=%ct', commit))
lock = git('show', f'{commit}:tools/corresponding-source.lock').decode()
source_md = git('show', f'{commit}:app/licenses/SOURCE.md')

files = []  # (path in package, bytes)
for line in lock.splitlines():
    if not line.strip() or line.startswith('#'):
        continue
    sha, path, url = line.split('  ', 2)
    cached = os.path.join(cache, path)
    data = open(cached, 'rb').read() if os.path.isfile(cached) else None
    if data is None or hashlib.sha256(data).hexdigest() != sha:
        with urllib.request.urlopen(url, timeout=120) as r:
            data = r.read()
        if hashlib.sha256(data).hexdigest() != sha:
            sys.exit(f'checksum mismatch: {path} from {url}')
        os.makedirs(os.path.dirname(cached), exist_ok=True)
        open(cached, 'wb').write(data)
    files.append((path, data))

prefix = f'SynapseMail-{version}'
src = gzip.compress(git('archive', '--format=tar', f'--prefix={prefix}/', commit), compresslevel=9, mtime=0)
files.append((f'synapsemail/{prefix}-source.tar.gz', src))
files.append(('tools/corresponding-source.lock', lock.encode()))
files.append(('SOURCE.md', source_md))
files.append(('COMMIT', (commit + '\n').encode()))
files.sort()
sums = ''.join(f'{hashlib.sha256(d).hexdigest()}  {p}\n' for p, d in files)
files.append(('SHA256SUMS', sums.encode()))

top = f'{prefix}-corresponding-source'
with tarfile.open(out, 'w', format=tarfile.PAX_FORMAT) as t:
    for p, d in files:
        i = tarfile.TarInfo(f'{top}/{p}')
        i.size, i.mtime, i.mode, i.uid, i.gid, i.uname, i.gname = len(d), mtime, 0o644, 0, 0, '', ''
        t.addfile(i, io.BytesIO(d))
print(f'corresponding source: {len(files)} files, commit {commit[:12]} -> {out}')
