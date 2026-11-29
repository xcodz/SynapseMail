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

The complete source code of each release is in https://github.com/xcodz/SynapseMail at the release tag. Each release
also has a corresponding-source file next to the release zip with the SynapseMail source and the source archives of
the bundled third-party code. `licenses/SOURCE.md` in the package lists every minified or compiled file, its source
and how it is built.

The official Docker image is built from `docker/Dockerfile` on the official `php:8.3-apache` image (Debian), pinned
by digest. `docker/SOURCE.md` explains how to get the source of its operating system packages; the image carries
the same file at `/usr/local/share/synapsemail/SOURCE.md` and the list of its packages next to it.

## Third-party notices

Third-party components keep their own copyright notices and licences. `THIRD-PARTY-LICENSES.md` lists every bundled
component with the place of its licence text: either the `licenses/` folder of the package (with an index in
`licenses/README.md`) or the licence file the component ships with (for example most PHP packages in `vendor/`).
One component has no licence statement from its supplier: the TinyMCE language packs in
`program/js/tinymce/langs/` (see `THIRD-PARTY-LICENSES.md`).

## Trademarks

"SynapseMail" and "SynapseCyber" and their logos are names of the SynapseMail project. The software licence does
not grant rights in them; see `TRADEMARK.md`. "Roundcube" is a name of the Roundcube project.
