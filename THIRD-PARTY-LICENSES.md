# Third-party licences

SynapseMail's own code is GPL-3.0-or-later (`LICENSE`). Everything listed here belongs to its authors and keeps its
own licence. Paths are relative to the package root (`app/` in the source repository). Licence identifiers follow
SPDX (https://spdx.org/licenses/). This list was checked for SynapseMail 3.6.1 and Roundcube Webmail 1.7.7.

## Bundled by SynapseMail

| Component | Version | Path | Source | Licence | Licence text |
|---|---|---|---|---|---|
| Lexical (lexical and @lexical packages) | 0.52.0 | `plugins/synapse_editor/lexical.bundle.js` | https://github.com/facebook/lexical | MIT | `plugins/synapse_editor/LEXICAL-LICENSE.txt` |
| @preact/signals-core | 1.14.4 | inside `plugins/synapse_editor/lexical.bundle.js` | https://github.com/preactjs/signals | MIT | `plugins/synapse_editor/PREACT-SIGNALS-LICENSE.txt` |
| Lucide (with icons from Feather) | 0.468.0 | `skins/synapse/vendor/lucide.min.js`; icon paths in the WHM plugin | https://github.com/lucide-icons/lucide | ISC (Feather parts MIT) | `skins/synapse/vendor/licenses/lucide-ISC.txt`; WHM: `LICENSE-LUCIDE.txt` |
| anime.js | 3.2.1 | `skins/synapse/vendor/anime.min.js` | https://github.com/juliangarnier/anime | MIT | `skins/synapse/vendor/licenses/animejs-MIT.md` |
| qrcode-generator | 1.4.4 | `skins/synapse/vendor/qrcode.js` | https://github.com/kazuhikoarase/qrcode-generator | MIT | `skins/synapse/vendor/licenses/qrcode-generator-MIT.txt` |
| Inter font | Fontsource 5.3.0 | `skins/synapse/vendor/fonts/inter-*` | https://github.com/rsms/inter | OFL-1.1 | `skins/synapse/vendor/licenses/font-inter-OFL.txt` |
| IBM Plex Mono font | Fontsource 5.3.0 | `skins/synapse/vendor/fonts/ibm-plex-mono-*` | https://github.com/IBM/plex | OFL-1.1 | `skins/synapse/vendor/licenses/font-ibm-plex-mono-OFL.txt` |
| Barlow Condensed font | Fontsource 5.3.0 | `skins/synapse/vendor/fonts/barlow-condensed-*` | https://github.com/jpt/barlow | OFL-1.1 | `skins/synapse/vendor/licenses/font-barlow-condensed-OFL.txt` |

The editor bundle is built from `editor/` in the source repository (see `NOTICE.md`). Build tools (esbuild) are not
shipped.

## Roundcube Webmail and what it ships

| Component | Version | Path | Source | Licence | Licence text |
|---|---|---|---|---|---|
| Roundcube Webmail (core, bundled plugins) | 1.7.7 | everything not listed in `SYNAPSEMAIL-FILES.txt` | https://github.com/roundcube/roundcubemail | GPL-3.0-or-later with an exception for skins and plugins | `docs/LICENSE.md`, `README-ROUNDCUBE.md` |
| Elastic skin | 1.7.7 | `skins/elastic` (shipped, not used by the SynapseMail skin) | Roundcube | CC-BY-SA-3.0 | https://creativecommons.org/licenses/by-sa/3.0/ (named in `skins/elastic/meta.json`) |
| jQuery | 3.7.1 | `program/js/jquery.min.js` | https://github.com/jquery/jquery | MIT | in the file banner |
| TinyMCE | 5.10.9 | `program/js/tinymce` | https://github.com/tinymce/tinymce | LGPL-2.1 | https://www.gnu.org/licenses/old-licenses/lgpl-2.1.html (not shipped upstream) |
| jQuery UI | 1.13.2 | `plugins/jqueryui/js` | https://github.com/jquery/jquery-ui | MIT | named in the file banner |
| jQuery MiniColors | as shipped by Roundcube | `plugins/jqueryui/js/jquery.minicolors.min.js` | https://github.com/claviska/jquery-minicolors | MIT | named in the file banner |
| Tagedit | as shipped by Roundcube | `plugins/jqueryui/js/jquery.tagedit.js` | Roundcube | MIT | in the file header |
| CodeMirror 5 | 5.58.3 | `plugins/managesieve/codemirror` | https://github.com/codemirror/codemirror5 | MIT | named in the file header |
| OpenPGP.js | 6.3.0 | `plugins/enigma/openpgp.min.js` | https://github.com/openpgpjs/openpgpjs | LGPL-3.0-or-later | notice in the file header |
| markdown_editor bundle | Roundcube 1.7.7 | `plugins/markdown_editor/markdown_editor.min.js` | Roundcube | GPL-3.0-or-later (Roundcube); bundled npm packages under their own licences | not shipped upstream |
| Bootstrap | 4.5.3 | `skins/elastic/deps` | https://github.com/twbs/bootstrap | MIT | named in the file banner |
| Less.js | 4.6.0 | `skins/elastic/deps/less.min.js` | https://github.com/less/less.js | Apache-2.0 | https://www.apache.org/licenses/LICENSE-2.0 (not shipped upstream) |
| Font Awesome Free fonts | 5.9.0 | `skins/elastic/fonts/fa-*` | https://github.com/FortAwesome/Font-Awesome | OFL-1.1 | not shipped upstream |
| Roboto font | v29 | `skins/elastic/fonts/roboto-*` | https://github.com/googlefonts/roboto | Apache-2.0 | not shipped upstream |

### PHP packages (`vendor/`, from Roundcube's `composer.lock`)

| Package | Version | Licence | Licence text |
|---|---|---|---|
| bacon/bacon-qr-code | 3.1.1 | BSD-2-Clause | `vendor/bacon/bacon-qr-code/LICENSE` |
| dasprid/enum | 1.0.7 | BSD-2-Clause | `vendor/dasprid/enum/LICENSE` |
| dflydev/dot-access-data | 3.0.3 | MIT | `vendor/dflydev/dot-access-data/LICENSE` |
| guzzlehttp/guzzle | 7.17.0 | MIT | `vendor/guzzlehttp/guzzle/LICENSE` |
| guzzlehttp/promises | 2.6.2 | MIT | `vendor/guzzlehttp/promises/LICENSE` |
| guzzlehttp/psr7 | 2.13.6 | MIT | `vendor/guzzlehttp/psr7/LICENSE` |
| kolab/net_ldap3 | 1.1.5 | GPL-3.0-or-later | `vendor/kolab/net_ldap3/LICENSE` |
| league/commonmark | 2.10.7 | BSD-3-Clause | `vendor/league/commonmark/LICENSE` |
| league/config | 1.2.0 | BSD-3-Clause | `vendor/league/config/LICENSE.md` |
| masterminds/html5 | 2.9.0 | MIT | `vendor/masterminds/html5/LICENSE.txt` |
| mlocati/ip-lib | 1.22.1 | MIT | `vendor/mlocati/ip-lib/LICENSE.txt` |
| nette/schema | 1.4.0 | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only (used under BSD-3-Clause) | `vendor/nette/schema/license.md` |
| nette/utils | 4.0.11 | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only (used under BSD-3-Clause) | `vendor/nette/utils/license.md` |
| pear/auth_sasl | 1.2.0 | BSD-3-Clause | not shipped upstream |
| pear/console_getopt | 1.4.3 | BSD-2-Clause | `vendor/pear/console_getopt/LICENSE` |
| pear/crypt_gpg | 1.7.0 | LGPL-2.1-or-later | `vendor/pear/crypt_gpg/LICENSE` |
| pear/mail_mime | 1.11.1 | BSD-3-Clause | not shipped upstream |
| pear/net_ldap2 | 2.3.0 | LGPL-3.0 | `vendor/pear/net_ldap2/LICENSE` |
| pear/net_sieve | 1.5.0 | BSD-2-Clause | not shipped upstream |
| pear/net_smtp | 1.12.2 | BSD-2-Clause | `vendor/pear/net_smtp/LICENSE` |
| pear/net_socket | 1.2.2 | PHP-2.02 | not shipped upstream |
| pear/pear-core-minimal | 1.10.18 | BSD-3-Clause | not shipped upstream |
| pear/pear_exception | 1.0.2 | BSD-2-Clause | `vendor/pear/pear_exception/LICENSE` |
| psr/event-dispatcher | 1.0.0 | MIT | `vendor/psr/event-dispatcher/LICENSE` |
| psr/http-client | 1.0.3 | MIT | `vendor/psr/http-client/LICENSE` |
| psr/http-factory | 1.1.0 | MIT | `vendor/psr/http-factory/LICENSE` |
| psr/http-message | 2.0 | MIT | `vendor/psr/http-message/LICENSE` |
| ralouphie/getallheaders | 3.0.3 | MIT | `vendor/ralouphie/getallheaders/LICENSE` |
| roundcube/plugin-installer | 0.3.12 | GPL-3.0-or-later | `docs/LICENSE.md` |
| roundcube/rtf-html-php | 2.2 | GPL-2.0 | `vendor/roundcube/rtf-html-php/LICENSE` |
| symfony/deprecation-contracts | 3.8.1 | MIT | `vendor/symfony/deprecation-contracts/LICENSE` |
| symfony/polyfill-php80 | 1.43.0 | MIT | `vendor/symfony/polyfill-php80/LICENSE` |
| symfony/polyfill-php84 | 1.43.0 | MIT | `vendor/symfony/polyfill-php84/LICENSE` |
| symfony/polyfill-php85 | 1.44.0 | MIT | `vendor/symfony/polyfill-php85/LICENSE` |
| Composer autoloader | as shipped | MIT | `vendor/composer/LICENSE` |

## Notes on compatibility

These points come from Roundcube's own package and apply to every Roundcube 1.7.7 installation. SynapseMail ships
these files unchanged:

- `roundcube/rtf-html-php` names GPL-2.0 without "or later". Roundcube uses it only to read RTF text inside
  Outlook TNEF (winmail.dat) attachments.
- `pear/net_socket` is under the PHP License 2.02.
- The `database_attachments` and `redundant_attachments` plugins name GPL version 2 in their file headers and
  GPL-3.0-or-later in their `composer.json`. SynapseMail does not enable them.
- Some upstream components ship without their full licence text (marked "not shipped upstream" above).

## Docker image

The official image adds the PHP runtime, the Apache HTTP Server and Debian packages from the `php:8.3-apache` base
image. They keep their own licences (PHP License, Apache-2.0, and the licences in each package's
`/usr/share/doc/<package>/copyright`). Their sources are published by the PHP project, the Apache Software
Foundation and Debian (https://sources.debian.org/).
