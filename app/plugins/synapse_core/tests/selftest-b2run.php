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

// Mailbox backups, part c (CE-015): the volume format and the backup engine. Run from selftest-b2.php; everything runs
// against local stand-ins (tests/b2stub.php, tests/imapstub.php), a Maildir and a small SQLite file in a temp folder.
if (PHP_SAPI !== 'cli' || !isset($check)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../lib/synapse_backupengine.php';
require_once __DIR__ . '/../lib/synapse_backuprestore.php';

$rk = synapse_backupkey::derive(synapse_backupkey::create());
$rdir = sys_get_temp_dir() . '/smrun-' . bin2hex(random_bytes(4));
mkdir($rdir);

/* ---------------- the volume format ---------------- */

$big = str_repeat("Lorem ipsum dolor sit amet, 0123456789\r\n", 70000); // about 2.7 MB
$vfile = "$rdir/v.smb";
$vfp = fopen($vfile, 'w+b');
$v = new synapse_backupvolume($vfp, $rk['public'], 'p/2026-12-05/a@example.com/000001.smb');
$v->begin(['f' => 'INBOX', 'u' => 1, 'fl' => ['\\Seen'], 'd' => '05-Dec-2026 10:00:00 +0000', 'n' => 5]);
$v->data('Hello');
$v->end();
$v->begin(['f' => 'INBOX', 'u' => 2, 'fl' => [], 'd' => '', 'n' => strlen($big)]);
$sink = $v->sink();
foreach (str_split($big, 8192) as $piece) {
    fwrite($sink, $piece);
}
fclose($sink);
$v->end();
$v->begin(['f' => 'INBOX', 'u' => 3, 'fl' => [], 'd' => '', 'n' => 9]);
$v->cancel();
$vinfo = $v->close(true);
$vread = static function ($file, $kp, $name, &$msgs = null) {
    $msgs = [];
    $cur = null;
    $fp = fopen($file, 'rb');
    try {
        return synapse_backupvolume::read($fp, $kp, $name, static function ($type, $payload) use (&$msgs, &$cur) {
            if ($type === 'M' || $type === 'A') {
                $cur = json_decode($payload, true) + ['body' => ''];
            } elseif ($type === 'D') {
                $cur['body'] .= $payload;
            } elseif ($type === 'E') {
                $msgs[] = $cur;
                $cur = null;
            } else {
                $cur = null;
            }
        });
    } finally {
        fclose($fp);
    }
};
$r1 = $vread($vfile, $rk['keypair'], 'p/2026-12-05/a@example.com/000001.smb', $m1);
$check($vinfo['messages'] === 2 && $r1['sha256'] === $vinfo['sha256'] && $r1['sha256'] === hash_file('sha256', $vfile) && count($m1) === 2
    && $m1[0]['body'] === 'Hello' && $m1[0]['fl'] === ['\\Seen'] && $m1[1]['body'] === $big && $vinfo['size'] < strlen($big) + 4096
    && strpos((string) file_get_contents($vfile), 'Lorem ipsum') === false,
    'volume: messages in 1 MiB pieces (also through the stream the IMAP client writes to) come back whole; a dropped message is left out; nothing readable in the file');
$verr = static function (callable $fn) {
    try {
        $fn();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};
$raw = (string) file_get_contents($vfile);
$other = synapse_backupkey::derive(synapse_backupkey::create());
$hl = unpack('n', substr($raw, 5, 2))[1];
$pos = 5 + 2 + $hl + 80 + 24;
$chunks = [];
while ($pos < strlen($raw)) {
    $len = unpack('N', substr($raw, $pos, 4))[1];
    $chunks[] = [$pos, 4 + $len];
    $pos += 4 + $len;
}
$tamper = static function ($bytes) use ($rdir, $vread, $verr, $rk) {
    file_put_contents("$rdir/t.smb", $bytes);

    return $verr(static function () use ($vread, $rdir, $rk) { $vread("$rdir/t.smb", $rk['keypair'], 'p/2026-12-05/a@example.com/000001.smb'); });
};
$e1 = $verr(static function () use ($vread, $vfile, $rk) { $vread($vfile, $rk['keypair'], 'p/2026-12-05/b@example.com/000001.smb'); });
$e2 = $verr(static function () use ($vread, $vfile, $other) { $vread($vfile, $other['keypair'], 'p/2026-12-05/a@example.com/000001.smb'); });
$flip = $raw;
$flip[$chunks[1][0] + 100] = chr(ord($flip[$chunks[1][0] + 100]) ^ 1);
$e3 = $tamper($flip);
$e4 = $tamper(substr($raw, 0, end($chunks)[0]));
$e5 = $tamper($raw . 'x');
$swap = $raw;
$swap = substr($raw, 0, $chunks[1][0]) . substr($raw, $chunks[2][0], $chunks[2][1]) . substr($raw, $chunks[1][0], $chunks[1][1]) . substr($raw, $chunks[2][0] + $chunks[2][1]);
$e6 = $tamper($swap);
$check(strpos($e1, 'another place') !== false && strpos($e2, 'not encrypted for this recovery key') !== false && strpos($e3, 'damaged') !== false
    && strpos($e4, 'incomplete') !== false && strpos($e5, 'after its end') !== false && strpos($e6, 'damaged') !== false,
    'volume: refused when moved to another path, opened with another key, changed, cut before its last part, extended, or its parts reordered');

$mname = 'p/2026-12-05/a@example.com/manifest.smb';
$mf = synapse_backupvolume::manifest_bytes(['day' => '2026-12-05', 'volumes' => [['name' => '000001.smb', 'sha256' => $vinfo['sha256']]]], $rk['public'], $rk['auth'], $mname);
$mok = synapse_backupvolume::manifest_read($mf, $rk['keypair'], $rk['auth'], $mname);
// someone with bucket access and the public key, but not the recovery key, writes a manifest of their own
$fake = synapse_backupvolume::manifest_bytes(['day' => '2026-12-05', 'volumes' => []], $rk['public'], $other['auth'], $mname);
$e7 = $verr(static function () use ($fake, $rk, $mname) { synapse_backupvolume::manifest_read($fake, $rk['keypair'], $rk['auth'], $mname); });
$e8 = $verr(static function () use ($mf, $rk) { synapse_backupvolume::manifest_read($mf, $rk['keypair'], $rk['auth'], 'p/2026-12-04/a@example.com/manifest.smb'); });
$check($mok['volumes'][0]['sha256'] === $vinfo['sha256'] && $mok['format'] === synapse_backupvolume::MANIFEST_FORMAT && strpos($e7, 'not written by an install with this recovery key') !== false
    && strpos($e8, 'another place') !== false,
    'manifest: opens with the recovery key; one made with only the public key is refused (its tag is wrong), and one moved to another day is refused');

/* ---------------- the engine against local stand-ins ---------------- */

$free_port = static function () {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $p = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);

    return $p;
};
$wait_port = static function ($port) {
    for ($i = 0; $i < 100 && !($fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.1)); $i++) {
        usleep(50000);
    }
    $fp && fclose($fp);

    return (bool) $fp;
};
// B2 stand-in
mkdir("$rdir/b2");
$bport = $free_port();
$bproc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$bport", __DIR__ . '/b2stub.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $bpipes, null, ['B2STUB_DIR' => "$rdir/b2"] + getenv());
// IMAP stand-in with a mailbox: INBOX (one large message), Sent, and a folder that cannot be selected
$cnf = "$rdir/ossl.cnf";
file_put_contents($cnf, "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=localhost\n[ext]\nsubjectAltName=DNS:localhost\nbasicConstraints=CA:TRUE\n");
$ikey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
$icrt = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $ikey, ['config' => $cnf, 'digest_alg' => 'sha256']), null, $ikey, 2, ['config' => $cnf, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256']);
openssl_x509_export($icrt, $icert);
openssl_pkey_export($ikey, $ikeypem, null, ['config' => $cnf]);
file_put_contents("$rdir/ca.pem", $icert);
file_put_contents("$rdir/server.pem", $icert . $ikeypem);
file_put_contents("$rdir/accounts.json", json_encode(['dave@example.net' => 'dave-pw', 'bob' => 'bob-pw', 'erin@example.net' => 'erin-pw']));
$imail = ['folders' => [
    ['name' => 'INBOX', 'attrs' => ['\\HasNoChildren'], 'uidvalidity' => 7, 'messages' => [
        ['uid' => 1, 'flags' => ['\\Seen'], 'date' => '01-Dec-2026 09:00:00 +0000', 'body' => "Subject: one\r\n\r\nfirst"],
        ['uid' => 4, 'flags' => ['\\Seen', '\\Flagged', '$Forwarded'], 'date' => '02-Dec-2026 09:00:00 +0000', 'body' => "Subject: two\r\n\r\n" . $big],
        ['uid' => 9, 'flags' => [], 'date' => '03-Dec-2026 09:00:00 +0000', 'body' => "Subject: three\r\n\r\nthird"],
    ]],
    ['name' => 'Sent', 'attrs' => ['\\HasNoChildren', '\\Sent'], 'uidvalidity' => 9, 'messages' => [
        ['uid' => 2, 'flags' => ['\\Seen'], 'date' => '04-Dec-2026 09:00:00 +0000', 'body' => "Subject: sent\r\n\r\nout"],
    ]],
    ['name' => 'Archive', 'attrs' => ['\\Noselect', '\\HasChildren'], 'uidvalidity' => 1, 'messages' => []],
]];
file_put_contents("$rdir/mail.json", json_encode($imail));
$iports = [$free_port(), $free_port()];
$iproc = proc_open([PHP_BINARY, __DIR__ . '/imapstub.php', (string) $iports[0], (string) $iports[1], "$rdir/server.pem", "$rdir/accounts.json", 'backup', 'master-pw', "$rdir/mail.json"],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $ipipes);
$up = $wait_port($bport) && $wait_port($iports[0]);
$check($up, 'engine: the local stand-ins for Backblaze and a mail server run');

if ($up) {
    // this install: database, key ring, Maildir (R1), app data files, temp folder
    $edb = new synapse_selftest_db("$rdir/e.db");
    $edb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `username` text, `preferences` text)');
    $edb->query('CREATE TABLE identities (`identity_id` integer PRIMARY KEY, `user_id` integer, `email` text, `del` integer NOT NULL DEFAULT 0, `standard` integer NOT NULL DEFAULT 0)');
    synapse_schema::migrate($edb);
    $ering = synapse_secret::make_ring(['k1' => synapse_secret::new_key()], 'k1');
    synapse_mailroutes::$test_db = $edb;
    synapse_mailroutes::$test_ring = synapse_mailbackup::$test_ring = $ering;
    synapse_mailroutes::$test_ssl = ['cafile' => "$rdir/ca.pem"];
    $home = "$rdir/home";
    foreach (['cur', 'new', 'tmp', '.Sent/cur', '.Sent/new', '.Sent/tmp'] as $d) {
        mkdir("$home/mail/example.com/alice/$d", 0700, true);
    }
    file_put_contents("$home/mail/example.com/alice/cur/100.host:2,S", "Subject: a1\r\n\r\nalpha");
    file_put_contents("$home/mail/example.com/alice/cur/200.host:2,FR", "Subject: a2\r\n\r\n" . substr($big, 0, 1500000));
    file_put_contents("$home/mail/example.com/alice/new/300.host", "Subject: a3\r\n\r\ngamma");
    file_put_contents("$home/mail/example.com/alice/.Sent/cur/150.host:2,S", "Subject: as\r\n\r\nsent");
    synapse_mailroutes::$test_home = $home;
    $appdb = new PDO("sqlite:$rdir/app.db");
    $appdb->exec("CREATE TABLE users (user_id integer PRIMARY KEY, username text); INSERT INTO users VALUES (1, 'alice@example.com');");
    $appdb = null;
    file_put_contents("$rdir/synapse.inc.php", "<?php\n\$config['des_key'] = 'abcdefghijklmnopqrstuvwx';\n");
    synapse_backupengine::$test_app = ['db' => "$rdir/app.db", 'cfg' => "$rdir/synapse.inc.php"];
    mkdir("$rdir/tmp");
    synapse_backupengine::$test_tmp = "$rdir/tmp";
    synapse_backupengine::$test_today = '2026-12-05'; // the backup day for runs without one (cron, sessions, retention)
    $vt = 1000.0;
    $tick = 0.0;
    $clock = static function () use (&$vt, &$tick) {
        return $vt += $tick;
    };
    synapse_backupengine::$test_clock = $clock;

    // connect, make and confirm the recovery key (this install writes the set), turn backups on
    synapse_mailbackup::$test_settings = [];
    synapse_mailbackup::$test_http = new GuzzleHttp\Client();
    $bopt = ['auth_url' => "http://127.0.0.1:$bport", 'hosts' => '~^http://127\.0\.0\.1:' . $bport . '(/|$)~'];
    synapse_mailbackup::$test_opt = $bopt + ['clock' => $clock, 'sleep' => static function ($s) use (&$vt) { $vt += $s; }];
    $bin = ['bucket_name' => 'synapse-stub-bucket', 'bucket_id' => 'b2stubbucket000000000001', 'key_id' => '00stubkeyid0000000000001', 'app_key' => 'K00stubApplicationKey00000000', 'path' => 'sm'];
    synapse_mailbackup::connect($bin);
    $ek = synapse_mailbackup::key_create();
    synapse_mailbackup::key_confirm($ek['key']);
    synapse_mailbackup::save_options(['enabled' => true, 'names' => 'address']);
    $ed = synapse_backupkey::derive(synapse_backupkey::from_text($ek['key']));
    $store = synapse_mailbackup::store();

    // mail servers and the mailbox list: alice (R1), bob (R2 through a master login), dave (R3), erin (R4)
    $edb->query("INSERT INTO synapse_b2_servers (id, name, host, port, security, domains, private_ok, master_mode, master_user, master_password, created_at, tested_at)"
        . " VALUES (1, 'Org', 'localhost', ?, 'ssl', 'example.org', 1, 'dovecot', 'backup', ?, 0, 0), (2, 'Net', 'localhost', ?, 'starttls', '', 1, '', '', '', 0, 0)",
        $iports[0], synapse_secret::seal('master-pw', 'b2:server:1', $ering), $iports[1]);
    $edb->query("INSERT INTO users (user_id, username) VALUES (1, 'alice@example.com'), (2, 'bob'), (4, 'erin@example.net')");
    $edb->query("INSERT INTO identities (identity_id, user_id, email, standard) VALUES (2, 2, 'bob@example.org', 1)");
    synapse_mailroutes::sync_users();
    $dave = synapse_mailroutes::add_mailbox('dave@example.net');
    $edb->query("UPDATE synapse_b2_mailboxes SET password = ?, password_by = 'admin' WHERE id = ?", synapse_secret::seal('dave-pw', "b2:mbox:$dave", $ering), $dave);
    $routes = array_column(synapse_mailroutes::mailboxes(), 'effective', 'address');

    // reads a backup back with the recovery key: manifest (tag checked), every volume (hash from the manifest)
    $restore = static function ($day, $folder) use ($store, $ed, $vread, $rdir) {
        $base = "sm/$day/$folder/";
        $m = synapse_backupvolume::manifest_read($store->get_data($base . 'manifest.smb', 16777216), $ed['keypair'], $ed['auth'], $base . 'manifest.smb');
        $msgs = [];
        foreach ($m['volumes'] as $vol) {
            $f = "$rdir/dl.smb";
            $store->get($base . $vol['name'], $f);
            $r = $vread($f, $ed['keypair'], $base . $vol['name'], $got);
            if ($r['sha256'] !== $vol['sha256']) {
                throw new RuntimeException('hash');
            }
            $msgs = array_merge($msgs, $got);
            unlink($f);
        }

        return [$m, $msgs];
    };
    $sig = static function (array $msgs) {
        $out = array_map(static function ($m) { return $m['f'] . '|' . $m['u'] . '|' . implode(' ', $m['fl'] ?? []) . '|' . md5($m['body']); }, $msgs);
        sort($out);

        return $out;
    };

    $run1 = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-05']);
    $runs = synapse_backupengine::runs('2026-12-05');
    $states = array_map(static function ($r) { return $r['state']; }, $runs);
    $check($routes === ['alice@example.com' => 'R1', 'bob@example.org' => 'R2', 'dave@example.net' => 'R3', 'erin@example.net' => 'R4']
        && $run1['ok'] && $run1['done'] === 4 && $run1['left'] === 0 && $run1['waiting'] === 1 && $states === [0 => 'good', 1 => 'good', 2 => 'good', 4 => 'good'],
        'engine: one run backs up the app data and the mailboxes read by files (R1), a master login (R2) and a password (R3); R4 waits for its user');

    [$ma, $alice] = $restore('2026-12-05', 'alice@example.com');
    $want_alice = $sig([
        ['f' => 'INBOX', 'u' => '100.host', 'fl' => ['\\Seen'], 'body' => "Subject: a1\r\n\r\nalpha"],
        ['f' => 'INBOX', 'u' => '200.host', 'fl' => ['\\Flagged', '\\Answered'], 'body' => "Subject: a2\r\n\r\n" . substr($big, 0, 1500000)],
        ['f' => 'INBOX', 'u' => '300.host', 'fl' => [], 'body' => "Subject: a3\r\n\r\ngamma"],
        ['f' => 'Sent', 'u' => '150.host', 'fl' => ['\\Seen'], 'body' => "Subject: as\r\n\r\nsent"],
    ]);
    [$mb, $bob] = $restore('2026-12-05', 'bob@example.org');
    $want_imap = $sig(array_merge(...array_map(static function ($f) {
        return array_map(static function ($m) use ($f) { return ['f' => $f['name'], 'u' => $m['uid'], 'fl' => $m['flags'], 'body' => $m['body']]; }, $f['messages']);
    }, $imail['folders'])));
    [$md, $daveb] = $restore('2026-12-05', 'dave@example.net');
    [$mapp, $app] = $restore('2026-12-05', '_app');
    $appj = json_decode((string) gzdecode($app[0]['body'] ?? ''), true);
    $check($sig($alice) === $want_alice && $ma['messages'] === 4 && array_column($ma['folders'], 'messages', 'name') === ['INBOX' => 3, 'Sent' => 1]
        && $sig($bob) === $want_imap && $mb['route'] === 'R2' && array_column($mb['folders'], 'name') === ['INBOX', 'Sent'] && $mb['folders'][1]['special'] === ['\\sent']
        && $mb['folders'][0]['uidvalidity'] === 7 && $sig($daveb) === $want_imap && $md['route'] === 'R3'
        && ($appj['meta']['format'] ?? 0) === 1 && strpos((string) base64_decode($appj['config'] ?? ''), 'des_key') !== false && $mapp['kind'] === 'app',
        'restore check: every message comes back with its folder, flags and body (Maildir, master login, password); folders that cannot be selected are skipped; the app data copy holds the database and config');

    $names = $b2files = array_keys(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['files']);
    $plain = implode("\n", array_map(static function ($f) use ($rdir) { return (string) file_get_contents($f); }, glob("$rdir/b2/files/*")));
    $check(in_array('sm/2026-12-05/_app/manifest.smb', $names, true) && in_array('sm/2026-12-05/bob@example.org/000001.smb', $names, true)
        && strpos($plain, 'Lorem ipsum') === false && strpos($plain, 'des_key') === false && strpos($plain, 'alpha') === false && glob("$rdir/tmp/b2vol-*") === [],
        'bucket: <path>/<day>/<mailbox>/ volumes and a manifest; no message, address book or key is readable in any file; temp/ is empty after the run');

    // a second run the same day has nothing to do; R4 runs in its user's session, with the session's connection
    $again = synapse_backupengine::run($vt + 600, 'cron');
    [$conn, $cerr] = synapse_mailroutes::imap_open(synapse_mailroutes::server(2), 'erin@example.net', ['password' => 'erin-pw']);
    synapse_mailbackup::save_options(['schedule' => '00:00']);
    $other_user = $conn ? synapse_backupengine::session_step(1, $conn) : null;
    $sess = $conn ? synapse_backupengine::session_step(4, $conn) : null; // the webmail's default: 8 seconds
    [$me, $erin] = $restore(synapse_backupengine::day(synapse_mailbackup::config()), 'erin@example.net');
    $check(strpos($again['text'], 'all done for 2026-12-05 (1 mailbox waits for its user to sign in)') !== false && $again['done'] === 0 && $again['left'] === 0 && $conn && $other_user === null && ($sess['done'] ?? 0) === 1
        && $sig($erin) === $want_imap && $me['route'] === 'R4' && $conn->selected === null,
        'R4: the scheduled run leaves it; a step in its own user\'s session backs it up (another user\'s session does nothing), and the session\'s connection selects its folder again');
    $conn && $conn->closeConnection();

    // hashed folder names: the bucket shows no address
    synapse_mailbackup::save_options(['names' => 'hashed', 'schedule' => '02:00']);
    $run2 = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-06']);
    $names = array_keys(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['files']);
    $day6 = array_values(array_filter($names, static function ($n) { return strpos($n, 'sm/2026-12-06/') === 0; }));
    $hashed = synapse_backupkey::hashed_name($ed['names'], 'dave@example.net');
    [$mh] = $restore('2026-12-06', $hashed);
    $check($run2['ok'] && $day6 && !preg_grep('/@/', $day6) && in_array("sm/2026-12-06/$hashed/manifest.smb", $day6, true) && $mh['address'] === 'dave@example.net',
        'hashed names: the folders of a day show no address; the manifest inside still names the mailbox for a restore');
    synapse_mailbackup::save_options(['names' => 'address']);

    // resume: small volumes; Backblaze fails the 5th upload (a run stops half way through a mailbox), then runs with
    // little time each; every run continues where the last one stopped
    synapse_backupengine::$test_target = 600000;
    synapse_mailbackup::set_setting('b2_rate', '200000');
    file_put_contents("$rdir/b2/ctl.json", json_encode(['faults' => ['b2_upload_file' => array_merge(array_fill(0, 4, 'ok'), array_fill(0, 6, 503))]]));
    $busy = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-07']);
    file_put_contents("$rdir/b2/ctl.json", '{}');
    $partial = array_filter(synapse_backupengine::runs('2026-12-07'), static function ($r) { return $r['state'] === 'running' && (int) $r['volumes'] > 0; });
    $tick = 3.0;
    $first = synapse_backupengine::run($vt + 20, 'admin', ['day' => '2026-12-07']);
    $more = [];
    for ($i = 0; $i < 30; $i++) {
        $tick = 1.0;
        $more[] = $r = synapse_backupengine::run($vt + 40, 'admin', ['day' => '2026-12-07']);
        if ($r['left'] === 0 && $r['ok']) {
            break;
        }
    }
    $tick = 0.0;
    [$mr, $bobr] = $restore('2026-12-07', 'bob@example.org');
    [$mra, $alicer] = $restore('2026-12-07', 'alice@example.com');
    $check(!$busy['ok'] && strpos($busy['text'], 'busy') !== false && $partial && $first['left'] > 0 && end($more)['left'] === 0
        && $sig($bobr) === $want_imap && count($mr['volumes']) === 2 && $sig($alicer) === $want_alice && count($mra['volumes']) >= 2,
        'resume: a Backblaze outage half way through a mailbox keeps the uploaded volumes, a run out of time stops cleanly, and later runs finish with every message once');

    // a stopped day: the next day's run marks the unfinished one as stopped
    $edb->query("INSERT INTO synapse_b2_runs (day, mailbox_id, state, started_at, finished_at, progress, volumes, messages, bytes, error) VALUES ('2026-12-01', 99, 'running', 0, 0, '', 0, 0, 0, '')");
    synapse_backupengine::$test_target = null;
    synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-08']);
    $old = $edb->query("SELECT state FROM synapse_b2_runs WHERE day = '2026-12-01'")->fetchColumn();

    // part d, retention: keep 2 days on 2026-12-08, so 2026-12-05 and 2026-12-06 are past it
    $bnames = static function () use ($rdir) {
        return array_keys(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['files']);
    };
    $store->put_data('sm/2026-12-06/zed@example.com/000001.smb', 'unfinished');
    $store->put_data('sm/2026-12-06/stray.txt', 'x');
    $store->put_data('sm/2026-12-05/_app/000001.smb', 'a second version of an old file');
    $store->put_data('sm/notes/keep.txt', 'not a day folder');
    $store->put_data('sm/2026-12-07/yan@example.com/000001.smb', 'unfinished, but its day is not old enough yet');
    $hash6 = array_map(static function ($a) use ($ed) { return synapse_backupkey::hashed_name($ed['names'], $a); }, ['alice@example.com', 'bob@example.org', 'dave@example.net']);
    synapse_mailbackup::save_options(['retention' => 2]);
    synapse_mailbackup::set_setting('b2_pruned', '');
    synapse_backupengine::$test_today = '2026-12-08';
    // Backblaze's clock agrees with this server's (review d-R1)
    $ctl = static function (array $c = []) use ($rdir) {
        file_put_contents("$rdir/b2/ctl.json", json_encode($c + ['date' => '2026-12-08 12:00:00']));
    };
    $ctl();
    $pr = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-08']);
    $after = $bnames();
    $versions5 = array_filter(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['files'], static function ($v, $k) { return strpos($k, 'sm/2026-12-05/') === 0; }, ARRAY_FILTER_USE_BOTH);
    $left6 = array_values(array_unique(array_map(static function ($n) { return explode('/', $n)[2]; }, preg_grep('#^sm/2026-12-06/#', $after))));
    sort($left6);
    $want6 = $hash6;
    sort($want6);
    $ret = json_decode((string) synapse_mailbackup::setting('b2_retention'), true);
    // erin's only good copy is on 2026-12-05 (her session step): it stays as her newest
    $left5 = array_values(preg_grep('#^sm/2026-12-05/#', $after));
    $check($left5 === ['sm/2026-12-05/erin@example.net/000001.smb', 'sm/2026-12-05/erin@example.net/manifest.smb'] && count($versions5) === 2 && $left6 === $want6 && in_array('sm/SYNAPSEMAIL-BACKUP.json', $after, true) && in_array('sm/README-RESTORE.txt', $after, true)
        && in_array('sm/notes/keep.txt', $after, true) && in_array('sm/2026-12-07/yan@example.com/000001.smb', $after, true) && in_array('sm/2026-12-07/bob@example.org/manifest.smb', $after, true)
        && strpos($pr['text'], 'old backups: 13 old files deleted; 4 older backups are kept') !== false && $ret['done'] && $ret['kept'] === 4 && synapse_mailbackup::setting('b2_pruned') === '2026-12-08',
        'retention: days past it are deleted with every file version; the newest good copy of a mailbox stays even when older; set description, README and other names are never touched');
    $again = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-08']);
    $check(strpos($again['text'], 'old backups') === false && $bnames() === $after, 'retention: one pass per backup day; the next run of the day deletes nothing');

    // a pass that runs out of time goes on next time; an Object Lock refusal stops it with a plain reason
    foreach (['2026-11-01', '2026-11-02'] as $d) {
        foreach (['p@example.com', 'q@example.com'] as $mbx) {
            $store->put_data("sm/$d/$mbx/000001.smb", 'x');
            $store->put_data("sm/$d/$mbx/manifest.smb", 'x');
        }
    }
    $cfg = synapse_mailbackup::config();
    $tick = 1.0;
    $p1 = synapse_backupretention::prune($store, $cfg, '2026-12-08', $vt + 3, $clock);
    $tick = 0.0;
    $ctl(['faults' => ['b2_delete_file_version' => ['locked']]]);
    $p2 = synapse_backupretention::prune($store, $cfg, '2026-12-08', $vt + 600, $clock);
    $ctl();
    $p3 = synapse_backupretention::prune($store, $cfg, '2026-12-08', $vt + 600, $clock);
    $old11 = preg_grep('#^sm/2026-11-0[12]/#', $bnames());
    $check(!$p1['done'] && $p1['ok'] && !$p2['ok'] && strpos($p2['text'], 'Object Lock') !== false && $p3['done'] && $p3['ok']
        && array_values($old11) === ['sm/2026-11-02/p@example.com/000001.smb', 'sm/2026-11-02/p@example.com/manifest.smb', 'sm/2026-11-02/q@example.com/000001.smb', 'sm/2026-11-02/q@example.com/manifest.smb'],
        'retention: a pass stopped by time goes on in the next one; Object Lock stops it with what to change; of mailboxes with no newer copy, only the newest good one stays');

    // review d-R1: a server clock far ahead deletes nothing; a folder dated in the future does not count as a newer copy
    $before = $bnames();
    synapse_mailbackup::set_setting('b2_pruned', '');
    synapse_backupengine::$test_today = '2028-01-12';
    $skew = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-08']);
    $retsk = json_decode((string) synapse_mailbackup::setting('b2_retention'), true);
    synapse_backupengine::$test_today = '2026-12-08';
    $store->put_data('sm/2026-11-20/kim@example.com/000001.smb', 'x');
    $store->put_data('sm/2026-11-20/kim@example.com/manifest.smb', 'x');
    $store->put_data('sm/2027-06-01/kim@example.com/manifest.smb', 'planted with a clock far ahead');
    $fut = synapse_backupretention::prune($store, synapse_mailbackup::config(), '2026-12-08', $vt + 600, $clock);
    $now_names = $bnames();
    $check(array_diff($before, $now_names) === [] && strpos($skew['text'], "old backups: This server's clock says 2028-01-12, but Backblaze says 2026-12-08") !== false
        && !$retsk['ok'] && !$retsk['done'] && synapse_mailbackup::setting('b2_pruned') === '' && $fut['done']
        && in_array('sm/2026-11-20/kim@example.com/manifest.smb', $now_names, true) && in_array('sm/2027-06-01/kim@example.com/manifest.smb', $now_names, true),
        'd-R1: with this server\'s clock 400 days ahead of Backblaze, retention deletes nothing and says why; a folder dated in the future is left alone and does not make an older good copy deletable');

    // the day after the autumn DST change is still one day after it (25 hours on the wall clock)
    $tz = date_default_timezone_get();
    date_default_timezone_set('Europe/Amsterdam');
    $ctl(['date' => '2026-10-25 12:00:00']);
    $dst = synapse_backupretention::prune($store, synapse_mailbackup::config(), '2026-10-26', $vt + 600, $clock);
    $ctl();
    date_default_timezone_set($tz);
    $check($dst['ok'] && strpos($dst['text'], 'clock') === false, 'retention: the day after a DST change counts as one day, so the pass is not skipped');

    // review W-R1: a day half done, then a new recovery key: that mailbox's day starts again at volume 1, so every volume
    // and the manifest open with the new key; rows made with another key are done again, never kept as the day's backup
    $wset = $store->get_data('sm/SYNAPSEMAIL-BACKUP.json');
    $wsettings = synapse_mailbackup::$test_settings;
    synapse_backupengine::$test_today = '2026-12-03';
    synapse_backupengine::$test_target = 600000;
    file_put_contents("$rdir/b2/ctl.json", json_encode(['faults' => ['b2_upload_file' => array_merge(array_fill(0, 4, 'ok'), array_fill(0, 6, 503))]]));
    synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-03']);
    file_put_contents("$rdir/b2/ctl.json", '{}');
    $half = array_filter(synapse_backupengine::runs('2026-12-03'), static function ($r) { return $r['state'] === 'running' && (int) $r['volumes'] > 0; });
    $nk = synapse_mailbackup::key_create();
    synapse_mailbackup::key_confirm($nk['key']);
    $nd = synapse_backupkey::derive(synapse_backupkey::from_text($nk['key']));
    $stopped = array_filter(synapse_backupengine::runs('2026-12-03'), static function ($r) { return $r['state'] === 'stopped'; });
    $full = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-03']);
    $read_with = static function (array $d, $day, $folder) use ($store, $vread, $rdir) {
        $base = "sm/$day/$folder/";
        $m = synapse_backupvolume::manifest_read($store->get_data($base . 'manifest.smb', 16777216), $d['keypair'], $d['auth'], $base . 'manifest.smb');
        $msgs = [];
        foreach ($m['volumes'] as $vol) {
            $store->get($base . $vol['name'], "$rdir/dl.smb");
            $vread("$rdir/dl.smb", $d['keypair'], $base . $vol['name'], $got);
            $msgs = array_merge($msgs, $got);
            unlink("$rdir/dl.smb");
        }

        return $msgs;
    };
    $bob_new = $alice_new = [];
    try {
        $bob_new = $read_with($nd, '2026-12-03', 'bob@example.org');
        $alice_new = $read_with($nd, '2026-12-03', 'alice@example.com');
    } catch (Throwable $e) {
        $bob_new = ['error' => $e->getMessage()];
    }
    $check($half && count($stopped) >= count($half) && $full['ok'] && $full['left'] === 0 && $sig($bob_new) === $want_imap && $sig($alice_new) === $want_alice,
        'W-R1: a day half done when the recovery key is replaced is stopped, then starts again at volume 1: every volume and the manifest open with the new key');
    // the old key again (as after restoring this install's app data): the rows made with the other key are done again
    $store->put_data('sm/SYNAPSEMAIL-BACKUP.json', $wset);
    synapse_mailbackup::$test_settings = $wsettings;
    $redo = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-03']);
    $alice_old = [];
    try {
        $alice_old = $read_with($ed, '2026-12-03', 'alice@example.com');
    } catch (Throwable $e) {
        $alice_old = ['error' => $e->getMessage()];
    }
    $check($redo['ok'] && $redo['done'] >= 3 && $sig($alice_old) === $want_alice,
        'W-R1: a finished row made with another key, bucket, path or folder name does not count as the day\'s backup: the next run does the day again');
    synapse_backupengine::$test_target = null;

    // review W-R2: an address with characters a folder name cannot carry (an apostrophe, a slash) is kept under its keyed
    // hash even in address mode; the restore list shows its address and a restore of it starts
    $c0 = synapse_mailbackup::config();
    $k0 = synapse_mailbackup::writer_keys();
    $fn = array_map(static function ($a) use ($c0, $k0) { return synapse_backupengine::folder_name($c0, $k0, $a); }, ['alice@example.com', "o'brien@example.com", 'a/b@example.com']);
    foreach (['cur', 'new', 'tmp'] as $d) {
        mkdir("$home/mail/example.com/o'brien/$d", 0700, true);
    }
    file_put_contents("$home/mail/example.com/o'brien/cur/400.host:2,S", "Subject: ob\r\n\r\nobrien");
    $ob = synapse_mailroutes::add_mailbox("o'brien@example.com");
    $obrun = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-03']);
    $oblist = synapse_backuprestore::backups($store, synapse_mailbackup::config(), '2026-12-03');
    $obf = (string) key(array_filter($oblist, static function ($e) { return $e['label'] === "o'brien@example.com"; }));
    $obst = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-03', 'folder' => $obf, 'test' => true], $ek['key']);
    // review W-R6: a second restore does not replace the running one
    $second = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-03', 'folder' => 'alice@example.com', 'test' => true], $ek['key']);
    $kept = synapse_backuprestore::job();
    $check($obst['ok'] && !$second['ok'] && strpos($second['error'], 'going on') !== false && ($kept['folder'] ?? '') === $obf,
        'W-R6: while a restore runs, starting another one is refused and the running job stays as it was');
    synapse_backuprestore::cancel();

    // review W-R7: temp files a killed request left (every kind) go once they are a day old; newer ones stay
    $tmpf = [];
    foreach (['b2msg-aaaaaaaaaaaa.tmp', 'b2vol-bbbbbbbbbbbb.tmp', 'b2rst-cccc-0.smb', 'b2msg-dddddddddddd.tmp'] as $i => $n) {
        file_put_contents($tmpf[$n] = "$rdir/tmp/$n", 'x');
        touch($tmpf[$n], $i < 3 ? time() - 2 * 86400 : time());
    }
    $swept = synapse_backupengine::sweep_tmp();
    $check($swept >= 3 && !is_file($tmpf['b2msg-aaaaaaaaaaaa.tmp']) && !is_file($tmpf['b2vol-bbbbbbbbbbbb.tmp']) && !is_file($tmpf['b2rst-cccc-0.smb'])
        && is_file($tmpf['b2msg-dddddddddddd.tmp']), 'W-R7: backup and restore temp files older than a day are removed (b2msg, b2vol, b2rst); a newer one stays');
    @unlink($tmpf['b2msg-dddddddddddd.tmp']);
    // review W-R8: a download read into memory goes through the app's temp folder, not the system one (open_basedir)
    $probe = new class(['key_id' => $bin['key_id'], 'app_key' => $bin['app_key'], 'bucket_id' => $bin['bucket_id'], 'bucket_name' => $bin['bucket_name']],
        synapse_mailbackup::$test_http, synapse_mailbackup::$test_opt) extends synapse_b2 {
        public $seen = '';
        public function get($name, $sink)
        {
            $this->seen = (string) $sink;

            return parent::get($name, $sink);
        }
    };
    $pset = $probe->get_data('sm/SYNAPSEMAIL-BACKUP.json');
    $check($pset !== null && realpath(dirname($probe->seen)) === realpath("$rdir/tmp") && !is_file($probe->seen),
        'W-R8: a small download is read through a temporary file in the app\'s temp folder, which is removed after');
    $check($obrun['ok'] && $fn[0] === 'alice@example.com' && $fn[1] === $obf && strpos($fn[1], 'm-') === 0 && strpos($fn[2], 'm-') === 0 && !empty($oblist[$obf]['good'])
        && $obst['ok'] && !preg_grep('#/#', array_keys($oblist)),
        'W-R2: an address with an apostrophe or a slash is backed up under its keyed hash, listed with its address, and its restore starts; no folder inside a day');
    synapse_mailroutes::remove_mailbox((int) $ob);
    array_map('unlink', glob("$home/mail/example.com/o'brien/cur/*"));

    // review W-R3: another install takes over during a run: this one stops before the next mailbox, and before a
    // manifest (the volumes of that mailbox stay unfinished); nothing more is written
    $wset3 = $store->get_data('sm/SYNAPSEMAIL-BACKUP.json');
    $wsettings3 = synapse_mailbackup::$test_settings;
    $flip = static function () use ($store, $ed) {
        $s = synapse_backupkey::set_read((string) $store->get_data('sm/SYNAPSEMAIL-BACKUP.json'));
        $s['writer'] = ['install' => 'eeeeeeeeeeeeeeee', 'since' => '2026-12-02T00:00:00Z'];
        unset($s['tag']);
        $store->put_data('sm/SYNAPSEMAIL-BACKUP.json', synapse_backupkey::set_json($s, $ed['auth']));
    };
    $files_of = static function ($day) use ($rdir) {
        return preg_grep('#^sm/' . $day . '/#', array_keys(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['files']));
    };
    $flipped = false;
    synapse_backupengine::$test_hook = static function ($ev) use (&$flipped, $flip) { if ($ev === 'item' && !$flipped) { $flip(); $flipped = true; } };
    $tA = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-02']);
    $modeA = synapse_mailbackup::mode();
    $filesA = $files_of('2026-12-02');
    $store->put_data('sm/SYNAPSEMAIL-BACKUP.json', $wset3);
    synapse_mailbackup::$test_settings = $wsettings3;
    $flipped = false;
    synapse_backupengine::$test_hook = static function ($ev, $id) use (&$flipped, $flip) { if ($ev === 'manifest' && $id !== synapse_backupengine::APP_ID && !$flipped) { $flip(); $flipped = true; } };
    $tB = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-11-30']);
    $modeB = synapse_mailbackup::mode();
    $filesB = $files_of('2026-11-30');
    synapse_backupengine::$test_hook = null;
    $store->put_data('sm/SYNAPSEMAIL-BACKUP.json', $wset3);
    synapse_mailbackup::$test_settings = $wsettings3;
    $check(!$tA['ok'] && strpos($tA['text'], 'took over') !== false && $modeA === 'reader' && $filesA === preg_grep('#/_app/#', $filesA) && $filesA
        && !$tB['ok'] && strpos($tB['text'], 'took over') !== false && $modeB === 'reader' && preg_grep('#/_app/manifest\.smb$#', $filesB)
        && count(preg_grep('#/manifest\.smb$#', $filesB)) === 1 && preg_grep('#/alice@example\.com/0+1\.smb$#', $filesB),
        'W-R3: after another install takes over during a run, this one writes no further mailbox and no further manifest, and stops writing');
    synapse_backupengine::$test_today = '2026-12-05';

    // the lock, and another install taking over
    $lockfp = fopen("$rdir/tmp/synapse-b2.lock", 'c');
    flock($lockfp, LOCK_EX);
    $locked = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-09']);
    flock($lockfp, LOCK_UN);
    fclose($lockfp);
    $set = synapse_backupkey::set_read((string) $store->get_data('sm/SYNAPSEMAIL-BACKUP.json'));
    $set['writer'] = ['install' => 'ffffffffffffffff', 'since' => '2026-12-09T00:00:00Z'];
    unset($set['tag']);
    $store->put_data('sm/SYNAPSEMAIL-BACKUP.json', synapse_backupkey::set_json($set, $ed['auth']));
    $taken = synapse_backupengine::run($vt + 600, 'admin', ['day' => '2026-12-09']);
    $names = array_keys(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['files']);
    $status = json_decode((string) synapse_mailbackup::setting('b2_status'), true);
    $check($old === 'stopped' && !empty($locked['busy']) && !$taken['ok'] && strpos($taken['text'], 'took over') !== false && synapse_mailbackup::mode() === 'reader'
        && !preg_grep('#^sm/2026-12-09/#', $names) && strpos((string) ($status['text'] ?? ''), 'took over') !== false,
        'runs: an unfinished older day is marked stopped; a run that finds the lock taken waits; after another install took over, nothing is written and the admin page says why');

    /* ---------------- part e: restore (this install is restore-only now, as a new server after a move) ---------------- */

    $appended = static function () use ($rdir) {
        return json_decode((string) @file_get_contents("$rdir/mail.json.appended.json"), true) ?: ['folders' => [], 'messages' => []];
    };
    $restore_run = static function (array $o, $key, $pw = '', $span = 600) use ($store, &$vt, $clock) {
        $c = synapse_mailbackup::config();
        synapse_backuprestore::cancel();
        $st = synapse_backuprestore::start($store, $c, $o, $key, $pw);
        $out = ['start' => $st, 'steps' => 0, 'end' => null];
        while ($st['ok'] && $out['steps'] < 60) {
            $out['end'] = synapse_backuprestore::step($store, $c, $key, $pw, $vt + $span, $clock);
            $out['steps']++;
            if ($out['end']['done'] || !$out['end']['ok']) {
                break;
            }
        }

        return $out;
    };
    $bobsrc = [];
    foreach ($imail['folders'] as $f) {
        foreach ($f['messages'] as $m) {
            $bobsrc[] = $f['name'] . '|' . md5($m['body']);
        }
    }
    sort($bobsrc);
    $wrongk = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-07', 'folder' => 'bob@example.org', 'test' => true], synapse_backupkey::to_text(synapse_backupkey::create()));
    $typok = $ek['key'];
    $typok[3] = $typok[3] === 'A' ? 'B' : 'A';
    $typor = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-07', 'folder' => 'bob@example.org', 'test' => true], $typok);
    $t1 = $restore_run(['day' => '2026-12-07', 'folder' => 'bob@example.org', 'test' => true], $ek['key']);
    $check(synapse_mailbackup::mode() === 'reader' && !$wrongk['ok'] && strpos($wrongk['error'], 'not encrypted for this recovery key') !== false && !$typor['ok'] && strpos($typor['error'], 'characters of the recovery key are wrong') !== false
        && $t1['end']['ok'] && $t1['end']['done'] && $t1['end']['job']['checked'] === 4 && strpos($t1['end']['text'], 'Test restore finished') !== false && $appended()['messages'] === [],
        'restore: a key that is not this backup\'s or has a typo is refused; a test restore checks every file and message and writes nothing');

    // into bob's mailbox through the master login, under "Restored <day>", in short steps (the cursor moves inside a volume)
    $tick = 1.0;
    $r1 = $restore_run(['day' => '2026-12-07', 'folder' => 'bob@example.org', 'target' => $byid = (int) synapse_mailroutes::mailbox_by_address('bob@example.org')['id'], 'mode' => 'restored'], $ek['key'], '', 4);
    $tick = 0.0;
    $w = $appended();
    $got = array_map(static function ($m) { return str_replace('Restored 2026-12-07.', '', $m['folder']) . '|' . $m['md5']; }, $w['messages']);
    sort($got);
    $flags = array_column(array_map(static function ($m) { return [$m['md5'], $m['flags']]; }, $w['messages']), 1, 0);
    $check($r1['end']['done'] && $r1['end']['ok'] && $r1['steps'] > 2 && $got === $bobsrc && in_array('Restored 2026-12-07', $w['folders'], true)
        && in_array('Restored 2026-12-07.Sent', $w['folders'], true) && $flags[md5("Subject: two\r\n\r\n" . $big)] === ['\\Seen', '\\Flagged', '$Forwarded']
        && $w['messages'][0]['date'] === '01-Dec-2026 09:00:00 +0000',
        'restore: every message goes back once, with its flags and date, into "Restored <day>" with the folders of the backup, also when it runs in many short steps');

    // review e-R1: a volume is downloaded once even when the steps are short; a request that dies after a write leaves
    // at most that one message twice; a download that does not fit in a step names the command line
    $downloads = static function () use ($rdir) {
        return count(array_keys(json_decode((string) file_get_contents("$rdir/b2/state.json"), true)['calls'] ?? [], 'download'));
    };
    $vols07 = count(synapse_backupvolume::manifest_read($store->get_data('sm/2026-12-07/bob@example.org/manifest.smb', 16777216), $ed['keypair'], $ed['auth'], 'sm/2026-12-07/bob@example.org/manifest.smb')['volumes']);
    $d0 = $downloads();
    $n0 = count($appended()['messages']);
    synapse_backuprestore::cancel();
    synapse_backuprestore::$test_die = 2;
    synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-07', 'folder' => 'bob@example.org', 'target' => $byid, 'mode' => 'restored'], $ek['key']);
    try {
        synapse_backuprestore::step($store, synapse_mailbackup::config(), $ek['key'], '', $vt + 600, $clock);
        $died = false;
    } catch (LogicException $e) {
        $died = true;
    }
    synapse_backuprestore::$test_die = null;
    $after_die = synapse_backuprestore::job();
    $tick = 1.0;
    for ($i = 0, $rd = null; $i < 40 && !($rd['done'] ?? false); $i++) {
        $rd = synapse_backuprestore::step($store, synapse_mailbackup::config(), $ek['key'], '', $vt + 4, $clock);
    }
    $tick = 0.0;
    $dl = $downloads() - $d0;
    $dup = count($appended()['messages']) - $n0;
    $slow = synapse_mailbackup::store(null, null, ['deadline' => $vt - 1, 'hard' => true]);
    synapse_backuprestore::cancel();
    synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-07', 'folder' => 'bob@example.org', 'test' => true], $ek['key']);
    $rs = synapse_backuprestore::step($slow, synapse_mailbackup::config(), $ek['key'], '', $vt + 600, $clock);
    $kept = glob("$rdir/tmp/b2rst-*");
    synapse_backuprestore::cancel();
    $check($died && $after_die['mi'] === 1 && $after_die['written'] === 1 && $rd['done'] && $rd['ok'] && $i > 2 && $dup === 5 && $dl === 1 + $vols07
        && !$rs['ok'] && !$rs['done'] && strpos($rs['text'], 'could not be downloaded within one step') !== false && strpos($rs['text'], 'bin/b2-restore.php --day=2026-12-07 --backup=bob@example.org --test') !== false
        && $kept === [] && glob("$rdir/tmp/b2rst-*") === [],
        'e-R1: each volume is downloaded once over many short steps; a request that dies after a write writes that one message twice, no more; a download too slow for a step names the command line; nothing is left in temp/');

    // one folder into its original place, into a mailbox read with its stored password (R3)
    $r2 = $restore_run(['day' => '2026-12-07', 'folder' => 'bob@example.org', 'target' => (int) synapse_mailroutes::mailbox_by_address('dave@example.net')['id'], 'mode' => 'original', 'only' => 'Sent'], $ek['key']);
    $bad_only = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-07', 'folder' => 'bob@example.org', 'target' => $byid, 'only' => 'Nope'], $ek['key']);
    $w2 = $appended()['messages'];
    $check($r2['end']['done'] && $r2['end']['job']['written'] === 1 && $r2['end']['job']['skipped'] === 3 && end($w2)['folder'] === 'Sent' && !$bad_only['ok'] && strpos($bad_only['error'], 'INBOX, Sent') !== false,
        'restore: one folder of a backup into the original folder of another mailbox; a folder the backup does not have is named with the ones it has');

    // a mailbox no stored secret can write (R4): its password is asked for and used for this restore only
    $erin_id = (int) synapse_mailroutes::mailbox_by_address('erin@example.net')['id'];
    $nopw = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-07', 'folder' => 'bob@example.org', 'target' => $erin_id], $ek['key']);
    $r3 = $restore_run(['day' => '2026-12-07', 'folder' => 'bob@example.org', 'target' => $erin_id], $ek['key'], 'erin-pw');
    $check(!$nopw['ok'] && strpos($nopw['error'], 'enter its password') !== false && $r3['end']['done'] && $r3['end']['job']['written'] === 4 && $r3['end']['job']['target']['needs_password']
        && strpos(json_encode(synapse_mailbackup::$test_settings), 'erin-pw') === false && strpos(json_encode(synapse_mailbackup::$test_settings), $ek['key']) === false,
        'restore: a mailbox read only while its user is signed in takes its password for this restore; neither the password nor the key is stored with the job');

    // into the Maildir of this account (R1): tmp then cur, flags in the file name, folders subscribed, quota recounted
    file_put_contents("$home/mail/example.com/alice/maildirsize", "0S\n");
    $r4 = $restore_run(['day' => '2026-12-07', 'folder' => 'alice@example.com', 'target' => (int) synapse_mailroutes::mailbox_by_address('alice@example.com')['id']], $ek['key']);
    $inbox = glob("$home/mail/example.com/alice/.Restored 2026-12-07.INBOX/cur/*") ?: [];
    $sent = glob("$home/mail/example.com/alice/.Restored 2026-12-07.Sent/cur/*") ?: [];
    $subs = (string) @file_get_contents("$home/mail/example.com/alice/subscriptions");
    $bodies = array_map('md5_file', $inbox);
    sort($bodies);
    $want = [md5("Subject: a1\r\n\r\nalpha"), md5("Subject: a2\r\n\r\n" . substr($big, 0, 1500000)), md5("Subject: a3\r\n\r\ngamma")];
    sort($want);
    $check($r4['end']['done'] && count($inbox) === 3 && count($sent) === 1 && $bodies === $want && count(preg_grep('/:2,FR$/', $inbox)) === 1 && count(preg_grep('/:2,S$/', $sent)) === 1
        && strpos($subs, "Restored 2026-12-07\n") !== false && strpos($subs, "Restored 2026-12-07.INBOX\n") !== false && !is_file("$home/mail/example.com/alice/maildirsize")
        && glob("$home/mail/example.com/alice/.Restored 2026-12-07.INBOX/tmp/*") === [],
        'restore (R1): messages land in the Maildir with their flags in the file names, the folders are subscribed, and Dovecot recounts the quota');
    // the files it makes are owner-only whatever the umask: messages, folder markers and a new subscriptions file
    $modes = [];
    foreach (array_merge($inbox, ["$home/mail/example.com/alice/.Restored 2026-12-07.INBOX/maildirfolder", "$home/mail/example.com/alice/.Restored 2026-12-07/maildirfolder",
        "$home/mail/example.com/alice/subscriptions"]) as $f) {
        clearstatcache(true, $f);
        $modes[] = is_file($f) ? fileperms($f) & 0777 : -1;
    }
    $check(array_unique($modes) === [0600], 'restore (R1): the messages, the folder markers and a new subscriptions file are owner-only (0600), as Dovecot makes them');

    // a file replaced in the bucket stops the restore before anything of it is written; another key cannot go on with a job
    $store->put_data('sm/2026-12-07/dave@example.net/000001.smb', 'replaced');
    $r5 = $restore_run(['day' => '2026-12-07', 'folder' => 'dave@example.net', 'test' => true], $ek['key']);
    synapse_backuprestore::cancel();
    $s6 = synapse_backuprestore::start($store, synapse_mailbackup::config(), ['day' => '2026-12-08', 'folder' => 'bob@example.org', 'test' => true], $ek['key']);
    $o6 = synapse_backuprestore::step($store, synapse_mailbackup::config(), synapse_backupkey::to_text(synapse_backupkey::create()), '', $vt + 600, $clock);
    $check(!$r5['end']['ok'] && strpos($r5['end']['text'], 'is not the one its manifest lists') !== false && $r5['end']['job']['state'] === 'failed'
        && $s6['ok'] && !$o6['ok'] && !$o6['done'] && strpos($o6['text'], 'another recovery key') !== false,
        'restore: a volume changed or replaced in the bucket stops it with a plain reason; a job goes on only with the key it was started with');

    // the app data copy: a test restore opens and checks it
    $r7 = $restore_run(['day' => '2026-12-08', 'folder' => '_app', 'test' => true], $ek['key']);
    $check($r7['end']['ok'] && $r7['end']['done'] && strpos($r7['end']['text'], 'opens with this key. Nothing was changed') !== false,
        'restore: the app data copy of a day opens with the key (test restore)');
    synapse_backuprestore::cancel();

    // the app data restore keeps this server's backup connection, install id, mail servers and mailbox list (sealed again)
    $adir = "$rdir/app2";
    mkdir($adir);
    $ringA = synapse_secret::make_ring(['k7' => synapse_secret::new_key()], 'k7');
    $ringB = synapse_secret::make_ring(['k1' => synapse_secret::new_key()], 'k1');
    $cfgline = static function (array $ring, $kid) {
        return "<?php\n\$config['des_key'] = 'abcdefghijklmnopqrstuvwx';\n\$config['synapse_keys'] = ['" . $kid . "' => '" . base64_encode($ring['keys'][$kid]) . "'];\n\$config['synapse_key_id'] = '" . $kid . "';\n";
    };
    file_put_contents("$adir/a.php", $cfgline($ringA, 'k7'));
    file_put_contents("$adir/b.php", $cfgline($ringB, 'k1'));
    foreach (['a', 'b'] as $x) {
        $xdb = new synapse_selftest_db("$adir/$x.db");
        $xdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `username` text, `preferences` text)');
        $xdb->query('CREATE TABLE session (`sess_id` text, `changed` text, `ip` text, `vars` text)');
        synapse_schema::migrate($xdb);
        if ($x === 'a') {
            $xdb->query("INSERT INTO users (user_id, username) VALUES (1, 'ann@example.com'), (2, 'bo')");
            $xdb->query("INSERT INTO synapse_settings (k, v) VALUES ('install_id', 'aaaaaaaaaaaaaaaa'), ('b2', '{\"mode\":\"writer\",\"path\":\"old\"}'), ('cron_last', '111')");
        } else {
            $xdb->query("INSERT INTO users (user_id, username) VALUES (5, 'zed@example.com'), (6, 'bo')");
            $xdb->query("INSERT INTO synapse_settings (k, v) VALUES ('install_id', 'bbbbbbbbbbbbbbbb'), ('b2', '{\"mode\":\"reader\",\"path\":\"sm\"}'), ('cron_last', '222'), ('b2_app_key', ?)",
                synapse_secret::seal('APPKEY', 'b2:admin', $ringB));
            $xdb->query("INSERT INTO synapse_b2_servers (id, name, host, port, security, domains, private_ok, master_mode, master_user, master_password, created_at, tested_at)"
                . " VALUES (3, 'B', 'mail.example.com', 993, 'ssl', '', 0, 'dovecot', 'm', ?, 0, 0)", synapse_secret::seal('MPW', 'b2:server:3', $ringB));
            $xdb->query("INSERT INTO synapse_b2_mailboxes (id, address, login, user_id, source, included, password, password_by, route, tested_at, test_result, last_run, last_result, created_at)"
                . " VALUES (4, 'bo@example.com', 'bo', 6, 'user', 1, ?, 'admin', '', 0, '', 0, '', 0), (5, 'zed@example.com', 'zed@example.com', 5, 'user', 1, '', '', '', 0, '', 0, '', 0)",
                synapse_secret::seal('BOPW', 'b2:mbox:4', $ringB));
        }
        unset($xdb);
    }
    $abackup = json_decode((string) gzdecode(synapse_backup::payload("$adir/a.db", "$adir/a.php", 'test')), true);
    synapse_backuprestore::$test_ring = $ringB;
    $abefore = synapse_backuprestore::app_restore($abackup, "$adir/b.db", "$adir/b.php");
    synapse_backuprestore::$test_ring = null;
    $bdb = new PDO("sqlite:$adir/b.db");
    $bset = $bdb->query('SELECT k, v FROM synapse_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $bmb = $bdb->query('SELECT id, user_id, password FROM synapse_b2_mailboxes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $bsrv = $bdb->query('SELECT master_password FROM synapse_b2_servers WHERE id = 3')->fetchColumn();
    $busers = $bdb->query('SELECT username FROM users ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN);
    $bdb = null;
    $check($busers === ['ann@example.com', 'bo'] && $bset['install_id'] === 'bbbbbbbbbbbbbbbb' && $bset['cron_last'] === '222' && strpos($bset['b2'], '"reader"') !== false
        && synapse_secret::open($bset['b2_app_key'], 'b2:admin', $ringA) === 'APPKEY' && synapse_secret::open($bsrv, 'b2:server:3', $ringA) === 'MPW'
        && (int) $bmb[0]['user_id'] === 2 && synapse_secret::open($bmb[0]['password'], 'b2:mbox:4', $ringA) === 'BOPW' && (int) $bmb[1]['user_id'] === 0
        && strpos((string) file_get_contents("$adir/b.php"), "'k7' =>") !== false && is_file($abefore),
        'app data restore: users and settings come back from the backup; this server keeps its install id, backup connection, mail servers and mailbox list, its secrets sealed again with the restored keys');

    // part f: the cost hint uses the newest day whose backups all finished; the guide covers what the reviews asked for
    $dbytes = synapse_backupengine::day_bytes();
    $guide = (string) @file_get_contents(__DIR__ . '/../../../../docs/MAILBOX-BACKUP.md');
    $page = (string) file_get_contents(__DIR__ . '/../admin/mailbackup.php');
    $check($dbytes && $dbytes['bytes'] > 0 && $dbytes['day'] === '2026-12-08'
        && strpos($guide, '## 🚚 Moving to a new server') !== false && strpos($guide, 'Object Lock') !== false && strpos($guide, 'total mailbox size × days kept') !== false
        && strpos($guide, 'A change takes effect at the next run') !== false && strpos($guide, 'Restoring into another person\'s mailbox shows them that mail') !== false
        && strpos($guide, 'up to 8 seconds added to one webmail refresh every 2') !== false && strpos($guide, "needs the\n  **SQLite** database") !== false
        && strpos($guide, 'already finished that day is in the next day\'s backup') !== false && strpos($guide, 'bin/b2-restore.php') !== false && strpos($guide, "\u{2014}") === false
        && strpos($page, 'function cost_hint(') !== false && strpos($page, 'A change takes effect at the next run.') !== false && strpos($page, 'shows them this mail') !== false,
        'part f: the cost hint uses the newest finished day; the guide and the page cover the move to a new server, Object Lock, cost, retention, R4, SQLite, the in-day gap and restores into another mailbox');

    // b-R2: the real owner takes back a row another user made from their identity
    $edb->query("INSERT INTO users (user_id, username) VALUES (7, 'mallory'), (8, 'ceo@example.org')");
    $edb->query("INSERT INTO identities (identity_id, user_id, email, standard) VALUES (7, 7, 'ceo@example.org', 1)");
    synapse_mailroutes::user_signed_in(7, 'ceo@example.org', 'mallory', 'x');
    $mbx = synapse_mailroutes::mailbox_by_address('ceo@example.org');
    $edb->query("UPDATE synapse_b2_mailboxes SET password = 'sm2:k1:x', password_by = 'user' WHERE id = ?", $mbx['id']);
    synapse_mailbackup::save_config(['mode' => 'writer'] + synapse_mailbackup::config());
    synapse_mailroutes::user_signed_in(8, 'ceo@example.org', 'CEO@example.org', 'ceo-pw');
    $mbx2 = synapse_mailroutes::mailbox_by_address('ceo@example.org');
    $check($mbx['source'] === 'identity' && $mbx['user_id'] === 7 && $mbx2['user_id'] === 8 && $mbx2['source'] === 'user' && $mbx2['login'] === 'CEO@example.org'
        && $mbx2['password'] === '' && $mbx2['password_by'] === '',
        'b-R2: the user who signs in with an address takes over the row another user made from their identity; the password stored there is deleted');

    synapse_mailroutes::$test_db = synapse_mailroutes::$test_ring = synapse_mailroutes::$test_home = null;
    synapse_mailroutes::$test_ssl = [];
    synapse_mailbackup::$test_settings = synapse_mailbackup::$test_ring = synapse_mailbackup::$test_http = null;
    synapse_mailbackup::$test_opt = [];
    synapse_backupengine::$test_app = synapse_backupengine::$test_tmp = synapse_backupengine::$test_clock = synapse_backupengine::$test_today = null;
    unset($edb);
}
proc_terminate($bproc);
proc_close($bproc);
proc_terminate($iproc);
proc_close($iproc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rdir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($rdir);
