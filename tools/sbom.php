<?php

/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io. All rights reserved.
 * Developed by Milad Ahmadipour (https://milad.io).
 *
 * Licensed under the Creative Commons Attribution-NonCommercial-NoDerivatives 4.0
 * International License (CC BY-NC-ND 4.0). You may use and share it free of charge
 * with attribution. You may not modify it, distribute modified versions, or sell it.
 * https://creativecommons.org/licenses/by-nc-nd/4.0/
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
    $add((string) $p['name'], ltrim((string) ($p['version'] ?? ''), 'v'), implode(' OR ', (array) ($p['license'] ?? ['unknown'])), 'library', 'composer');
}
$npm = json_decode((string) @file_get_contents("$root/editor/package-lock.json"), true);
$add('lexical', $npm['packages']['node_modules/lexical']['version'] ?? '', 'MIT', 'library', 'npm');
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
            'licenses' => [['license' => ['id' => 'CC-BY-NC-ND-4.0']]], 'supplier' => ['name' => 'SynapseCyber.io']],
    ],
    'components' => $components,
];
if (file_put_contents($out, json_encode($bom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
    fwrite(STDERR, "sbom: cannot write $out\n");
    exit(1);
}
echo 'sbom: ' . count($components) . " components\n";
