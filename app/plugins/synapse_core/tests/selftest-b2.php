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
require_once __DIR__ . '/../lib/synapse_backupengine.php';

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
$b2guide = (string) @file_get_contents(__DIR__ . '/../../../../docs/MAILBOX-BACKUP.md');
$check(strpos($b2kit, 'master logins of your mail servers') !== false && strpos($b2kit, 'opens your mail server too') !== false
    && ($b2guide === '' || strpos($b2guide, 'So the recovery key opens your mail server too') !== false),
    'W-R9: the kit and the guide say the recovery key also opens the app data copy, with the mail server logins and the Backblaze key');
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
synapse_backupengine::$test_tmp = $b2dir; // the app's temp folder (no Roundcube here)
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
        && !$rh->invoke($real, 'https://user@api005.backblazeb2.com') && !$rh->invoke($real, 'https://evilbackblazeb2.com')
        // the upload address Backblaze really gives (L-R1, live check): an upload pod on backblaze.com, and nothing else there
        && $rh->invoke($real, 'https://pod-000-1118-15.backblaze.com/b2api/v4/b2_upload_file/abc/c005_v0001')
        && !$rh->invoke($real, 'https://pod-000-1118-15.backblaze.com.attacker.net/b2api/v4/b2_upload_file')
        && !$rh->invoke($real, 'https://evil.backblaze.com.attacker.net/') && !$rh->invoke($real, 'https://backblaze.com.evil/')
        && !$rh->invoke($real, 'https://x.backblaze.com/b2api/v4/b2_upload_file') && !$rh->invoke($real, 'https://backblaze.com/')
        && !$rh->invoke($real, 'http://pod-000-1118-15.backblaze.com/b2api/v4/b2_upload_file')
        && !$rh->invoke($real, 'https://user@pod-000-1118-15.backblaze.com/'),
        'B2: API, download and upload addresses must be https on backblazeb2.com or a Backblaze upload pod, so the key and files go nowhere else');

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

    // review a-R1: an admin page stops waiting for Backblaze after 30 s in all, each request included; cron keeps its own
    $as('G');
    $vt = 1000.0;
    $hist = [];
    $hstack = GuzzleHttp\HandlerStack::create();
    $hstack->push(GuzzleHttp\Middleware::history($hist));
    synapse_mailbackup::$test_http = new GuzzleHttp\Client(['handler' => $hstack]);
    synapse_mailbackup::$test_opt = $b2opt + ['clock' => static function () use (&$vt) { return $vt; }, 'sleep' => static function ($s) use (&$vt) { $vt += $s; }];
    $b2ctl(['faults' => ['b2_authorize_account' => array_fill(0, 7, 'busy')]]);
    synapse_mailbackup::interactive($vt);
    $busy = synapse_mailbackup::connect($b2in);
    synapse_mailbackup::not_interactive();
    $tos = array_map(static function ($t) { return $t['options']['timeout'] ?? null; }, $hist);
    $waited = $vt - 1000.0;
    $check(!$busy['ok'] && $busy['error'] === 'Backblaze is busy right now. Try again in a few minutes.' && $waited <= synapse_mailbackup::ADMIN_SECONDS
        && count($hist) === 2 && $tos === [30.0, 10.0] && synapse_mailbackup::mode() === '' && empty(synapse_mailbackup::$test_settings['b2_app_key']),
        'admin page: a Backblaze that stays busy is given up within 30 s (the last request only gets the time that is left), with a plain "try again" and nothing saved');
    $vt = 1000.0;
    $hist = [];
    $b2ctl(['faults' => ['b2_authorize_account' => array_fill(0, 7, 'busy')]]);
    $cron = synapse_mailbackup::connect($b2in);
    $tos = array_map(static function ($t) { return $t['options']['timeout'] ?? null; }, $hist);
    $check(!$cron['ok'] && strpos($cron['error'], 'It tries again on the next run.') !== false && count($hist) === 6 && $vt - 1000.0 === 100.0 && $tos === array_fill(0, 6, 180.0),
        'scheduled runs keep the saved request timeout (180 s) and all six tries');
    synapse_mailbackup::$test_http = $b2http;
    synapse_mailbackup::$test_opt = $b2opt;
    $b2ctl();
    synapse_mailbackup::$test_settings = null;
}
proc_terminate($b2proc);
proc_close($b2proc);
$b2wipe();
@rmdir("$b2dir/files");
array_map('unlink', glob("$b2dir/*") ?: []);
@rmdir($b2dir);
synapse_backupengine::$test_tmp = null;

/* ---------------- part b: mail servers, routes, the mailbox list ---------------- */

require_once __DIR__ . '/../lib/synapse_mailroutes.php';
$mrdir = sys_get_temp_dir() . '/smroutes-' . bin2hex(random_bytes(4));
mkdir($mrdir);
$mrdb = new synapse_selftest_db("$mrdir/r.db");
$mrdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `username` text, `preferences` text)');
$mrdb->query('CREATE TABLE identities (`identity_id` integer PRIMARY KEY, `user_id` integer, `email` text, `del` integer NOT NULL DEFAULT 0, `standard` integer NOT NULL DEFAULT 0)');
$mrm = synapse_schema::migrate($mrdb);
$mrfake = static function ($provider) {
    return new class($provider) {
        public $db_provider;

        public function __construct($p)
        {
            $this->db_provider = $p;
        }

        public function table_name($t, $q = false)
        {
            return $q ? "`$t`" : $t;
        }
    };
};
$mysql7 = synapse_schema::ddl($mrfake('mysql'), 'synapse_b2_runs') . synapse_schema::ddl($mrfake('mysql'), 'synapse_b2_mailboxes');
$pg7 = synapse_schema::ddl($mrfake('postgres'), 'synapse_b2_servers');
$check($mrm['ok'] && synapse_schema::LATEST === 7 && count($mrdb->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name IN ('synapse_b2_mailboxes_user', 'synapse_b2_runs_mailbox')")->fetchAll()) === 2
    && strpos($mysql7, '`bytes` bigint NOT NULL DEFAULT 0') !== false && strpos($mysql7, '`progress` mediumtext NOT NULL,') !== false && strpos($mysql7, 'AUTO_INCREMENT PRIMARY KEY') !== false
    && strpos($mysql7, '`address` varchar(191) NOT NULL UNIQUE') !== false && strpos($mysql7, "`route` varchar(4) NOT NULL DEFAULT ''") !== false
    && strpos($mysql7, '`password` mediumtext NOT NULL,') !== false && strpos($pg7, '`id` SERIAL PRIMARY KEY') !== false,
    'schema 7: mail servers, the mailbox list and backup runs, with indexes; MySQL gets bigint sizes and text without defaults, PostgreSQL a serial id');

synapse_mailroutes::$test_db = $mrdb;
synapse_mailroutes::$test_ring = $mrring = synapse_secret::make_ring(['k1' => synapse_secret::new_key()], 'k1');
synapse_mailbackup::$test_settings = ['b2' => json_encode(['mode' => 'writer', 'user_optin' => true])];

// what the admin enters for a server
[$sv, $spw, $stest, $serr] = synapse_mailroutes::clean_server(['host' => 'Mail.Example.com', 'security' => 'ssl', 'port' => '', 'domains' => 'Example.com, b.example.org example.com',
    'master_mode' => 'dovecot', 'master_user' => 'backup', 'master_password' => 'pw', 'test_mailbox' => 'A@Example.com']);
$bad = static function (array $in) {
    return array_keys(synapse_mailroutes::clean_server($in + ['host' => 'mail.example.com', 'security' => 'ssl'])[3]);
};
$check(!$serr && $sv['host'] === 'mail.example.com' && $sv['port'] === 993 && $sv['domains'] === 'example.com, b.example.org' && $spw === 'pw' && $stest === 'a@example.com'
    && synapse_mailroutes::clean_server(['host' => 'imap.example.com', 'security' => 'starttls'])[0]['port'] === 143
    && $bad(['host' => 'localhost']) === ['host'] && $bad(['host' => 'localhost', 'private_ok' => '1']) === [] && $bad(['host' => 'x y']) === ['host']
    && $bad(['port' => '70000']) === ['port'] && $bad(['domains' => 'not a domain!']) === ['domains']
    && $bad(['master_mode' => 'authzid', 'master_user' => 'a*b', 'master_password' => 'p', 'test_mailbox' => 'a@example.com']) === ['master_user']
    && $bad(['master_mode' => 'dovecot', 'master_user' => 'backup']) === ['master_password', 'test_mailbox'],
    'mail servers: host, TLS or STARTTLS with their ports, domains and the master login are checked; a local name only for a server marked private');

// R1: the files of a mailbox in the same hosting account
$home = "$mrdir/home";
foreach (['cur', 'new', 'tmp', '.Sent/cur', '.Sent/new'] as $d) {
    mkdir("$home/mail/example.com/alice/$d", 0700, true);
}
file_put_contents("$home/mail/example.com/alice/cur/1.host:2,S", "Subject: a\r\n\r\nx");
file_put_contents("$home/mail/example.com/alice/cur/2.host:2,", "Subject: b\r\n\r\ny");
file_put_contents("$home/mail/example.com/alice/new/3.host", "Subject: c\r\n\r\nz");
synapse_mailroutes::$test_home = $home;
$md = synapse_mailroutes::maildir('Alice@Example.com');
$mt = $md ? synapse_mailroutes::maildir_test($md) : ['ok' => false, 'text' => ''];
$check($md === "$home/mail/example.com/alice" && $mt['ok'] && strpos($mt['text'], 'INBOX has 3 messages, and 1 other folder') !== false
    && synapse_mailroutes::maildir('bob@example.com') === null && synapse_mailroutes::maildir('../alice@example.com') === null && synapse_mailroutes::maildir('a/b@example.com') === null
    && synapse_mailroutes::maildir('alice@../example.com') === null,
    'R1: the Maildir of an address in this account is found and read (INBOX and folders); no other path can be named');

// the list: users who signed in, and mailboxes added by hand
$mrdb->query("INSERT INTO users (user_id, username) VALUES (1, 'alice@example.com'), (2, 'bob'), (3, 'nobody')");
$mrdb->query("INSERT INTO identities (identity_id, user_id, email, standard) VALUES (1, 2, 'Bob@Example.org', 1)");
$carol = synapse_mailroutes::add_mailbox('carol@example.com', '', 'admin');
$n1 = synapse_mailroutes::sync_users();
$mrdb->query("INSERT INTO users (user_id, username) VALUES (4, 'carol@example.com')");
$n2 = synapse_mailroutes::sync_users();
$boxes = synapse_mailroutes::mailboxes();
$byaddr = array_column($boxes, null, 'address');
$check($carol > 0 && $n1 === 2 && $n2 === 0 && count($boxes) === 3 && $byaddr['bob@example.org']['login'] === 'bob' && $byaddr['alice@example.com']['source'] === 'user'
    && $byaddr['carol@example.com']['user_id'] === 4 && $byaddr['carol@example.com']['source'] === 'admin' && !synapse_mailroutes::add_mailbox('Alice@example.com')
    && !isset($boxes[1]['password']),
    'mailbox list: users who signed in are added once (address, else their identity), a hand-added mailbox learns its user, no duplicates, no password in the list');

// routes: R1 files, R2 master login, R3 password, R4 signed in, or none
$mrdb->query("INSERT INTO synapse_b2_servers (id, name, host, port, security, domains, private_ok, master_mode, master_user, master_password, created_at, tested_at)"
    . " VALUES (1, 'Org', 'mail.example.org', 993, 'ssl', 'example.org', 0, 'dovecot', 'backup', ?, 0, 0), (2, 'Any', 'mail.example.net', 993, 'ssl', '', 0, '', '', '', 0, 0)",
    synapse_secret::seal('master-pw', 'b2:server:1', $mrring));
$srv = synapse_mailroutes::servers();
$rt = static function ($addr, $user = 1, $pw = '') use ($srv) {
    return synapse_mailroutes::route(['address' => $addr, 'user_id' => $user, 'password' => $pw], $srv);
};
$check(synapse_mailroutes::server_for('x@example.org', $srv)['id'] === 1 && synapse_mailroutes::server_for('x@other.com', $srv)['id'] === 2
    && synapse_mailroutes::server_for('x@other.com', [1 => $srv[1]]) === null && synapse_mailroutes::master_password($srv[1]) === 'master-pw'
    && $rt('alice@example.com')['route'] === 'R1' && $rt('bob@example.org')['route'] === 'R2' && $rt('dave@example.net', 0, 'sm2:x')['route'] === 'R3'
    && $rt('dave@example.net')['route'] === 'R4' && $rt('dave@example.net', 0)['route'] === '' && strpos($rt('dave@example.net', 0)['why'], 'password') !== false
    && synapse_mailroutes::mailboxes()[$byaddr['alice@example.com']['id']]['effective'] === 'R1' && synapse_mailroutes::mailboxes()[$byaddr['bob@example.org']['id']]['effective'] === 'R2',
    'routes: files on this server first, then a master login, then a stored password, then while signed in; a mailbox with none says what is missing');

// the page showed alice, bob and carol; a mailbox added after it loaded keeps its tick (review W-R5)
$shown_ids = [$byaddr['alice@example.com']['id'], $byaddr['bob@example.org']['id'], $byaddr['carol@example.com']['id']];
$late = (int) synapse_mailroutes::add_mailbox('late@example.net');
$late_before = synapse_mailroutes::mailbox($late)['included'];
$inc = synapse_mailroutes::set_included([$byaddr['alice@example.com']['id'], $byaddr['carol@example.com']['id']], $shown_ids);
$check($late > 0 && $late_before === 1 && synapse_mailroutes::mailbox($late)['included'] === 1,
    'W-R5: Save on the Mailboxes tab changes only the mailboxes the page showed; one added after the page loaded stays included');
synapse_mailroutes::remove_mailbox($late);
$check($inc === ['on' => 0, 'off' => 1] && synapse_mailroutes::mailbox($byaddr['bob@example.org']['id'])['included'] === 0
    && !synapse_mailroutes::remove_mailbox($byaddr['alice@example.com']['id']) && synapse_mailroutes::remove_mailbox($carol) && synapse_mailroutes::mailbox($carol) === null,
    'mailbox list: unticked mailboxes are excluded; only mailboxes added by hand can be removed');
synapse_mailroutes::set_included(array_keys(synapse_mailroutes::mailboxes()), array_keys(synapse_mailroutes::mailboxes()));

// against a local IMAP stand-in over TLS, with a test certificate
$mrcnf = "$mrdir/ossl.cnf";
file_put_contents($mrcnf, "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=localhost\n[ext]\nsubjectAltName=DNS:localhost\nbasicConstraints=CA:TRUE\n");
$mrkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $mrcnf]);
$mrcrt = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $mrkey, ['config' => $mrcnf, 'digest_alg' => 'sha256']), null, $mrkey, 2,
    ['config' => $mrcnf, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256']);
openssl_x509_export($mrcrt, $mrcert);
openssl_pkey_export($mrkey, $mrkeypem, null, ['config' => $mrcnf]);
file_put_contents("$mrdir/ca.pem", $mrcert);
file_put_contents("$mrdir/server.pem", $mrcert . $mrkeypem);
file_put_contents("$mrdir/accounts.json", json_encode(['bob@example.org' => 'bob-pw', 'bob' => 'bob-pw', 'dave@example.net' => 'dave-pw']));
$mrports = [];
foreach ([0, 1] as $i) {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $mrports[] = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
}
$imapproc = proc_open([PHP_BINARY, __DIR__ . '/imapstub.php', (string) $mrports[0], (string) $mrports[1], "$mrdir/server.pem", "$mrdir/accounts.json", 'backup', 'master-pw'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $imappipes);
for ($i = 0; $i < 100 && !($fp = @fsockopen('127.0.0.1', $mrports[1], $en, $es, 0.1)); $i++) {
    usleep(50000);
}
$imapup = (bool) $fp;
$fp && fclose($fp);
$check($imapup, 'IMAP stub: the local stand-in for a mail server runs');
if ($imapup) {
    synapse_mailroutes::$test_ssl = ['cafile' => "$mrdir/ca.pem"];
    $tls = ['id' => 9, 'name' => 'Local', 'host' => 'localhost', 'port' => $mrports[0], 'security' => 'ssl', 'domains' => '', 'private_ok' => 1, 'master_mode' => 'dovecot', 'master_user' => 'backup', 'master_password' => ''];
    $stls = ['port' => $mrports[1], 'security' => 'starttls'] + $tls;
    $t1 = synapse_mailroutes::tls_check($tls);
    $t2 = synapse_mailroutes::tls_check($stls);
    $t3 = synapse_mailroutes::tls_check(['private_ok' => 0] + $tls);
    synapse_mailroutes::$test_ssl = [];
    $t4 = synapse_mailroutes::tls_check($tls);
    synapse_mailroutes::$test_ssl = ['cafile' => "$mrdir/ca.pem"];
    $t5 = synapse_mailroutes::tls_check(['port' => $mrports[1]] + $tls);
    $check($t1['ok'] && $t2['ok'] && !$t3['ok'] && strpos($t3['text'], 'Private or local address') !== false && !$t4['ok'] && strpos($t4['text'], 'not trusted') !== false
        && !$t5['ok'] && strpos($t5['text'], 'TLS') !== false,
        'mail servers: TLS and STARTTLS with a valid certificate pass; a local address needs the private setting; an untrusted certificate or the wrong mode fails with a plain reason');

    $s1 = synapse_mailroutes::test_signin($tls, 'bob@example.org', ['password' => 'bob-pw']);
    $s2 = synapse_mailroutes::test_signin($stls, 'bob@example.org', ['password' => 'bob-pw']);
    $s3 = synapse_mailroutes::test_signin($tls, 'bob@example.org', ['password' => 'wrong']);
    $s4 = synapse_mailroutes::test_signin($tls, 'bob@example.org', ['master' => 'master-pw']);
    $s5 = synapse_mailroutes::test_signin(['master_mode' => 'authzid'] + $tls, 'bob@example.org', ['master' => 'master-pw']);
    $s6 = synapse_mailroutes::test_signin($tls, 'bob@example.org', ['master' => 'wrong']);
    $check($s1['ok'] && strpos($s1['text'], '3 messages') !== false && $s2['ok'] && !$s3['ok'] && strpos($s3['text'], 'refused the password') !== false
        && $s4['ok'] && $s5['ok'] && !$s6['ok'] && strpos($s6['text'], 'master login') !== false,
        'sign-in tests: a mailbox password (TLS and STARTTLS), a Dovecot master user and SASL PLAIN with an authorization id read INBOX; wrong passwords are refused plainly');

    [$nv, $npw, $ntest] = synapse_mailroutes::clean_server(['host' => 'localhost', 'port' => (string) $mrports[0], 'security' => 'ssl', 'private_ok' => '1', 'domains' => 'example.net',
        'master_mode' => 'dovecot', 'master_user' => 'backup', 'master_password' => 'wrong', 'test_mailbox' => 'dave@example.net']);
    $before = count(synapse_mailroutes::servers());
    $no = synapse_mailroutes::save_server($nv, $npw, $ntest);
    $mid = count(synapse_mailroutes::servers());
    $yes = synapse_mailroutes::save_server($nv, 'master-pw', $ntest);
    $saved = synapse_mailroutes::server($yes['id'] ?? 0);
    $check(!$no['ok'] && $mid === $before && $yes['ok'] && $saved && strpos($saved['master_password'], 'sm2:k1:') === 0
        && synapse_mailroutes::master_password($saved) === 'master-pw' && synapse_secret::open($saved['master_password'], 'b2:server:1', $mrring) === null,
        'mail servers: a failed test saves nothing; a passing one stores the master password sealed for this server only');
    synapse_mailroutes::delete_server($saved['id']);

    // R3: a password entered by the admin, tested first
    $mrdb->query("UPDATE synapse_b2_servers SET host = 'localhost', port = ?, private_ok = 1 WHERE id = 2", $mrports[0]);
    $dave = synapse_mailroutes::add_mailbox('dave@example.net');
    $p1 = synapse_mailroutes::set_password(synapse_mailroutes::mailbox($dave), 'wrong');
    $p2 = synapse_mailroutes::set_password(synapse_mailroutes::mailbox($dave), 'dave-pw');
    $dv = synapse_mailroutes::mailbox($dave);
    $tm = synapse_mailroutes::test_mailbox($dave);
    $check(!$p1['ok'] && $p2['ok'] && $dv['password_by'] === 'admin' && strpos($dv['password'], 'sm2:k1:') === 0 && synapse_mailroutes::mailbox_password($dv) === 'dave-pw'
        && $tm['ok'] && $tm['route'] === 'R3' && json_decode(synapse_mailroutes::mailbox($dave)['test_result'], true)['ok'] === true,
        'R3: a mailbox password is stored only after it signed in, sealed for that mailbox; the route test uses it and records the result');

    // R2 through the stored master login, and a mailbox with no route
    $mrdb->query("UPDATE synapse_b2_servers SET host = 'localhost', port = ?, private_ok = 1 WHERE id = 1", $mrports[0]);
    $tb = synapse_mailroutes::test_mailbox($byaddr['bob@example.org']['id']);
    $eve = synapse_mailroutes::add_mailbox('eve@example.net');
    $te = synapse_mailroutes::test_mailbox($eve);
    $check($tb['ok'] && $tb['route'] === 'R2' && !$te['ok'] && $te['route'] === '' && strpos($te['text'], 'No route') !== false,
        'R2: the route test signs in with the master login; a mailbox without a route fails its test with what is missing');

    // the user's own choice (R3 by the user)
    $mrdb->query('DELETE FROM synapse_b2_mailboxes WHERE id = ?', $dave);
    $st0 = synapse_mailroutes::user_state('dave@example.net', 5, 'dave@example.net');
    $o1 = synapse_mailroutes::user_optin(5, 'dave@example.net', 'dave@example.net', 'wrong', true);
    $o2 = synapse_mailroutes::user_optin(5, 'dave@example.net', 'dave@example.net', 'dave-pw', true);
    $st1 = synapse_mailroutes::user_state('dave@example.net', 5, 'dave@example.net');
    $dv = synapse_mailroutes::mailbox_by_address('dave@example.net');
    synapse_mailroutes::user_signed_in(5, 'dave@example.net', 'dave@example.net', 'dave-new-pw');
    $pwnew = synapse_mailroutes::mailbox_password(synapse_mailroutes::mailbox_by_address('dave@example.net'));
    $stb = synapse_mailroutes::user_state('bob@example.org', 2, 'bob');
    synapse_mailbackup::$test_settings = ['b2' => json_encode(['mode' => 'writer', 'user_optin' => false])];
    $stoff = synapse_mailroutes::user_state('eve@example.net', 6, 'eve@example.net');
    $gone = synapse_mailroutes::optin_off_all();
    $check($st0 === ['offer' => true, 'on' => false, 'admin' => false] && !$o1['ok'] && $o2['ok'] && $st1['on'] && $dv['password_by'] === 'user' && $dv['user_id'] === 5
        && $pwnew === 'dave-new-pw' && !$stb['offer'] && !$stoff['offer'] && $gone === 1 && synapse_mailroutes::mailbox_by_address('dave@example.net')['password'] === '',
        'user choice: offered only when the admin allows it and no master login or files cover the mailbox; stored after a test sign-in, renewed at sign-in, deleted when the admin turns it off');
    $u0 = synapse_mailroutes::user_optin(5, 'dave@example.net', 'dave@example.net', 'dave-pw', false);
    $check($u0['ok'], 'user choice: turning it off always works');

    // review b-R1: an address from a user's identity (which the user can edit) never acts on someone else's row
    synapse_mailbackup::$test_settings = ['b2' => json_encode(['mode' => 'writer', 'user_optin' => true])];
    $box = static function ($addr) { return synapse_mailroutes::mailbox_by_address($addr); };
    $ceo = synapse_mailroutes::add_mailbox('ceo@example.net');
    $grace = synapse_mailroutes::add_mailbox('grace@example.net', 'grace@example.net', 'user', 8);
    $mrdb->query("UPDATE synapse_b2_mailboxes SET password = ?, password_by = 'user' WHERE id = ?", synapse_secret::seal('grace-pw', "b2:mbox:$grace", $mrring), $grace);
    $mrdb->query("INSERT INTO users (user_id, username) VALUES (7, 'mallory')");
    $mrdb->query("INSERT INTO identities (identity_id, user_id, email, standard) VALUES (7, 7, 'CEO@example.net', 1)");
    synapse_mailroutes::user_signed_in(7, 'ceo@example.net', 'mallory', 'mallory-pw');
    synapse_mailroutes::user_signed_in(7, 'grace@example.net', 'mallory', 'mallory-pw');
    synapse_mailroutes::sync_users();
    $off = synapse_mailroutes::user_optin(7, 'grace@example.net', 'mallory', 'mallory-pw', false);
    $onm = synapse_mailroutes::user_optin(7, 'ceo@example.net', 'mallory', 'dave-pw', true);
    $stm = synapse_mailroutes::user_state('grace@example.net', 7, 'mallory');
    $check($box('ceo@example.net')['user_id'] === 0 && $box('ceo@example.net')['password'] === '' && $off['ok'] && $onm['ok']
        && synapse_mailroutes::mailbox_password($box('grace@example.net')) === 'grace-pw' && $box('grace@example.net')['user_id'] === 8
        && $stm === ['offer' => false, 'on' => false, 'admin' => false] && synapse_mailroutes::user_state('ceo@example.net', 7, 'mallory')['offer'] === false,
        'b-R1: a user whose address comes from an identity cannot claim a hand-added mailbox, replace or delete another user\'s password, or opt in for it (at sign-in, in the list sync, in Settings)');
    synapse_mailroutes::user_signed_in(7, 'mal@example.net', 'mallory', 'mallory-pw');
    $mal = $box('mal@example.net');
    $listed = synapse_mailroutes::mailboxes()[$mal['id'] ?? 0] ?? [];
    $check($mal && $mal['user_id'] === 7 && $mal['login'] === 'mallory' && $mal['source'] === 'identity' && ($listed['source'] ?? '') === 'identity'
        && synapse_mailroutes::user_address('mallory', 'Mal@Example.net') === ['mal@example.net', 'identity'] && synapse_mailroutes::user_address('Grace@Example.net', 'x@y.z') === ['grace@example.net', 'user'],
        'b-R1: an identity address that nobody uses yet is listed with the real sign-in name as login and marked as coming from the identity');
    synapse_mailroutes::user_signed_in(8, 'grace@example.net', 'grace@example.net', 'grace-new-pw');
    $gnew = synapse_mailroutes::mailbox_password($box('grace@example.net'));
    $goff = synapse_mailroutes::user_optin(8, 'grace@example.net', 'grace@example.net', '', false);
    $frank = synapse_mailroutes::add_mailbox('frank@example.net', 'frank@example.net', 'admin');
    synapse_mailroutes::user_signed_in(9, 'frank@example.net', 'Frank@Example.net', 'frank-pw');
    $mrdb->query("INSERT INTO users (user_id, username) VALUES (10, 'heidi@example.net')");
    $heidi = synapse_mailroutes::add_mailbox('heidi@example.net');
    synapse_mailroutes::sync_users();
    $check($gnew === 'grace-new-pw' && $goff['ok'] && $box('grace@example.net')['password'] === '' && $box('frank@example.net')['user_id'] === 9
        && $box('heidi@example.net')['user_id'] === 10 && synapse_mailroutes::owns($box('frank@example.net'), 9, 'x') && !synapse_mailroutes::owns($box('frank@example.net'), 7, 'frank@example.net'),
        'b-R1: the owner still renews and deletes their password; a hand-added mailbox is claimed when the sign-in name is that address (at sign-in and in the list sync)');
    synapse_mailroutes::$test_ssl = [];
}
proc_terminate($imapproc);
proc_close($imapproc);

// key rotation reaches the master logins and mailbox passwords, each bound to its row
$mrdb->query("UPDATE synapse_b2_mailboxes SET password = ?, password_by = 'admin' WHERE id = ?", synapse_secret::seal('mbox-pw', 'b2:mbox:' . $byaddr['alice@example.com']['id'], $mrring),
    $byaddr['alice@example.com']['id']);
$mrring2 = synapse_secret::make_ring(['k1' => base64_encode($mrring['keys']['k1']), 'k2' => synapse_secret::new_key()], 'k2');
$mrk = synapse_keys::rekey_all($mrdb, $mrring2);
$mrs = $mrdb->query('SELECT master_password FROM synapse_b2_servers WHERE id = 1')->fetchColumn();
$mrp = $mrdb->query('SELECT password FROM synapse_b2_mailboxes WHERE id = ?', $byaddr['alice@example.com']['id'])->fetchColumn();
$check($mrk['done'] >= 2 && strpos($mrs, 'sm2:k2:') === 0 && strpos($mrp, 'sm2:k2:') === 0 && synapse_secret::open($mrs, 'b2:server:1', $mrring2) === 'master-pw'
    && synapse_secret::open($mrp, 'b2:mbox:' . $byaddr['alice@example.com']['id'], $mrring2) === 'mbox-pw' && synapse_secret::open($mrp, 'b2:mbox:999', $mrring2) === null,
    'keys: a key rotation re-encrypts master logins and mailbox passwords, each still bound to its row');
synapse_mailroutes::$test_db = synapse_mailroutes::$test_ring = synapse_mailroutes::$test_home = null;
synapse_mailbackup::$test_settings = null;
unset($mrdb);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mrdir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($mrdir);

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

// part c: the volume format and the backup engine
require __DIR__ . '/selftest-b2run.php';
