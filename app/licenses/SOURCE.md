# Corresponding source

The SynapseMail release package contains minified and compiled files. This page says where the source of each one
is and how it is built.

## Where to get it

Each release on https://github.com/xcodz/SynapseMail/releases has a file
`SynapseMail-<version>-corresponding-source.tar` next to the release zip. It contains:

- `synapsemail/SynapseMail-<version>-source.tar.gz`: the complete SynapseMail source of the release commit (also
  available as the release tag in the repository);
- `upstream/`: the source archives of Roundcube Webmail 1.7.7, TinyMCE 5.10.9, OpenPGP.js 6.3.0 and the other
  archives listed in `tools/corresponding-source.lock`;
- `npm/`: the npm packages compiled into the three JavaScript bundles below, exactly as pinned by their lock files;
- `SHA256SUMS` and `COMMIT`.

`tools/corresponding-source.py` in the source rebuilds that file from the release commit and checks every archive
against the SHA-256 in `tools/corresponding-source.lock`.

## Minified and compiled files

| Shipped file | Licence | Source | Build |
|---|---|---|---|
| `plugins/synapse_editor/lexical.bundle.js` | GPL-3.0-or-later (SynapseMail code) and MIT (Lexical, Preact Signals) | `editor/` in the SynapseMail source; libraries in `npm/synapsemail-editor/` | `cd editor && npm ci && npm run build` (esbuild 0.28.2) |
| `plugins/markdown_editor/markdown_editor.min.js` | GPL-3.0-or-later (Roundcube) and MIT, BSD-2-Clause (libraries) | `plugins/markdown_editor/` in `upstream/roundcubemail-1.7.7-src.tar.gz`; libraries in `npm/roundcube-markdown-editor/` | `npm ci && npm run build-js` in that folder |
| `plugins/enigma/openpgp.min.js` | LGPL-3.0-or-later (bundled parts MIT, Unlicense) | `upstream/openpgpjs-6.3.0-src.tar.gz`; bundled libraries in `npm/openpgp/` | `npm ci && npm run build` gives `dist/openpgp.min.js`; Roundcube's `bin/install-jsdeps.sh` adds the licence comment at the top |
| `program/js/tinymce/` | LGPL-2.1-only | `upstream/tinymce-5.10.9-src.tar.gz` (the TypeScript source, `modules/tinymce`); `upstream/tinymce-5.10.9.tgz` has the same minified files plus unminified `tinymce.js` and plugin files | the TinyMCE repository's build at tag 5.10.9 |
| `program/js/tinymce/langs/` | not stated by the supplier | `upstream/tinymce-langs-5.zip` | none (plain JavaScript) |
| Roundcube's `*.min.js` (for example `program/js/app.min.js`) | GPL-3.0-or-later | the unminified file next to it, and `upstream/roundcubemail-1.7.7-src.tar.gz` | Roundcube's `bin/jsshrink.sh` |
| `skins/elastic/styles/*.min.css` | CC-BY-SA-3.0 | the `.less` files next to them | `make` in `skins/elastic` (Less) |

Checks made for SynapseMail 3.6.1: the editor bundle and the markdown editor bundle rebuild byte-identical from these
sources; the OpenPGP.js build is identical apart from the build date in its first comment line; the shipped TinyMCE
files (except `langs/`) are byte-identical to the npm package; the shipped TinyMCE language files are byte-identical
to `upstream/tinymce-langs-5.zip`.

Bootstrap, Popper.js, jQuery, jQuery UI, MiniColors, CodeMirror, Less.js, anime.js, qrcode-generator and Lucide are
MIT, ISC or Apache-2.0 files; their source repositories and versions are named in the licence files in this folder.

## Docker image

The corresponding source of the operating system packages in the official Docker image is described in
`docker/SOURCE.md` in the SynapseMail source and in `/usr/local/share/synapsemail/SOURCE.md` inside the image.
