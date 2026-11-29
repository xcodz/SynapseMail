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

// Software bill of materials (CycloneDX 1.5 JSON) of a release zip (CORE-015c), read from the zip itself. Every file in
// the zip is assigned to exactly one component (the most specific path wins); the build fails on a file that belongs
// to no component, on a component that matches no file, and on a third-party licence banner in a file assigned to
// SynapseMail or Roundcube itself. Component hashes are SHA-256 of the file (one file) or of the sorted
// "sha256  path" list of its files (property synapsemail:files-sha256). Deterministic: the same zip gives the same file.
// usage: php tools/sbom.php <repo root> <release zip> <version> <output file>
if (PHP_SAPI !== 'cli' || $argc !== 5) {
    fwrite(STDERR, "usage: php tools/sbom.php <repo root> <release zip> <version> <output file>\n");
    exit(1);
}
[, $root, $zipfile, $version, $out] = $argv;
$root = rtrim($root, '/');
$fail = static function ($msg) {
    fwrite(STDERR, "sbom: $msg\n");
    exit(1);
};

// the artifact: every file with its SHA-256
$zip = new ZipArchive();
$zip->open($zipfile, ZipArchive::RDONLY) === true || $fail("cannot open $zipfile");
$files = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    if (substr($name, -1) !== '/') {
        $files[$name] = hash('sha256', (string) $zip->getFromIndex($i));
    }
}
ksort($files, SORT_STRING);
$read = static function ($path) use ($zip, $fail) {
    $d = $zip->getFromName($path);
    $d === false && $fail("$path is not in the zip");

    return $d;
};
// a signed build carries its signed file list; an unsigned DEV build only the code
$rj = $zip->getFromName('SYNAPSEMAIL-RELEASE.json');
$release = $rj === false ? [] : (json_decode($rj, true) ?: $fail('SYNAPSEMAIL-RELEASE.json is unreadable'));
preg_match("/const VERSION = '([^']+)'/", $read('plugins/synapse_core/synapse_core.php'), $m) || $fail('no SynapseMail version in the zip');
($release['version'] ?? $m[1]) === $version && $m[1] === $version || $fail('the zip is version ' . ($release['version'] ?? $m[1]) . ", not $version");
preg_match("/RCMAIL_VERSION', '([^']+)'/", $read('program/include/iniset.php'), $m) || $fail('no Roundcube version');
$rc = $m[1];

// which files are SynapseMail's and which are Roundcube's: the two lists the release build checks the zip against
$own = [];
$sec = null;
foreach (explode("\n", $read('SYNAPSEMAIL-FILES.txt')) as $line) {
    $line = trim($line);
    if (preg_match('/^\[(added|changed|removed)\]$/', $line, $mm)) {
        $sec = $mm[1];
    } elseif ($sec === 'added' && $line !== '' && $line[0] !== '#') {
        $own[] = rtrim($line, '/');
    }
}
$pinned = [];
foreach (file("$root/tools/roundcube-files.txt", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (preg_match('/^([0-9a-f]{64}|-)  (\S.*)$/', $line, $mm)) {
        $pinned[$mm[2]] = true;
    }
}

$components = [];   // bom-ref => component
$paths = [];        // bom-ref => [path prefixes or exact files]
$deps = [];         // bom-ref => [bom-ref]
$licence = static function ($l) {
    if (preg_match('/^[A-Za-z0-9.+-]+$/', $l)) {
        return [['license' => ['id' => $l]]];
    }
    if (preg_match('/^\(?[A-Za-z0-9.+-]+( (OR|AND|WITH) \(?[A-Za-z0-9.+-]+\)?)+\)?$/', $l)) {
        return [['expression' => $l]];
    }

    return [['license' => ['name' => $l]]];
};
$add = static function ($ref, array $c, array $p = [], array $d = []) use (&$components, &$paths, &$deps, $licence) {
    $c = ['bom-ref' => $ref] + $c + ['type' => 'library'];
    if (isset($c['licence'])) {
        $c['licenses'] = $licence($c['licence']);
        unset($c['licence']);
    }
    $components[$ref] = $c;
    $paths[$ref] = $p;
    $d && $deps[$ref] = $d;
};
$ext = static function (...$urls) {
    $r = [];
    foreach ($urls as [$type, $url]) {
        $r[] = ['type' => $type, 'url' => $url];
    }

    return $r;
};
$text = static function ($path) use ($files) {
    return isset($files[$path]) ? [['name' => 'synapsemail:licence-text', 'value' => $path]] : [];
};

// Roundcube and the PHP packages it ships (from the installed.json inside the zip)
$installed = json_decode($read('vendor/composer/installed.json'), true)['packages'] ?? $fail('no installed.json');
$rcdeps = [];
$spdx = ['GPL-3.0+' => 'GPL-3.0-or-later', 'LGPL-2.1' => 'LGPL-2.1-or-later', 'LGPL-3.0' => 'LGPL-3.0-only'];
foreach ($installed as $p) {
    $ref = 'composer:' . $p['name'];
    $lic = implode(' OR ', array_map(static function ($l) use ($spdx) { return $spdx[$l] ?? $l; }, (array) ($p['license'] ?? [])));
    $v = (string) $p['version'];
    $src = $p['source']['reference'] ?? '';
    $c = ['name' => $p['name'], 'version' => $v, 'licence' => $lic,
        'purl' => 'pkg:composer/' . $p['name'] . '@' . rawurlencode($v)];
    $c['externalReferences'] = $ext(['vcs', $p['source']['url'] ?? '']);
    $lt = preg_grep('#^vendor/' . preg_quote($p['name'], '#') . '/(licen[cs]e|copying)[^/]*$#i', array_keys($files));
    $c['properties'] = array_merge([['name' => 'composer:source-reference', 'value' => $src]], $lt ? $text(reset($lt)) : []);
    $req = [];
    foreach (array_keys($p['require'] ?? []) as $r) {
        if (strpos($r, '/') !== false) {
            $req[] = 'composer:' . $r;
        }
    }
    $add($ref, $c, array_merge(["vendor/{$p['name']}/"], (array) ($p['bin'] ?? []) ? array_map(static function ($b) { return 'vendor/bin/' . basename($b); }, (array) $p['bin']) : []), $req);
    $rcdeps[] = $ref;
}
$known = array_flip(array_map(static function ($p) { return 'composer:' . $p['name']; }, $installed));
foreach ($deps as $ref => $d) {
    $deps[$ref] = array_values(array_filter($d, static function ($x) use ($known) { return isset($known[$x]); }));
}
$add('composer:autoloader', ['name' => 'composer-autoloader', 'version' => 'composer-2', 'licence' => 'MIT',
    'description' => 'Autoloader written by Composer', 'properties' => $text('vendor/composer/LICENSE')], ['vendor/composer/', 'vendor/autoload.php']);
$rcdeps[] = 'composer:autoloader';

// front-end libraries and fonts Roundcube ships (versions as verified for 1.7.7; see app/licenses/)
$js = [
    ['jquery', 'jquery', '3.7.1', 'MIT', ['program/js/jquery.min.js'], 'pkg:npm/jquery@3.7.1', 'https://github.com/jquery/jquery', 'licenses/jquery-3.7.1.txt'],
    ['publickey', 'publickey.js', '0e011cb1', 'GPL-3.0-or-later', ['program/js/publickey.js', 'program/js/publickey.min.js'], 'pkg:github/diafygi/publickeyjs@0e011cb1', 'https://github.com/diafygi/publickeyjs', 'LICENSE'],
    ['tinymce', 'tinymce', '5.10.9', 'LGPL-2.1-only', ['program/js/tinymce/'], 'pkg:npm/tinymce@5.10.9', 'https://github.com/tinymce/tinymce', 'licenses/tinymce-5.10.9.txt'],
    ['tinymce-langs', 'tinymce-language-packs', '5', 'not stated by the supplier', ['program/js/tinymce/langs/'], null, 'https://download.tiny.cloud/tinymce/community/languagepacks/5/langs.zip', null],
    ['openpgp', 'openpgp', '6.3.0', 'LGPL-3.0-or-later', ['plugins/enigma/openpgp.min.js'], 'pkg:npm/openpgp@6.3.0', 'https://github.com/openpgpjs/openpgpjs', 'licenses/openpgp-6.3.0.txt'],
    ['codemirror', 'codemirror', '5.58.3', 'MIT', ['plugins/managesieve/codemirror/'], 'pkg:npm/codemirror@5.58.3', 'https://github.com/codemirror/codemirror5', 'licenses/codemirror-5.58.3.txt'],
    ['jquery-ui', 'jquery-ui', '1.13.2', 'MIT', ['plugins/jqueryui/js/jquery-ui.min.js', 'plugins/jqueryui/js/i18n/', 'plugins/jqueryui/themes/elastic/jquery-ui.css', 'plugins/jqueryui/themes/elastic/jquery-ui.css.diff', 'plugins/jqueryui/themes/elastic/jquery-ui.min.css', 'plugins/jqueryui/themes/elastic/images/'], 'pkg:npm/jquery-ui@1.13.2', 'https://github.com/jquery/jquery-ui', 'licenses/jquery-ui-1.13.2.txt'],
    ['jquery-minicolors', 'jquery-minicolors', 'roundcube-' . $rc, 'MIT', ['plugins/jqueryui/js/jquery.minicolors.min.js', 'plugins/jqueryui/themes/elastic/jquery.minicolors.css', 'plugins/jqueryui/themes/elastic/jquery.minicolors.css.diff', 'plugins/jqueryui/themes/elastic/jquery.minicolors.min.css'], null, 'https://github.com/claviska/jquery-minicolors', 'licenses/jquery-minicolors.txt'],
    ['jquery-tagedit', 'jquery-tagedit', 'roundcube-' . $rc, 'MIT', ['plugins/jqueryui/js/jquery.tagedit.js'], null, 'https://github.com/webworka/Tagedit', 'licenses/jquery-tagedit.txt'],
    ['bootstrap', 'bootstrap', '4.5.3', 'MIT', ['skins/elastic/deps/bootstrap.bundle.min.js', 'skins/elastic/deps/bootstrap.min.css'], 'pkg:npm/bootstrap@4.5.3', 'https://github.com/twbs/bootstrap', 'licenses/bootstrap-4.5.3.txt'],
    ['less', 'less', '4.6.0', 'Apache-2.0', ['skins/elastic/deps/less.min.js'], 'pkg:npm/less@4.6.0', 'https://github.com/less/less.js', 'licenses/less-4.6.0.txt'],
    ['font-awesome', 'Font Awesome Free (fonts)', '5.9.0', 'OFL-1.1', ['skins/elastic/fonts/fa-'], 'pkg:npm/%40fortawesome/fontawesome-free@5.9.0', 'https://github.com/FortAwesome/Font-Awesome', 'licenses/font-awesome-free-5.9.0.txt'],
    ['roboto', 'Roboto (fonts)', '2.137', 'Apache-2.0', ['skins/elastic/fonts/roboto-'], null, 'https://github.com/googlefonts/roboto', 'licenses/roboto.txt'],
    ['markdown-editor-bundle', 'markdown_editor.min.js (Roundcube markdown_editor bundle)', $rc, 'GPL-3.0-or-later AND MIT AND BSD-2-Clause', ['plugins/markdown_editor/markdown_editor.min.js'], null, 'https://github.com/roundcube/roundcubemail/tree/' . $rc . '/plugins/markdown_editor', 'licenses/roundcube-markdown-editor-bundle.txt'],
    ['skin-elastic', 'Roundcube Elastic skin', $rc, 'CC-BY-SA-3.0', ['skins/elastic/'], null, 'https://github.com/roundcube/roundcubemail/tree/' . $rc . '/skins/elastic', 'licenses/roundcube-skin-elastic.txt'],
];
$bundles = json_decode((string) file_get_contents("$root/tools/sbom-bundles.json"), true)['bundles'] ?? $fail('tools/sbom-bundles.json is unreadable');
$nested = static function ($group) use ($bundles, $fail) {
    $out = [];
    foreach ($bundles[$group] ?? $fail("no bundle list $group") as $b) {
        $out[] = ['type' => 'library', 'bom-ref' => "npm:$group:{$b['name']}@{$b['version']}", 'name' => $b['name'], 'version' => $b['version'],
            'licenses' => [['license' => ['id' => $b['license']]]], 'purl' => 'pkg:npm/' . str_replace('@', '%40', $b['name']) . '@' . $b['version'],
            'properties' => [['name' => 'npm:integrity', 'value' => $b['integrity']]]];
    }

    return $out;
};
foreach ($js as [$id, $name, $ver, $lic, $p, $purl, $url, $lt]) {
    $c = ['name' => $name, 'version' => $ver, 'licence' => $lic, 'externalReferences' => $ext([$id === 'tinymce-langs' ? 'distribution' : 'vcs', $url])];
    $purl && $c['purl'] = $purl;
    $lt && $c['properties'] = $text($lt);
    if (strpos($ver, 'roundcube-') === 0 && $id !== 'markdown-editor-bundle') {
        $c['properties'][] = ['name' => 'synapsemail:version-note', 'value' => 'the file states no version: the copy shipped in Roundcube ' . $rc];
    }
    if ($id === 'bootstrap') {
        $c['components'] = [['type' => 'library', 'bom-ref' => 'js:popper.js@1.16.1', 'name' => 'popper.js', 'version' => '1.16.1',
            'licenses' => [['license' => ['id' => 'MIT']]], 'purl' => 'pkg:npm/popper.js@1.16.1']];
    } elseif ($id === 'openpgp') {
        $c['components'] = $nested('openpgp');
    } elseif ($id === 'markdown-editor-bundle') {
        $c['type'] = 'file';
        $c['components'] = $nested('roundcube-markdown-editor');
    } elseif ($id === 'font-awesome' || $id === 'roboto') {
        $c['type'] = 'file';
    }
    $add("js:$id", $c, $p);
    $rcdeps[] = "js:$id";
}
$add('roundcube', ['type' => 'application', 'name' => 'roundcube-webmail', 'version' => $rc, 'licence' => 'GPL-3.0-or-later',
    'purl' => 'pkg:github/roundcube/roundcubemail@' . $rc, 'externalReferences' => $ext(['vcs', 'https://github.com/roundcube/roundcubemail'],
    ['distribution', "https://github.com/roundcube/roundcubemail/releases/download/$rc/roundcubemail-$rc-complete.tar.gz"]),
    'properties' => $text('docs/LICENSE.md')], [], $rcdeps);

// SynapseMail's bundled libraries and fonts
$sm = ['roundcube'];
$own_libs = [
    ['editor-bundle', 'lexical.bundle.js (SynapseMail editor bundle)', $version, 'GPL-3.0-or-later AND MIT', ['plugins/synapse_editor/lexical.bundle.js', 'plugins/synapse_editor/LEXICAL-LICENSE.txt', 'plugins/synapse_editor/PREACT-SIGNALS-LICENSE.txt'], null, 'https://github.com/xcodz/SynapseMail/tree/main/editor', 'licenses/synapsemail-editor-bundle.txt'],
    ['lucide', 'lucide', '0.468.0', 'ISC AND MIT', ['skins/synapse/vendor/lucide.min.js', 'skins/synapse/vendor/licenses/lucide-ISC.txt'], 'pkg:npm/lucide@0.468.0', 'https://github.com/lucide-icons/lucide', 'licenses/lucide-0.468.0.txt'],
    ['animejs', 'animejs', '3.2.1', 'MIT', ['skins/synapse/vendor/anime.min.js', 'skins/synapse/vendor/licenses/animejs-MIT.md'], 'pkg:npm/animejs@3.2.1', 'https://github.com/juliangarnier/anime', 'licenses/animejs-3.2.1.txt'],
    ['qrcode-generator', 'qrcode-generator', '1.4.4', 'MIT', ['skins/synapse/vendor/qrcode.js', 'skins/synapse/vendor/licenses/qrcode-generator-MIT.txt'], 'pkg:npm/qrcode-generator@1.4.4', 'https://github.com/kazuhikoarase/qrcode-generator', 'licenses/qrcode-generator-1.4.4.txt'],
    ['font-inter', 'Inter (fonts)', 'fontsource-5.3.0', 'OFL-1.1', ['skins/synapse/vendor/fonts/inter-', 'skins/synapse/vendor/licenses/font-inter-OFL.txt'], 'pkg:npm/%40fontsource/inter@5.3.0', 'https://github.com/rsms/inter', 'licenses/font-inter.txt'],
    ['font-ibm-plex-mono', 'IBM Plex Mono (fonts)', 'fontsource-5.3.0', 'OFL-1.1', ['skins/synapse/vendor/fonts/ibm-plex-mono-', 'skins/synapse/vendor/licenses/font-ibm-plex-mono-OFL.txt'], 'pkg:npm/%40fontsource/ibm-plex-mono@5.3.0', 'https://github.com/IBM/plex', 'licenses/font-ibm-plex-mono.txt'],
    ['font-barlow-condensed', 'Barlow Condensed (fonts)', 'fontsource-5.3.0', 'OFL-1.1', ['skins/synapse/vendor/fonts/barlow-condensed-', 'skins/synapse/vendor/licenses/font-barlow-condensed-OFL.txt'], 'pkg:npm/%40fontsource/barlow-condensed@5.3.0', 'https://github.com/jpt/barlow', 'licenses/font-barlow-condensed.txt'],
];
foreach ($own_libs as [$id, $name, $ver, $lic, $p, $purl, $url, $lt]) {
    $c = ['name' => $name, 'version' => $ver, 'licence' => $lic, 'externalReferences' => $ext(['vcs', $url]), 'properties' => $text($lt)];
    $purl && $c['purl'] = $purl;
    if ($id === 'editor-bundle') {
        $c['type'] = 'file';
        $c['components'] = $nested('synapsemail-editor');
    } elseif (strpos($id, 'font-') === 0) {
        $c['type'] = 'file';
    }
    $add("synapsemail:$id", $c, $p);
    $sm[] = "synapsemail:$id";
}

// assign every file of the zip to the most specific component; what is left is SynapseMail's or Roundcube's own
$owner = [];
$hits = array_fill_keys(array_keys($paths), 0);
foreach (array_keys($files) as $f) {
    $best = null;
    $len = -1;
    foreach ($paths as $ref => $list) {
        foreach ($list as $p) {
            if (($f === $p || (substr($p, -1) === '/' || substr($p, -1) === '-' ? strncmp($f, $p, strlen($p)) === 0 : false)) && strlen($p) > $len) {
                [$best, $len] = [$ref, strlen($p)];
            }
        }
    }
    if ($best === null) {
        $is_own = in_array($f, ['SYNAPSEMAIL-RELEASE.json', 'SYNAPSEMAIL-RELEASE.sig', 'setup.key'], true);
        foreach ($own as $p) {
            $is_own = $is_own || $f === $p || strncmp($f, "$p/", strlen($p) + 1) === 0;
        }
        $best = $is_own ? 'synapsemail' : (isset($pinned[$f]) ? 'roundcube' : null);
    }
    $best === null && $fail("no component for $f (not SynapseMail's, not a pinned Roundcube file)");
    $owner[$f] = $best;
    isset($hits[$best]) && $hits[$best]++;
}
foreach ($hits as $ref => $n) {
    if ($n === 0 && $paths[$ref]) {
        $fail("component $ref matches no file in the zip");
    }
}
// a third-party licence banner in a file that is counted as SynapseMail's or Roundcube's own code
$banner = '/(@license\s+(MIT|BSD|Apache|ISC|LGPL|MPL|OFL)|Licensed under (the )?(MIT|BSD|Apache|ISC|LGPL|MPL)|SIL Open Font License)/i';
$allow = ['program/js/googiespell.js', 'program/js/googiespell.min.js']; // GPL-3.0-or-later (Amir Salihefendic), part of Roundcube
foreach ($owner as $f => $ref) {
    if (($ref === 'roundcube' || $ref === 'synapsemail') && !in_array($f, $allow, true) && preg_match('/\.(js|css|php|inc|less)$/', $f)
        && preg_match($banner, substr($read($f), 0, 4000))) {
        $fail("third-party licence banner in $f, which is counted as $ref's own code: give it a component");
    }
}
// hashes and file counts
$byref = [];
foreach ($owner as $f => $ref) {
    $byref[$ref][$f] = $files[$f];
}
foreach ($components as $ref => &$c) {
    $list = $byref[$ref] ?? [];
    if (count($list) === 1) {
        $c['hashes'] = [['alg' => 'SHA-256', 'content' => reset($list)]];
    }
    if ($list) {
        $sums = '';
        foreach ($list as $f => $h) {
            $sums .= "$h  $f\n";
        }
        $c['properties'] = array_merge($c['properties'] ?? [], [['name' => 'synapsemail:files', 'value' => (string) count($list)],
            ['name' => 'synapsemail:files-sha256', 'value' => hash('sha256', $sums)]]);
        if (count($list) === 1) {
            $c['properties'][] = ['name' => 'synapsemail:file', 'value' => key($list)];
        }
    }
}
unset($c);
$sm_files = $byref['synapsemail'] ?? [];
$sums = '';
foreach ($sm_files as $f => $h) {
    $sums .= "$h  $f\n";
}

$ordered = array_values($components);
usort($ordered, static function ($a, $b) { return strcmp($a['bom-ref'], $b['bom-ref']); });
$dependencies = [['ref' => 'synapsemail@' . $version, 'dependsOn' => $sm]];
foreach ($deps as $ref => $d) {
    $dependencies[] = ['ref' => $ref, 'dependsOn' => $d];
}
usort($dependencies, static function ($a, $b) { return strcmp($a['ref'], $b['ref']); });
$zipsha = hash_file('sha256', $zipfile);
// a name-based (version 5 style) UUID from the zip: 8-4-4-4-12, with the version and variant bits set
$h = hash('sha256', 'synapsemail-sbom|' . $version . '|' . $zipsha);
$uuid = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-5' . substr($h, 13, 3) . '-' . dechex((hexdec($h[16]) & 0x3) | 0x8) . substr($h, 17, 3)
    . '-' . substr($h, 20, 12);
$bom = [
    'bomFormat' => 'CycloneDX',
    'specVersion' => '1.5',
    'serialNumber' => 'urn:uuid:' . $uuid,
    'version' => 1,
    'metadata' => array_filter([
        'timestamp' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($release['released'] ?? '')) ? $release['released'] . 'T00:00:00Z' : null,
        'tools' => ['components' => [['type' => 'application', 'name' => 'tools/sbom.php', 'version' => $version]]],
        'component' => ['type' => 'application', 'bom-ref' => 'synapsemail@' . $version, 'name' => 'SynapseMail', 'version' => $version,
            'licenses' => [['license' => ['id' => 'GPL-3.0-or-later']]], 'purl' => 'pkg:github/xcodz/synapsemail@v' . $version,
            'hashes' => [['alg' => 'SHA-256', 'content' => $zipsha]],
            'externalReferences' => $ext(['vcs', 'https://github.com/xcodz/SynapseMail']),
            'properties' => [['name' => 'synapsemail:artifact', 'value' => basename($zipfile)], ['name' => 'synapsemail:files', 'value' => (string) count($sm_files)],
                ['name' => 'synapsemail:files-sha256', 'value' => hash('sha256', $sums)], ['name' => 'synapsemail:zip-files', 'value' => (string) count($files)],
                ['name' => 'synapsemail:scope', 'value' => 'the release zip only; the Docker image has its own SBOM for its operating system packages']]],
    ], static function ($v) { return $v !== null; }),
    'components' => $ordered,
    'dependencies' => $dependencies,
];
if (file_put_contents($out, json_encode($bom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
    $fail("cannot write $out");
}
$counts = array_count_values($owner);
echo 'sbom: ' . count($files) . ' files in the zip, every one assigned: SynapseMail ' . ($counts['synapsemail'] ?? 0) . ', Roundcube ' . ($counts['roundcube'] ?? 0)
    . ', ' . (count($files) - ($counts['synapsemail'] ?? 0) - ($counts['roundcube'] ?? 0)) . ' in ' . count($components) . " third-party components\n";
