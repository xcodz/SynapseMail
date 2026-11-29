<?php

/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io.
 * Developed by Milad Ahmadipour (https://milad.io).
 *
 * This file is part of SynapseMail, which is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free Software Foundation,
 * either version 3 of the License, or (at your option) any later version. It is distributed WITHOUT
 * ANY WARRANTY; see the GNU General Public License for details: https://www.gnu.org/licenses/
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Software bill of materials (CycloneDX 1.5 JSON) for a release (CORE-015c), from the sources the release is built
// from: Roundcube's pinned version, app/composer.lock, the editor's package-lock.json and the bundled front-end
// libraries. Deterministic: the same commit gives the same file.
// usage: php tools/sbom.php <repo root> <version> <output file>
if (PHP_SAPI !== 'cli' || $argc !== 4) {
    fwrite(STDERR, "usage: php tools/sbom.php <repo root> <version> <output file>\n");
    exit(1);
}
[, $root, $version, $out] = $argv;
$root = rtrim($root, '/');
$components = [];
$add = static function ($name, $ver, $licence, $type = 'library', $group = '') use (&$components) {
    $c = ['type' => $type, 'name' => $name, 'version' => (string) ($ver ?: 'unknown')];
    if ($group !== '') {
        $c['group'] = $group;
    }
    // one SPDX id, an SPDX expression such as "MIT OR Apache-2.0", or a plain name
    $c['licenses'] = [preg_match('/^[A-Za-z0-9.+-]+$/', $licence) ? ['license' => ['id' => $licence]]
        : (preg_match('/^[A-Za-z0-9.+-]+( (OR|AND) [A-Za-z0-9.+-]+)+$/', $licence) ? ['expression' => $licence] : ['license' => ['name' => $licence]])];
    $c['purl'] = $type === 'library' && $group === 'composer' ? 'pkg:composer/' . $name . '@' . $c['version'] : null;
    $c['bom-ref'] = ($group ?: 'bundled') . ':' . $name . '@' . $c['version'];
    $components[] = array_filter($c, static function ($v) { return $v !== null; });
};

$rc = preg_match('/Roundcube Webmail ([0-9.]+)/', (string) @file_get_contents("$root/tools/roundcube-files.txt"), $m) ? $m[1] : '';
$add('roundcube-webmail', $rc, 'GPL-3.0-or-later', 'application');
$lock = json_decode((string) @file_get_contents("$root/app/composer.lock"), true);
foreach ((array) ($lock['packages'] ?? []) as $p) {
    // composer.lock keeps deprecated or plain licence names; the SPDX ids below were checked against each package's files
    $spdx = ['GPL-3.0+' => 'GPL-3.0-or-later', 'GPL-2.0' => 'GPL-2.0-only', 'LGPL-2.1' => 'LGPL-2.1-or-later', 'LGPL-3.0' => 'LGPL-3.0-only', 'PHP License' => 'PHP License 2.02 (no SPDX identifier)'];
    $add((string) $p['name'], ltrim((string) ($p['version'] ?? ''), 'v'), implode(' OR ', array_map(static function ($l) use ($spdx) { return $spdx[$l] ?? $l; }, (array) ($p['license'] ?? ['unknown']))), 'library', 'composer');
}
$npm = json_decode((string) @file_get_contents("$root/editor/package-lock.json"), true);
$add('lexical', $npm['packages']['node_modules/lexical']['version'] ?? '', 'MIT', 'library', 'npm');
$add('@preact/signals-core', $npm['packages']['node_modules/@preact/signals-core']['version'] ?? '', 'MIT', 'library', 'npm');
$head = static function ($file, $re) use ($root) {
    return preg_match($re, (string) @file_get_contents("$root/$file", false, null, 0, 2000), $m) ? $m[1] : '';
};
$add('lucide', $head('app/skins/synapse/vendor/lucide.min.js', '/lucide v([0-9.]+)/'), 'ISC');
$add('animejs', $head('app/skins/synapse/vendor/anime.min.js', '/v([0-9]+\.[0-9]+\.[0-9]+)/'), 'MIT');
// the vendored qrcode.js has no version in its header; its licence file names it
$add('qrcode-generator', $head('app/skins/synapse/vendor/licenses/qrcode-generator-MIT.txt', '/JavaScript ([0-9.]+) \(qrcode-generator\)/'), 'MIT');
// the fonts are Fontsource's packaged subsets; fonts.css names the Fontsource release they came from
$fontsource = $head('app/skins/synapse/vendor/fonts.css', '/Fontsource ([0-9.]+)/');
foreach (['Inter', 'IBM Plex Mono', 'Barlow Condensed'] as $font) {
    $add($font, $fontsource !== '' ? 'fontsource-' . $fontsource : '', 'OFL-1.1', 'file', 'font');
}
// shipped with Roundcube (core, bundled plugins, Elastic skin); versions from their banners, else the Roundcube release
$ver = static function ($file, $re) use ($root, $rc) {
    return preg_match($re, (string) @file_get_contents("$root/app/$file"), $m) ? implode('.', array_slice($m, 1)) : 'roundcube-' . $rc;
};
$add('jquery', $ver('program/js/jquery.min.js', '/jQuery - v([0-9.]+)/'), 'MIT');
$add('tinymce', $ver('program/js/tinymce/tinymce.min.js', '/majorVersion:"(\\d+)",minorVersion:"([0-9.]+)"/'), 'LGPL-2.1-only');
$add('jquery-ui', $ver('plugins/jqueryui/js/jquery-ui.min.js', '/jQuery UI - v([0-9.]+)/'), 'MIT');
$add('jquery-minicolors', $ver('plugins/jqueryui/js/jquery.minicolors.min.js', '/MiniColors v([0-9.]+)/'), 'MIT');
$add('jquery-tagedit', $ver('plugins/jqueryui/js/jquery.tagedit.js', '/Tagedit v([0-9.]+)/'), 'MIT');
$add('codemirror', $ver('plugins/managesieve/codemirror/lib/codemirror.js', '/CodeMirror.version = "([0-9.]+)"/'), 'MIT');
$add('openpgp', $ver('plugins/enigma/openpgp.min.js', '/OpenPGP.js - v([0-9.]+)/'), 'LGPL-3.0-or-later');
$add('roundcube-markdown-editor-bundle', 'roundcube-' . $rc, 'MIT AND BSD-2-Clause');
$add('roundcube-skin-elastic', $rc, 'CC-BY-SA-3.0');
$add('bootstrap', $ver('skins/elastic/deps/bootstrap.min.css', '/Bootstrap v([0-9.]+)/'), 'MIT');
$add('less', $ver('skins/elastic/deps/less.min.js', '/LessJS - v([0-9.]+)/'), 'Apache-2.0');
$add('Font Awesome Free fonts', '5.9.0', 'OFL-1.1', 'file', 'font');
$add('Roboto', 'v29', 'Apache-2.0', 'file', 'font');
$add('composer-autoloader', 'roundcube-' . $rc, 'MIT');
usort($components, static function ($a, $b) { return strcmp($a['bom-ref'], $b['bom-ref']); });

// a name-based (version 5 style) UUID from the release version: 8-4-4-4-12, with the version and variant bits set
$h = hash('sha256', 'synapsemail-sbom|' . $version);
$uuid = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-5' . substr($h, 13, 3) . '-' . dechex((hexdec($h[16]) & 0x3) | 0x8) . substr($h, 17, 3)
    . '-' . substr($h, 20, 12);
$bom = [
    'bomFormat' => 'CycloneDX',
    'specVersion' => '1.5',
    'serialNumber' => 'urn:uuid:' . $uuid,
    'version' => 1,
    'metadata' => [
        'component' => ['type' => 'application', 'name' => 'SynapseMail', 'version' => $version, 'bom-ref' => 'synapsemail@' . $version,
            'licenses' => [['license' => ['id' => 'GPL-3.0-or-later']]], 'supplier' => ['name' => 'SynapseCyber.io']],
    ],
    'components' => $components,
];
if (file_put_contents($out, json_encode($bom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
    fwrite(STDERR, "sbom: cannot write $out\n");
    exit(1);
}
echo 'sbom: ' . count($components) . " components\n";
