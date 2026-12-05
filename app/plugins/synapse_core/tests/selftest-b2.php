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

// Mailbox backups to B2 (CE-015), run from selftest.php (which defines $check, synapse_selftest_db and the autoloader).
// The B2 calls go to tests/b2stub.php under PHP's built-in server; nothing leaves this computer.
if (PHP_SAPI !== 'cli' || !isset($check)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../lib/synapse_mailbackup.php';

$check(synapse_capabilities::needed_by('sodium') === ['updates', 'mailbox backups'], 'capabilities: Overview lists mailbox backups as needing sodium');

if (!synapse_backupkey::available()) {
    $check(false, 'B2: the PHP sodium extension is needed for the mailbox backup checks');

    return;
}

/* ---------------- recovery key, keys made from it, kit, set description ---------------- */

$b2s = synapse_backupkey::create();
$b2t = synapse_backupkey::to_text($b2s);
$check(preg_match('/^([A-Z2-7]{4} ){13}[A-Z2-7]{4}$/', $b2t) === 1 && synapse_backupkey::from_text(strtolower(str_replace(' ', '-', $b2t))) === $b2s,
    'recovery key: 56 characters in 14 groups of 4; case, spaces and dashes do not matter');
$b2typo = $b2t;
$b2typo[5] = $b2typo[5] === 'A' ? 'B' : 'A';
$check(synapse_backupkey::from_text($b2typo, $why1) === null && $why1 === 'typo' && synapse_backupkey::from_text('ABCD EFGH', $why2) === null && $why2 === 'format'
    && synapse_backupkey::from_text(synapse_backup::key_to_text(random_bytes(32)), $why3) === null && $why3 === 'format',
    'recovery key: a typing mistake is told apart from a wrong format, and an app backup key (.smbk) is not taken for it');
$b2d = synapse_backupkey::derive($b2s);
$b2o = synapse_backupkey::derive(synapse_backupkey::create());
$check($b2d == synapse_backupkey::derive($b2s) && strlen($b2d['public']) === 32 && preg_match('/^[0-9A-F]{4}(-[0-9A-F]{4}){3}$/', $b2d['fingerprint'])
    && count(array_unique([$b2d['auth'], $b2d['names'], $b2d['public'], $b2s])) === 4 && $b2d['fingerprint'] !== $b2o['fingerprint'],
    'recovery key: the same key always makes the same public key, authentication key and name key, all different from each other');
$b2sealed = sodium_crypto_box_seal('a file key', $b2d['public']);
$check(sodium_crypto_box_seal_open($b2sealed, $b2d['keypair']) === 'a file key' && sodium_crypto_box_seal_open($b2sealed, $b2o['keypair']) === false,
    'recovery key: the public half alone seals a file key; only the recovery key opens it');
$b2set = ['created' => '2026-12-05T10:00:00Z', 'current' => $b2d['fingerprint'], 'writer' => ['install' => 'aaaaaaaaaaaaaaaa', 'since' => '2026-12-05T10:00:00Z'],
    'keys' => [['fingerprint' => $b2d['fingerprint'], 'public' => base64_encode($b2d['public']), 'since' => '2026-12-05']]];
$b2json = synapse_backupkey::set_json($b2set, $b2d['auth']);
$b2r = synapse_backupkey::set_read($b2json);
$b2evil = $b2r;
$b2evil['keys'] = [['fingerprint' => $b2o['fingerprint'], 'public' => base64_encode($b2o['public']), 'since' => '2026-12-05']];
$b2evil['current'] = $b2o['fingerprint'];
$b2bad = json_decode($b2json, true);
$b2bad['keys'][0]['fingerprint'] = $b2o['fingerprint'];
$check($b2r !== null && synapse_backupkey::set_ok($b2r, $b2d['auth']) && !synapse_backupkey::set_ok($b2r, $b2o['auth']) && !synapse_backupkey::set_ok($b2evil, $b2d['auth'])
    && synapse_backupkey::set_read(json_encode($b2bad)) === null && synapse_backupkey::set_read('{"format":"x"}') === null
    && strpos($b2json, '@') === false && strpos($b2json, 'aaaaaaaaaaaaaaaa') !== false,
    'backup set: the description is tagged with the authentication key; a swapped public key or a fingerprint that does not fit is refused');
$b2kit = synapse_backupkey::kit($b2s, ['bucket_name' => 'my-mail-backups', 'bucket_id' => 'e73ede9969c64427a54b0d14', 'path' => 'mail/backups', 'version' => '3.7.0', 'created' => 0]);
$b2kp = synapse_backupkey::kit_parse($b2kit);
$check(synapse_backupkey::from_text($b2kp['key'] ?? '') === $b2s && ($b2kp['bucket_name'] ?? '') === 'my-mail-backups' && ($b2kp['bucket_id'] ?? '') === 'e73ede9969c64427a54b0d14'
    && ($b2kp['path'] ?? '') === 'mail/backups' && strpos($b2kit, $b2d['fingerprint']) !== false && strpos($b2kit, "\u{2014}") === false
    && strpos(synapse_backupkey::readme(), "\u{2014}") === false && strpos($b2kit, 'prefix "mail/backups/"') !== false,
    'recovery kit: holds the key, the fingerprint, the bucket and the path, and reads back');
$b2h = synapse_backupkey::hashed_name($b2d['names'], 'Alice@Example.com');
$check(preg_match('/^m-[a-z2-7]{26}$/', $b2h) && $b2h === synapse_backupkey::hashed_name($b2d['names'], ' alice@example.com')
    && $b2h !== synapse_backupkey::hashed_name($b2o['names'], 'alice@example.com') && $b2h !== synapse_backupkey::hashed_name($b2d['names'], 'bob@example.com'),
    'privacy names: a keyed hash per address, the same for any case, different per recovery key');

/* ---------------- what the admin enters ---------------- */

[$b2c, $b2k, $b2e] = synapse_mailbackup::clean_connection(['bucket_name' => ' my-mail-backups ', 'bucket_id' => 'e73ede9969c64427a54b0d14', 'key_id' => '005f3e9a8c2b4d10000000001',
    'app_key' => 'K005abcdefghijklmnopqrstuvwxyz0', 'path' => 'mail/backups']);
$check(!$b2e && $b2c['bucket_name'] === 'my-mail-backups' && $b2c['path'] === 'mail/backups' && $b2k === 'K005abcdefghijklmnopqrstuvwxyz0',
    'B2 settings: a normal connection is accepted');
$b2bad_paths = ['', '/mail', 'mail/', 'mail//x', 'a/../b', 'a/./b', 'mail backups', "mail\nx", str_repeat('a', 201), 'ma%il'];
$check(count(array_filter($b2bad_paths, static function ($p) { return synapse_mailbackup::clean_path($p) !== null; })) === 0
    && synapse_mailbackup::clean_path('a.b_c-d/2026') === 'a.b_c-d/2026',
    'B2 settings: a path has no leading or trailing "/", no empty, "." or ".." folder, and only safe characters');
[, , $b2e2] = synapse_mailbackup::clean_connection(['bucket_name' => 'b2-reserved', 'bucket_id' => 'x y', 'key_id' => '', 'app_key' => 'short', 'path' => '']);
$check(array_keys($b2e2) === ['bucket_name', 'bucket_id', 'key_id', 'path', 'app_key'], 'B2 settings: every wrong field is named');
[$b2op, $b2oe] = synapse_mailbackup::clean_options(['enabled' => '1', 'timeout' => '180', 'retention' => '30', 'budget' => '4', 'schedule' => '02:30', 'names' => 'hashed']);
[, $b2oe2] = synapse_mailbackup::clean_options(['timeout' => '5', 'retention' => '0', 'budget' => '15', 'schedule' => '24:00']);
$check(!$b2oe && $b2op === ['enabled' => true, 'timeout' => 180, 'retention' => 30, 'budget' => 4, 'schedule' => '02:30', 'names' => 'hashed']
    && array_keys($b2oe2) === ['timeout', 'retention', 'budget', 'schedule'],
    'B2 settings: timeout 30 to 600 s, retention 1 to 3650 days, 1 to 14 minutes per run, a daily time');
$check(synapse_b2::encode_name('a b+c/ü~x') === 'a%20b%2Bc/%C3%BC~x', 'B2: names keep "/", "+" becomes %2B, other bytes are percent-encoded');

/* ---------------- the client against the stub ---------------- */

$b2dir = sys_get_temp_dir() . '/smb2-' . bin2hex(random_bytes(4));
mkdir($b2dir);
$b2sock = stream_socket_server('tcp://127.0.0.1:0');
$b2port = (int) substr(strrchr(stream_socket_get_name($b2sock, false), ':'), 1);
fclose($b2sock);
$b2proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$b2port", __DIR__ . '/b2stub.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $b2pipes, null, ['B2STUB_DIR' => $b2dir] + getenv());
for ($i = 0; $i < 100 && !($b2fp = @fsockopen('127.0.0.1', $b2port, $en, $es, 0.1)); $i++) {
    usleep(50000);
}
$b2up = (bool) $b2fp;
$b2fp && fclose($b2fp);
$check($b2up, 'B2 stub: the local stand-in for Backblaze runs');

$b2cfg = ['key_id' => '00stubkeyid0000000000001', 'app_key' => 'K00stubApplicationKey00000000', 'bucket_id' => 'b2stubbucket000000000001', 'bucket_name' => 'synapse-stub-bucket', 'timeout' => 10];
$b2opt = ['auth_url' => "http://127.0.0.1:$b2port", 'hosts' => '~^http://127\.0\.0\.1:' . $b2port . '(/|$)~'];
$b2http = new GuzzleHttp\Client();
$b2slept = [];
$b2mk = static function (array $over = [], array $o = []) use ($b2cfg, $b2opt, $b2http, &$b2slept) {
    $b = new synapse_b2($over + $b2cfg, $b2http, $o + $b2opt);
    $b->sleep = static function ($s) use (&$b2slept) { $b2slept[] = $s; };

    return $b;
};
$b2ctl = static function (array $c = []) use ($b2dir) {
    file_put_contents("$b2dir/ctl.json", json_encode($c));
};
$b2calls = static function ($reset = false) use ($b2dir) {
    $st = json_decode((string) @file_get_contents("$b2dir/state.json"), true) ?: [];
    if ($reset && $st) {
        $st['calls'] = [];
        file_put_contents("$b2dir/state.json", json_encode($st));
    }

    return $st['calls'] ?? [];
};
$b2files = static function () use ($b2dir) {
    $st = json_decode((string) @file_get_contents("$b2dir/state.json"), true) ?: [];

    return array_keys($st['files'] ?? []);
};
$b2wipe = static function () use ($b2dir) {
    @unlink("$b2dir/state.json");
    @unlink("$b2dir/ctl.json");
    array_map('unlink', glob("$b2dir/files/*") ?: []);
};

if ($b2up) {
    $b2ctl();
    $t = $b2mk()->test('synapsemail');
    $check($t['ok'] && $t['facts']['bucket_limited'] === true && $b2files() === [] && count(array_intersect(['b2_upload_file', 'download', 'b2_delete_file_version'], $b2calls())) === 3,
        'B2 test: sign-in, rights, listing, then a probe file written, read back and deleted (nothing left)');
    $check(($t = $b2mk(['app_key' => 'K00wrongApplicationKey0000000'])->test('synapsemail'))['step'] === 'authorize' && strpos($t['error'], 'key ID or key is wrong') !== false
        && strpos(json_encode($t), 'K00wrong') === false,
        'B2 test: a wrong key stops at sign-in and the key is never in the message');
    $b2ctl(['allowed' => ['buckets' => [['id' => 'otherbucket00000000000001', 'name' => 'other-bucket']]]]);
    $t1 = $b2mk()->test('synapsemail');
    $b2ctl();
    $t2 = $b2mk(['bucket_name' => 'wrong-name-here'])->test('synapsemail');
    $b2ctl(['allowed' => ['buckets' => null]]);
    $t3 = $b2mk(['bucket_name' => 'wrong-name-here'])->test('synapsemail');
    $t4 = $b2mk(['bucket_id' => 'unknownbucket00000000001'])->test('synapsemail');
    $check($t1['step'] === 'bucket' && $t2['step'] === 'bucket' && strpos($t2['error'], 'synapse-stub-bucket') !== false && $t3['step'] === 'read'
        && $t3['facts']['bucket_limited'] === false && $t4['step'] === 'list' && strpos($t4['error'], 'does not know this bucket ID') !== false && $b2files() === [],
        'B2 test: a bucket the key may not use, a name that belongs to another ID (also with an all-buckets key, by the probe) and an unknown ID are found');
    $b2ctl(['allowed' => ['capabilities' => ['listFiles', 'readFiles', 'writeFiles']]]);
    $t5 = $b2mk()->test('synapsemail');
    $b2ctl(['allowed' => ['namePrefix' => 'other/']]);
    $t6 = $b2mk()->test('synapsemail');
    $b2ctl(['allowed' => ['namePrefix' => 'synapsemail/']]);
    $t7 = $b2mk()->test('synapsemail');
    $check($t5['step'] === 'capabilities' && strpos($t5['error'], 'deleteFiles') !== false && $t6['step'] === 'prefix' && strpos($t6['error'], '"other/"') !== false && $t7['ok'],
        'B2 test: a missing right is named; a key limited to another prefix is refused, one limited to the path is fine');

    $b2ctl();
    $b = $b2mk();
    $b->put_data('a/2026-12-01/x@example.com/000001.smb', 'one');
    $b->put_data('a/2026-12-02/y+z@example.com/000001.smb', 'two');
    $b->put_data('a/SYNAPSEMAIL-BACKUP.json', 'v1');
    $b->put_data('a/SYNAPSEMAIL-BACKUP.json', 'v2');
    $l = $b->list('a/', '/');
    $p1 = $b->list('a/', null, null, 1);
    $p2 = $b->list('a/', null, $p1['next'], 1);
    $sink = "$b2dir/sink.bin";
    $got = $b->get('a/2026-12-02/y+z@example.com/000001.smb', $sink) === 3 && file_get_contents($sink) === 'two';
    $check(array_column($l['files'], 'name') === ['a/2026-12-01/', 'a/2026-12-02/', 'a/SYNAPSEMAIL-BACKUP.json'] && $l['files'][0]['folder'] && !$l['files'][2]['folder']
        && count($p1['files']) === 1 && $p1['next'] === 'a/2026-12-02/y+z@example.com/000001.smb' && $p2['files'][0]['name'] === $p1['next'] && $got
        && $b->get_data('a/SYNAPSEMAIL-BACKUP.json') === 'v2' && $b->get_data('a/none') === null,
        'B2: upload, folders by delimiter, paging, download by name ("+" kept) with its hash, the newest version, a missing file');
    $check($b->delete('a/SYNAPSEMAIL-BACKUP.json') === 2 && $b->get_data('a/SYNAPSEMAIL-BACKUP.json') === null && count($b2files()) === 2,
        'B2: delete removes every version of a file and nothing else');
    $b2ctl(['bad_sha' => true]);
    try {
        $b->get('a/2026-12-01/x@example.com/000001.smb', $sink);
        $e = null;
    } catch (synapse_store_error $e) {
    }
    $check($e && $e->reason === 'hash' && !is_file($sink), 'B2: a download that does not match its hash is refused and removed');
    $b2ctl();
    try {
        $b->get_data('a/2026-12-01/x@example.com/000001.smb', 2);
        $e = null;
    } catch (synapse_store_error $e) {
    }
    $check($e && $e->reason === 'too_large', 'B2: a small file that is larger than expected is refused');

    // retries
    $b2slept = [];
    $b2calls(true);
    $b2ctl(['faults' => ['b2_list_file_names' => ['slow', 503, 503]]]);
    $r = $b2mk()->list('a/', '/');
    $check(count($r['files']) === 2 && $b2slept === [7, 2, 4], 'B2: 429 waits as long as Retry-After says, 503 waits 1, 2, 4 ... seconds, then the call succeeds');
    $b2slept = [];
    $b2calls(true);
    $b2ctl(['faults' => ['b2_list_file_names' => ['expired']]]);
    $r = $b2mk()->list('a/', '/');
    $check(count($r['files']) === 2 && count(array_keys($b2calls(), 'b2_authorize_account')) === 2 && $b2slept === [],
        'B2: an expired token is renewed once by signing in again');
    $b2calls(true);
    $b2ctl(['faults' => ['b2_upload_file' => [503, 'expired', 'limit']]]);
    $b = $b2mk();
    $up = $b->put_data('a/retry.bin', 'payload');
    $check(!empty($up['id']) && count(array_keys($b2calls(), 'b2_get_upload_url')) === 4 && $b->get_data('a/retry.bin') === 'payload',
        'B2: an upload that gets 503, an expired upload token or a busy token takes a new upload URL and succeeds');
    $b2slept = [];
    $b2ctl(['faults' => ['b2_list_file_names' => [503, 503, 503, 503, 503, 503, 503]]]);
    try {
        $b2mk()->list('a/');
        $e = null;
    } catch (synapse_store_error $e) {
    }
    $check($e && $e->status === 503 && count($b2slept) === 5 && strpos($e->getMessage(), 'busy') !== false, 'B2: retries stop after six tries with a plain message');
    $b2slept = [];
    $b2ctl(['faults' => ['b2_list_file_names' => [503]]]);
    try {
        $b2mk([], ['deadline' => microtime(true) + 0.5])->list('a/');
        $e = null;
    } catch (synapse_store_error $e) {
    }
    $check($e && $b2slept === [], 'B2: no retry starts when it would run past the run\'s deadline');
    $b2ctl(['api_url' => 'http://evil.example']);
    try {
        $b2mk()->authorize();
        $e = null;
    } catch (synapse_store_error $e) {
    }
    $b2ctl(['upload_url' => 'https://evil.example']);
    try {
        $b2mk()->put_data('a/x', 'x');
        $e2 = null;
    } catch (synapse_store_error $e2) {
    }
    $real = new synapse_b2($b2cfg);
    $rh = new ReflectionMethod($real, 'url_ok');
    $rh->setAccessible(true);
    $check($e && $e->reason === 'bad_answer' && $e2 && $e2->reason === 'bad_answer' && $rh->invoke($real, 'https://api005.backblazeb2.com')
        && $rh->invoke($real, 'https://f005.backblazeb2.com') && !$rh->invoke($real, 'http://api005.backblazeb2.com') && !$rh->invoke($real, 'https://backblazeb2.com.evil.example')
        && !$rh->invoke($real, 'https://user@api005.backblazeb2.com') && !$rh->invoke($real, 'https://evilbackblazeb2.com'),
        'B2: API, download and upload addresses must be https on backblazeb2.com, so the key and files go nowhere else');

    /* ---------------- connection, recovery key, adopting on a new install, take over ---------------- */

    $b2wipe();
    $b2ctl();
    synapse_mailbackup::$test_ring = synapse_secret::make_ring(['k1' => synapse_secret::new_key()], 'k1');
    synapse_mailbackup::$test_http = $b2http;
    synapse_mailbackup::$test_opt = $b2opt;
    $b2in = ['bucket_name' => $b2cfg['bucket_name'], 'bucket_id' => $b2cfg['bucket_id'], 'key_id' => $b2cfg['key_id'], 'app_key' => $b2cfg['app_key'], 'path' => 'synapsemail'];
    $installs = [];
    $as = static function ($name) use (&$installs) {
        // switch to another install's settings (each has its own install id)
        static $cur = null;
        if ($cur !== null) {
            $installs[$cur] = synapse_mailbackup::$test_settings;
        }
        $cur = $name;
        synapse_mailbackup::$test_settings = $installs[$name] ?? [];
    };

    // Server A: new backup set
    $as('A');
    $bad = synapse_mailbackup::connect(['app_key' => 'K00wrongApplicationKey0000000'] + $b2in);
    $check(!$bad['ok'] && synapse_mailbackup::mode() === '' && empty(synapse_mailbackup::$test_settings['b2_app_key']), 'connect: a failed test saves nothing');
    $c1 = synapse_mailbackup::connect($b2in);
    $check($c1['ok'] && $c1['mode'] === 'connected' && strpos(synapse_mailbackup::$test_settings['b2_app_key'], 'sm2:k1:') === 0
        && strpos(synapse_mailbackup::$test_settings['b2'], $b2cfg['app_key']) === false && synapse_mailbackup::app_key() === $b2cfg['app_key'],
        'connect: a passing test saves the connection; the application key is stored sealed only');
    $k1 = synapse_mailbackup::key_create();
    $c = synapse_mailbackup::config();
    $check($k1['ok'] && $c['pending_fingerprint'] === $k1['fingerprint'] && strpos(json_encode(synapse_mailbackup::$test_settings), str_replace(' ', '', $k1['key'])) === false
        && strpos(json_encode(synapse_mailbackup::$test_settings), $k1['key']) === false && $b2files() === [],
        'recovery key: made and shown once; this server stores only its public half until it is confirmed');
    $wrong = synapse_mailbackup::key_confirm(synapse_backupkey::to_text(synapse_backupkey::create()));
    $typo = $k1['key'];
    $typo[0] = $typo[0] === 'A' ? 'B' : 'A';
    $typo = synapse_mailbackup::key_confirm($typo);
    $check(!$wrong['ok'] && strpos($wrong['error'], 'different key') !== false && !$typo['ok'] && strpos($typo['error'], 'wrong') !== false && synapse_mailbackup::mode() === 'connected',
        'recovery key: confirming with another key or with a typo is refused, backups do not start');
    $ok = synapse_mailbackup::key_confirm(synapse_backupkey::kit_parse($k1['kit'])['key']);
    $setA = synapse_backupkey::set_read((string) $b2mk()->get_data('synapsemail/SYNAPSEMAIL-BACKUP.json'));
    $check($ok['ok'] && synapse_mailbackup::mode() === 'writer' && $setA && $setA['current'] === $k1['fingerprint'] && $setA['writer']['install'] === synapse_mailbackup::install_id()
        && in_array('synapsemail/README-RESTORE.txt', $b2files(), true) && strpos(synapse_mailbackup::$test_settings['b2_auth'], 'sm2:k1:') === 0
        && synapse_mailbackup::check_writer()['ok'],
        'recovery key: confirmed from the kit; the backup set description and README are written, and this install is the writer');
    $check(synapse_mailbackup::key_check($k1['key'])['result'] === 'current' && synapse_mailbackup::key_check(synapse_backupkey::to_text(synapse_backupkey::create()))['result'] === 'other',
        'recovery key: "Check a recovery key" tells the current key from another one');

    // Server B: a new install finds the set and adopts it with the kit
    $as('B');
    $f = synapse_mailbackup::connect($b2in);
    $check($f['ok'] && $f['mode'] === 'found' && synapse_mailbackup::config()['found']['current'] === $k1['fingerprint'], 'new install: the backups at the path are found and wait for their key');
    $no = synapse_mailbackup::adopt(synapse_backupkey::to_text(synapse_backupkey::create()));
    $yes = synapse_mailbackup::adopt($k1['key']);
    $cB = synapse_mailbackup::config();
    $check(!$no['ok'] && strpos($no['error'], 'does not belong') !== false && $yes['ok'] && $cB['mode'] === 'reader' && !$cB['old_key']
        && $cB['public'] === base64_encode(synapse_backupkey::derive(synapse_backupkey::from_text($k1['key']))['public']),
        'new install: a foreign key is refused; the right key adopts the set (restore only), with the public key made from the key, not read from the bucket');
    $check(!synapse_mailbackup::key_create()['ok'] && !synapse_mailbackup::check_writer()['ok'], 'new install: while restore only, it neither makes keys nor writes');
    $tk = synapse_mailbackup::take_over();
    $as('A');
    $wA = synapse_mailbackup::check_writer();
    $check($tk['ok'] && !$wA['ok'] && !empty($wA['taken']) && synapse_mailbackup::mode() === 'reader' && strpos($wA['error'], 'took over') !== false,
        'take over: the new install writes from now on; the old one sees it at its next check and stops writing');
    $as('B');
    $check(synapse_mailbackup::check_writer()['ok'], 'take over: the new install passes the writer check');

    // B replaces the key; an install with the old kit can still restore the old backups but not take over
    $k2 = synapse_mailbackup::key_create();
    $r2 = synapse_mailbackup::key_confirm($k2['key']);
    $setB = synapse_backupkey::set_read((string) $b2mk()->get_data('synapsemail/SYNAPSEMAIL-BACKUP.json'));
    $check($r2['ok'] && $r2['replaced'] === $k1['fingerprint'] && $setB['current'] === $k2['fingerprint'] && count($setB['keys']) === 2 && synapse_mailbackup::check_writer()['ok'],
        'replace key: the new key becomes current, the old one stays listed for the backups made with it');
    $as('C');
    $cC = synapse_mailbackup::connect($b2in, $k1['key']);
    $check($cC['ok'] && $cC['mode'] === 'reader' && $cC['old_key'] && !synapse_mailbackup::take_over()['ok'],
        'older kit: connecting with it in one step gives restore only for the older backups, no take over');
    $as('D');
    $cD = synapse_mailbackup::connect($b2in, $k2['key']);
    $check($cD['ok'] && $cD['mode'] === 'reader' && !$cD['old_key'], 'current kit: connecting with it in one step adopts the set');
    $as('E');
    $cE = synapse_mailbackup::connect(['path' => 'nothing-here'] + $b2in, $k2['key']);
    $check(!$cE['ok'] && strpos($cE['error'], 'No SynapseMail backups') !== false && synapse_mailbackup::mode() === '',
        'a kit used with a path that holds no backups is refused (nothing saved), so a typo in the path does not start a new set');

    // someone with bucket access but no key rewrites the description with their own public key
    $evil = synapse_backupkey::create();
    $ed = synapse_backupkey::derive($evil);
    $fake = $setB;
    unset($fake['tag']);
    $fake['keys'][] = ['fingerprint' => $ed['fingerprint'], 'public' => base64_encode($ed['public']), 'since' => '2026-12-06'];
    $fake['current'] = $ed['fingerprint'];
    $fake['writer'] = ['install' => 'ffffffffffffffff', 'since' => '2026-12-06T00:00:00Z'];
    $b2mk()->put_data('synapsemail/SYNAPSEMAIL-BACKUP.json', synapse_backupkey::set_json($fake, $ed['auth']));
    $as('B');
    $wB = synapse_mailbackup::check_writer();
    $as('F');
    $cF = synapse_mailbackup::connect($b2in, $k2['key']);
    $check(!$wB['ok'] && empty($wB['taken']) && strpos($wB['error'], 'paused') !== false && $cF['ok'] && $cF['old_key']
        && synapse_mailbackup::config()['public'] === base64_encode(synapse_backupkey::derive(synapse_backupkey::from_text($k2['key']))['public']),
        'a description rewritten without the key pauses the writer, and a new install never takes the stranger\'s public key');

    // a changed application key for the same set keeps the state; another path is refused while a set is in use
    $as('B');
    $b2mk()->put_data('synapsemail/SYNAPSEMAIL-BACKUP.json', synapse_backupkey::set_json($setB + ['x' => 1], synapse_backupkey::derive(synapse_backupkey::from_text($k2['key']))['auth']));
    $re = synapse_mailbackup::connect(['app_key' => ''] + $b2in);
    $mv = synapse_mailbackup::connect(['path' => 'elsewhere'] + $b2in);
    $check($re['ok'] && synapse_mailbackup::mode() === 'writer' && !$mv['ok'] && strpos($mv['error'], 'Disconnect') !== false,
        'connect again: the same set with the stored key keeps the state; another path needs a disconnect first');
    synapse_mailbackup::disconnect();
    $check(synapse_mailbackup::mode() === '' && synapse_mailbackup::app_key() === null && in_array('synapsemail/SYNAPSEMAIL-BACKUP.json', $b2files(), true),
        'disconnect: this server forgets the connection and keys; the bucket keeps the backups');
    synapse_mailbackup::$test_settings = null;
}
proc_terminate($b2proc);
proc_close($b2proc);
$b2wipe();
@rmdir("$b2dir/files");
array_map('unlink', glob("$b2dir/*") ?: []);
@rmdir($b2dir);

// key rotation reaches the sealed backup settings
$b2kdir = sys_get_temp_dir() . '/smb2k-' . bin2hex(random_bytes(4));
mkdir($b2kdir);
$b2kdb = new synapse_selftest_db("$b2kdir/k.db");
synapse_schema::migrate($b2kdb);
$b2kdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$b2k1 = synapse_secret::make_ring(['k1' => synapse_secret::new_key()], 'k1');
$b2k12 = synapse_secret::make_ring($b2kk = ['k1' => base64_encode($b2k1['keys']['k1']), 'k2' => synapse_secret::new_key()], 'k2');
foreach (synapse_mailbackup::sealed_rows() as $row => $ctx) {
    $b2kdb->query('INSERT INTO synapse_settings (k, v) VALUES (?, ?)', $row, synapse_secret::seal("plain-$row", $ctx, $b2k1));
}
$b2kdb->query("INSERT INTO synapse_settings (k, v) VALUES ('b2', '{}')");
$b2rk = synapse_keys::rekey_all($b2kdb, $b2k12);
$b2rows = $b2kdb->query('SELECT k, v FROM synapse_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$check($b2rk['done'] >= 3 && strpos($b2rows['b2_auth'], 'sm2:k2:') === 0 && synapse_secret::open($b2rows['b2_app_key'], 'b2:admin', $b2k12) === 'plain-b2_app_key'
    && synapse_secret::open($b2rows['b2_names'], 'b2:auth', $b2k12) === null && $b2rows['b2'] === '{}',
    'keys: a key rotation re-encrypts the sealed backup settings, each still bound to its own purpose');
unset($b2kdb);
array_map('unlink', glob("$b2kdir/*") ?: []);
rmdir($b2kdir);
