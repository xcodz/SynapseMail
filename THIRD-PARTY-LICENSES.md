# Third-party licences

SynapseMail's own code is GPL-3.0-or-later (`LICENSE`). Everything listed here belongs to its authors and keeps its
own licence. Paths are relative to the package root (`app/` in the source repository). The licence texts are in
`licenses/` (index: `licenses/README.md`) or next to the component, as named in the last column. Licence identifiers follow
SPDX (https://spdx.org/licenses/). This list was checked for SynapseMail 3.7.0 and Roundcube Webmail 1.7.7.

## Bundled by SynapseMail

| Component | Version | Path | Source | Licence | Licence text |
|---|---|---|---|---|---|
| Lexical (lexical and @lexical packages) | 0.52.0 | `plugins/synapse_editor/lexical.bundle.js` | https://github.com/facebook/lexical | MIT | `licenses/synapsemail-editor-bundle.txt` (also `plugins/synapse_editor/LEXICAL-LICENSE.txt`) |
| @preact/signals-core | 1.14.4 | inside `plugins/synapse_editor/lexical.bundle.js` | https://github.com/preactjs/signals | MIT | `licenses/synapsemail-editor-bundle.txt` (also `plugins/synapse_editor/PREACT-SIGNALS-LICENSE.txt`) |
| Lucide (with icons from Feather) | 0.468.0 | `skins/synapse/vendor/lucide.min.js`; icon paths in the WHM plugin | https://github.com/lucide-icons/lucide | ISC AND MIT (Feather parts) | `licenses/lucide-0.468.0.txt`; WHM: `LICENSE-LUCIDE.txt` |
| anime.js | 3.2.1 | `skins/synapse/vendor/anime.min.js` | https://github.com/juliangarnier/anime | MIT | `licenses/animejs-3.2.1.txt` |
| qrcode-generator | 1.4.4 | `skins/synapse/vendor/qrcode.js` | https://github.com/kazuhikoarase/qrcode-generator | MIT | `licenses/qrcode-generator-1.4.4.txt` |
| Inter font | Fontsource 5.3.0 | `skins/synapse/vendor/fonts/inter-*` | https://github.com/rsms/inter | OFL-1.1 | `licenses/font-inter.txt` |
| IBM Plex Mono font | Fontsource 5.3.0 | `skins/synapse/vendor/fonts/ibm-plex-mono-*` | https://github.com/IBM/plex | OFL-1.1 | `licenses/font-ibm-plex-mono.txt` |
| Barlow Condensed font | Fontsource 5.3.0 | `skins/synapse/vendor/fonts/barlow-condensed-*` | https://github.com/jpt/barlow | OFL-1.1 | `licenses/font-barlow-condensed.txt` |

The editor bundle is built from `editor/` in the source repository (see `NOTICE.md`). Build tools (esbuild) are not
shipped.

## Roundcube Webmail and what it ships

| Component | Version | Path | Source | Licence | Licence text |
|---|---|---|---|---|---|
| Roundcube Webmail (core, bundled plugins) | 1.7.7 | everything not listed in `SYNAPSEMAIL-FILES.txt` | https://github.com/roundcube/roundcubemail | GPL-3.0-or-later with an exception for skins and plugins | `docs/LICENSE.md`, `README-ROUNDCUBE.md` |
| Elastic skin | 1.7.7 | `skins/elastic` (shipped, not used by the SynapseMail skin) | Roundcube | CC-BY-SA-3.0 | `licenses/roundcube-skin-elastic.txt` |
| jQuery | 3.7.1 | `program/js/jquery.min.js` | https://github.com/jquery/jquery | MIT | `licenses/jquery-3.7.1.txt` |
| PublicKey.js | 0e011cb1 | `program/js/publickey.js`, `publickey.min.js` | https://github.com/diafygi/publickeyjs | GPL-3.0-or-later | file header, `LICENSE` |
| TinyMCE | 5.10.9 | `program/js/tinymce` (except `langs/`) | https://github.com/tinymce/tinymce | LGPL-2.1-only | `licenses/tinymce-5.10.9.txt` |
| TinyMCE language packs | 5 | `program/js/tinymce/langs` | https://download.tiny.cloud/tinymce/community/languagepacks/5/langs.zip | not stated by the supplier (see the notes below) | none available |
| jQuery UI | 1.13.2 | `plugins/jqueryui/js`, `plugins/jqueryui/themes/elastic/jquery-ui*` | https://github.com/jquery/jquery-ui | MIT | `licenses/jquery-ui-1.13.2.txt` |
| jQuery MiniColors | not stated in the file | `plugins/jqueryui/js/jquery.minicolors.min.js` and its CSS | https://github.com/claviska/jquery-minicolors | MIT | `licenses/jquery-minicolors.txt` |
| Tagedit | not stated in the file | `plugins/jqueryui/js/jquery.tagedit.js` | tagedit.webwork-albrecht.de | MIT | `licenses/jquery-tagedit.txt` |
| CodeMirror 5 | 5.58.3 | `plugins/managesieve/codemirror` | https://github.com/codemirror/codemirror5 | MIT | `licenses/codemirror-5.58.3.txt` |
| OpenPGP.js (with the libraries it bundles) | 6.3.0 | `plugins/enigma/openpgp.min.js` | https://github.com/openpgpjs/openpgpjs | LGPL-3.0-or-later (bundled parts MIT, Unlicense) | `licenses/openpgp-6.3.0.txt` |
| markdown_editor bundle (CodeMirror 6, markdown-it and others) | Roundcube 1.7.7 | `plugins/markdown_editor/markdown_editor.min.js` | Roundcube | GPL-3.0-or-later (Roundcube) AND MIT AND BSD-2-Clause | `licenses/roundcube-markdown-editor-bundle.txt` |
| Bootstrap (with Popper.js 1.16.1) | 4.5.3 | `skins/elastic/deps/bootstrap*` | https://github.com/twbs/bootstrap | MIT | `licenses/bootstrap-4.5.3.txt` |
| Less.js | 4.6.0 | `skins/elastic/deps/less.min.js` | https://github.com/less/less.js | Apache-2.0 | `licenses/less-4.6.0.txt` |
| Font Awesome Free fonts | 5.9.0 | `skins/elastic/fonts/fa-*` | https://github.com/FortAwesome/Font-Awesome | OFL-1.1 | `licenses/font-awesome-free-5.9.0.txt` |
| Roboto font | v29 (font version 2.137) | `skins/elastic/fonts/roboto-*` | https://github.com/googlefonts/roboto | Apache-2.0 | `licenses/roboto.txt` |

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
| pear/auth_sasl | 1.2.0 | BSD-3-Clause | `licenses/pear-auth_sasl-1.2.0.txt` |
| pear/console_getopt | 1.4.3 | BSD-2-Clause | `vendor/pear/console_getopt/LICENSE` |
| pear/crypt_gpg | 1.7.0 | LGPL-2.1-or-later | `vendor/pear/crypt_gpg/LICENSE` |
| pear/mail_mime | 1.11.1 | BSD-3-Clause | `licenses/pear-mail_mime-1.11.1.txt` |
| pear/net_ldap2 | 2.3.0 | LGPL-3.0 | `vendor/pear/net_ldap2/LICENSE` |
| pear/net_sieve | 1.5.0 | BSD-2-Clause | `licenses/pear-net_sieve-1.5.0.txt` |
| pear/net_smtp | 1.12.2 | BSD-2-Clause | `vendor/pear/net_smtp/LICENSE` |
| pear/net_socket | upstream commit 08d28f074e13 (after 1.2.2) | BSD-2-Clause | `vendor/pear/net_socket/LICENSE` |
| pear/pear-core-minimal | 1.10.18 | BSD-3-Clause | `licenses/pear-pear-core-minimal-1.10.18.txt` |
| pear/pear_exception | 1.0.2 | BSD-2-Clause | `vendor/pear/pear_exception/LICENSE` |
| psr/event-dispatcher | 1.0.0 | MIT | `vendor/psr/event-dispatcher/LICENSE` |
| psr/http-client | 1.0.3 | MIT | `vendor/psr/http-client/LICENSE` |
| psr/http-factory | 1.1.0 | MIT | `vendor/psr/http-factory/LICENSE` |
| psr/http-message | 2.0 | MIT | `vendor/psr/http-message/LICENSE` |
| ralouphie/getallheaders | 3.0.3 | MIT | `vendor/ralouphie/getallheaders/LICENSE` |
| roundcube/plugin-installer | 0.3.12 | GPL-3.0-or-later | `docs/LICENSE.md` |
| symfony/deprecation-contracts | 3.8.1 | MIT | `vendor/symfony/deprecation-contracts/LICENSE` |
| symfony/polyfill-php80 | 1.43.0 | MIT | `vendor/symfony/polyfill-php80/LICENSE` |
| symfony/polyfill-php84 | 1.43.0 | MIT | `vendor/symfony/polyfill-php84/LICENSE` |
| symfony/polyfill-php85 | 1.44.0 | MIT | `vendor/symfony/polyfill-php85/LICENSE` |
| Composer autoloader | as shipped | MIT | `vendor/composer/LICENSE` |

## Notes on compatibility

SynapseMail ships Roundcube 1.7.7 with these changes, made so that every shipped component is compatible with
GPL-3.0-or-later:

- `roundcube/rtf-html-php` (GPL-2.0 without "or later") is not shipped. Roundcube uses it only to show the RTF body
  of an Outlook TNEF (winmail.dat) attachment as HTML; without it SynapseMail offers that body as a download
  (`message.rtf`), and the files inside the TNEF attachment are still listed and can be downloaded.
- `pear/net_socket` is taken from upstream commit 08d28f074e13438cff9d14892b30bf900810229d
  (https://github.com/pear/Net_Socket), which is licensed under BSD-2-Clause. The 1.2.2 release that Roundcube's lock
  file names is under the PHP License 2.02.
- The `database_attachments` and `redundant_attachments` plugins (GPL version 2 in their file headers) are not
  shipped. SynapseMail never enabled them.

Open point: the TinyMCE language packs come from Tiny's community language pack download, which states no licence.
They are byte-identical to that download. TinyMCE falls back to English without them.

The full list of every file in the release and the component it belongs to is the SBOM published with each release
(`SynapseMail_v<version>.sbom.json`, CycloneDX 1.5).

## Docker image

The official image adds the PHP runtime, the Apache HTTP Server and Debian packages from the `php:8.3-apache` base
image. They keep their own licences (PHP License, Apache-2.0, and the licences in each package's
`/usr/share/doc/<package>/copyright`). `docker/SOURCE.md` explains how to get the source of each of them; the image
lists its Debian packages in `/usr/local/share/synapsemail/os-packages.tsv`.
