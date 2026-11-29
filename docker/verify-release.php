<?php

/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io.
 *
 * This file is part of SynapseMail, which is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free Software Foundation,
 * either version 3 of the License, or (at your option) any later version. It is distributed WITHOUT
 * ANY WARRANTY; see the GNU General Public License for details: https://www.gnu.org/licenses/
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Checks an unpacked SynapseMail release before it goes into the image, like the in-panel updater does:
// the Ed25519 signature of SYNAPSEMAIL-RELEASE.json, the version, and that the folder holds exactly the signed
// files with the signed SHA-256 (no extra files, no links).
// usage: php verify-release.php <folder> <version>

// SynapseCyber release key (the same key as synapse_update::PUBLIC_KEY), plus the keys also accepted while the
// signing key changes (synapse_update::PUBLIC_KEYS_EXTRA)
const PUBLIC_KEY = 'xOVkjBQXNYQw8ER4+vako4ed+cDYrj0LJPYfMqaTyxM=';
const PUBLIC_KEYS_EXTRA = [];

function signed_by_release_key($sig, $data)
{
    foreach (array_merge([PUBLIC_KEY], PUBLIC_KEYS_EXTRA) as $key) {
        if (sodium_crypto_sign_verify_detached($sig, $data, base64_decode($key))) {
            return true;
        }
    }

    return false;
}

function fail($msg)
{
    fwrite(STDERR, "verify-release: $msg\n");
    exit(1);
}

// --before <manifest> <sig> <entry list> <version>: checks run on the zip before it is unpacked (the signature, and
// that every entry is in the signed list with a safe path), so nothing from an unsigned zip is ever written out
$before = ($argv[1] ?? '') === '--before';
if ($before) {
    [, , $mfile, $sfile, $efile, $version] = array_pad($argv, 6, '');
    if (!preg_match('/^\d+\.\d+(\.\d+)?$/', (string) $version) || !is_file((string) $efile)) {
        fail('usage: php verify-release.php --before <manifest> <sig> <entry list> <version>');
    }
    $json = @file_get_contents($mfile);
    $sig = base64_decode(trim((string) @file_get_contents($sfile)), true);
} else {
    [$dir, $version] = [rtrim((string) ($argv[1] ?? ''), '/'), (string) ($argv[2] ?? '')];
    if ($dir === '' || !is_dir($dir) || !preg_match('/^\d+\.\d+(\.\d+)?$/', $version)) {
        fail('usage: php verify-release.php <folder> <version>');
    }
    $json = @file_get_contents("$dir/SYNAPSEMAIL-RELEASE.json");
    $sig = base64_decode(trim((string) @file_get_contents("$dir/SYNAPSEMAIL-RELEASE.sig")), true);
}
if ($json === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
    fail('release manifest or signature missing');
}
if (!signed_by_release_key($sig, $json)) {
    fail('the signature of SYNAPSEMAIL-RELEASE.json is not valid');
}
$m = json_decode($json, true);
if (!is_array($m) || ($m['product'] ?? '') !== 'SynapseMail' || ($m['type'] ?? '') !== 'synapsemail-package' || ($m['version'] ?? '') !== $version
    || !is_array($m['files'] ?? null)) {
    fail('the signed manifest is not SynapseMail ' . $version);
}

if ($before) {
    $n = 0;
    $seen = [];
    foreach (file((string) $efile, FILE_IGNORE_NEW_LINES) ?: [] as $entry) {
        if ($entry === '' || substr($entry, -1) === '/') {
            continue;
        }
        if (isset($seen[$entry])) {
            fail("the zip holds $entry twice");
        }
        $seen[$entry] = true;
        if ($entry === 'SYNAPSEMAIL-RELEASE.json' || $entry === 'SYNAPSEMAIL-RELEASE.sig') {
            continue;
        }
        if ($entry[0] === '/' || strpos($entry, '\\') !== false || preg_match('#(^|/)\.\.?(/|$)#', $entry)) {
            fail("unsafe path in the zip: $entry");
        }
        if (!isset($m['files'][$entry])) {
            fail("zip entry not in the signed list: $entry");
        }
        $n++;
    }
    if ($n !== count($m['files'])) {
        fail('the zip does not hold every signed file');
    }
    echo 'verify-release: SynapseMail ' . $version . " signature and the zip's " . $n . " entries OK (before unpacking)\n";
    exit(0);
}

$found = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($dir) + 1);
    if ($f->isLink()) {
        fail("link in the release: $rel");
    }
    if ($f->isDir()) {
        continue;
    }
    if (!$f->isFile()) {
        fail("not a plain file: $rel");
    }
    if ($rel === 'SYNAPSEMAIL-RELEASE.json' || $rel === 'SYNAPSEMAIL-RELEASE.sig') {
        continue;
    }
    if (!isset($m['files'][$rel])) {
        fail("file not in the signed list: $rel");
    }
    if (!hash_equals((string) $m['files'][$rel], hash_file('sha256', $f->getPathname()))) {
        fail("file does not match the signed list: $rel");
    }
    $found[$rel] = true;
}
$missing = array_diff_key($m['files'], $found);
if ($missing) {
    fail('missing from the release: ' . implode(', ', array_slice(array_keys($missing), 0, 5)));
}
echo 'verify-release: SynapseMail ' . $version . ' signature and ' . count($found) . " files OK\n";
