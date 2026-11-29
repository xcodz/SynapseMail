# Notices

SynapseMail
Copyright (c) 2026 SynapseCyber.io. Developed by Milad Ahmadipour (https://milad.io).

SynapseMail is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any
later version, with the additional permission in `LICENSE-ADDITIONAL-PERMISSION.md`.

SynapseMail is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more
details. You should have received a copy of the GNU General Public License along with SynapseMail (the file
`LICENSE`). If not, see https://www.gnu.org/licenses/.

## Built on Roundcube Webmail

SynapseMail is built on Roundcube Webmail 1.7.7, Copyright (C) The Roundcube Dev Team and Kolab Systems AG,
licensed under the GNU General Public License version 3 or any later version, with exceptions for skins and
plugins. See `app/README-ROUNDCUBE.md` and https://roundcube.net/license/.

## Source code

The complete source code of each release is in https://github.com/xcodz/SynapseMail at the release tag.
Minified files in the package come from these sources:

- `app/plugins/synapse_editor/lexical.bundle.js`: built from `editor/` (SynapseMail code, Lexical and Preact
  Signals) with the command in `editor/package.json`.
- Roundcube's minified files: the sources ship next to them (for example `app.js` and `app.min.js`) or in the
  Roundcube repository at the matching version.
- Bundled third-party files: see the source repositories in `THIRD-PARTY-LICENSES.md`.

The official Docker image is built from `docker/Dockerfile` on the official `php:8.3-apache` image (Debian). Its
PHP, Apache and Debian packages are under their own licences; their sources are published by the PHP project, the
Apache Software Foundation and Debian (https://sources.debian.org/).

## Third-party notices

Third-party components keep their own copyright notices and licences. They are listed in
`THIRD-PARTY-LICENSES.md`, and their licence texts ship next to them:

- Lexical: `app/plugins/synapse_editor/LEXICAL-LICENSE.txt` (MIT, Meta Platforms, Inc. and affiliates)
- Preact Signals: `app/plugins/synapse_editor/PREACT-SIGNALS-LICENSE.txt` (MIT, Preact Team)
- Lucide, anime.js, qrcode-generator and the Inter, IBM Plex Mono and Barlow Condensed fonts:
  `app/skins/synapse/vendor/licenses/`
- Roundcube's libraries: `app/vendor/*/` and the files named in `THIRD-PARTY-LICENSES.md`

## Trademarks

"SynapseMail" and "SynapseCyber" and their logos are names of the SynapseMail project. The software licence does
not grant rights in them; see `TRADEMARK.md`. "Roundcube" is a name of the Roundcube project.
