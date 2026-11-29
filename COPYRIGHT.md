# Copyright

SynapseMail is a webmail distribution: Roundcube Webmail, kept unmodified except for the few files listed below,
plus SynapseMail's own plugins, skin, installer, admin panel and tooling. Each part keeps its own copyright holders
and licence.

## SynapseMail code

- **Copyright notice:** Copyright (c) 2026 SynapseCyber.io
- **Author:** Milad Ahmadipour (https://milad.io), creator and maintainer of SynapseMail.
- **Licence:** GNU General Public License, version 3 or (at your option) any later version
  (`GPL-3.0-or-later`, full text in `LICENSE`), with the additional permission for plugins and skins in
  `LICENSE-ADDITIONAL-PERMISSION.md`.
- **Scope:** files that carry the SynapseMail header, including:
  - `app/plugins/synapse_core`, `app/plugins/synapse_editor` (SynapseMail code only, see below),
    `app/plugins/synapse_preview`, `app/plugins/synapse_demo`;
  - `app/skins/synapse` (except `app/skins/synapse/vendor`);
  - `app/config/config.inc.php`, `app/public_html/install.php`, `app/public_html/admin.php`, `app/.htaccess`,
    `app/INSTALL-SYNAPSEMAIL.txt`;
  - `editor/src`, `docker/`, `whm-plugin/`, `repo-site/`, `tools/`, `docs/`, `.github/` and the repository's
    Markdown documents.
- **Years:** the first SynapseMail release and the current files date from 2026.

Before version 3.6.1, SynapseMail's own code was published under the Creative Commons
Attribution-NonCommercial-NoDerivatives 4.0 International licence. Copies of those earlier releases were received
under that licence. From version 3.6.1, SynapseMail's own code is published under GPL-3.0-or-later.

## Contributors

The git history of this repository is the record of who wrote what. Every contributor keeps the copyright in their
own contribution and licenses it under the project's licence (see `CONTRIBUTING.md`). Contributors may add their
own copyright line to files they substantially change.

## Roundcube Webmail

- **Copyright:** The Roundcube Dev Team and Kolab Systems AG, and the individual authors named in the files.
- **Licence:** GPL-3.0-or-later with an exception for skins and plugins (see `app/README-ROUNDCUBE.md`,
  `app/docs/LICENSE.md` and https://roundcube.net/license/).
- **Version:** 1.7.7 (https://github.com/roundcube/roundcubemail).
- **Files SynapseMail changes:** `app/public_html/.htaccess` (favicon path, admin route), and Roundcube's Composer
  files (`app/composer.json`, `app/composer.lock`, `app/vendor/composer/`) for the dependency changes below.
  Roundcube's `README.md` is shipped as `app/README-ROUNDCUBE.md`. Not shipped: Roundcube's own installer
  (`installer/`, `public_html/installer.php`), the `database_attachments` and `redundant_attachments` plugins and the
  `roundcube/rtf-html-php` library; `pear/net_socket` comes from a newer upstream commit (see
  `THIRD-PARTY-LICENSES.md`). These changes stay under Roundcube's licence.
- The Elastic skin (`app/skins/elastic`) is licensed by its authors under CC BY-SA 3.0.

## Third-party components

Libraries, fonts and icons bundled with SynapseMail or with Roundcube belong to their authors. They are listed with
their licences in `THIRD-PARTY-LICENSES.md`.

## Copyright and maintainership

Holding copyright in code and maintaining the project are different things. The maintainers decide what is merged
and released (see `GOVERNANCE.md`); they do not own code that others contributed. The names "SynapseMail" and
"SynapseCyber" and their logos are covered by `TRADEMARK.md`, not by the software licence.
