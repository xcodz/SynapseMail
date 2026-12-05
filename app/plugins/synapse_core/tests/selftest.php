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

// CLI self-check for the 2FA and secret helpers: php plugins/synapse_core/tests/selftest.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../lib/synapse_totp.php';
require __DIR__ . '/../lib/synapse_secret.php';
require __DIR__ . '/../lib/synapse_probe.php';
require __DIR__ . '/../lib/synapse_deliverability.php';
require __DIR__ . '/../lib/synapse_backup.php';
require __DIR__ . '/../lib/synapse_update.php';
require __DIR__ . '/../lib/synapse_platform.php';
require __DIR__ . '/../../../program/lib/Roundcube/rcube_utils.php';
require __DIR__ . '/../lib/synapse_sendas.php';
require __DIR__ . '/../lib/synapse_mailconfig.php';

$fail = 0;
$check = static function ($ok, $what) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

// RFC 6238 appendix B, SHA-1 vectors (last 6 of the 8-digit values)
$secret = synapse_totp::base32_encode('12345678901234567890');
foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037'] as $t => $want) {
    $check(synapse_totp::code($secret, $t) === $want, "RFC 6238 T={$t}");
}
$check(synapse_totp::base32_decode(synapse_totp::base32_encode('any bytes!')) === 'any bytes!', 'base32 round trip');
$check(synapse_totp::verify($secret, '287082', 59 + 30) !== false, 'accepts previous step (clock drift)');
$check(synapse_totp::verify($secret, '287082', 59 + 90) === false, 'rejects codes two steps old');
$check(synapse_totp::verify($secret, 'abc123', 59) === false, 'rejects non-numeric input');
$check(count(array_unique(synapse_totp::recovery_codes())) === 8, 'eight distinct recovery codes');

$enc = synapse_secret::encrypt('TOTPSECRET', 'install-key');
$check(synapse_secret::decrypt($enc, 'install-key') === 'TOTPSECRET', 'secret round trip');
$check(synapse_secret::decrypt($enc, 'other-key') === null, 'wrong key is refused');
$check(synapse_secret::decrypt(substr($enc, 0, -2) . 'AA', 'install-key') === null, 'tampering is detected');

$in = [['192.0.2.7', '192.0.2.0/24', true], ['192.0.3.7', '192.0.2.0/24', false], ['192.0.2.7', '192.0.2.7', true], ['10.1.2.3', '10.0.0.0/9', true],
    ['10.200.2.3', '10.0.0.0/9', false], ['2001:db8::1', '2001:db8::/32', true], ['2001:db9::1', '2001:db8::/32', false], ['192.0.2.7', '2001:db8::/32', false]];
foreach ($in as [$ip, $net, $want]) {
    $check(synapse_deliverability::ip_in($ip, $net) === $want, "SPF range $ip in $net");
}
$check(synapse_deliverability::score(['mx' => ['pass', ''], 'dkim' => ['partial', ''], 'dnsbl' => ['unknown', '']]) === 67, 'score skips unknown, partial counts half');

// backup: round trip through a throw-away database, restore into a second one
$dir = sys_get_temp_dir() . '/smtest-' . bin2hex(random_bytes(4));
mkdir($dir);
$mk = static function ($file, $user) {
    $pdo = new PDO('sqlite:' . $file);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY, username TEXT)');
    $pdo->exec('CREATE TABLE session (sess_id TEXT, vars TEXT)');
    $pdo->exec("INSERT INTO users (username) VALUES ('$user')");
    $pdo->exec("INSERT INTO session VALUES ('s1', 'x')");
};
$mk("$dir/a.db", 'alice@example.com');
$mk("$dir/b.db", 'bob@example.com');
$bk_ring = synapse_secret::new_key();
file_put_contents("$dir/a.cfg", "<?php\n\$config['des_key'] = 'AAAAAAAAAAAAAAAAAAAAAAAA';\n\$config['synapse_keys'] = ['k3' => '$bk_ring'];\n\$config['synapse_key_id'] = 'k3';\n");
file_put_contents("$dir/b.cfg", "<?php\n\$config['des_key'] = 'BBBBBBBBBBBBBBBBBBBBBBBB';\n\$config['imap_host'] = 'keep';\n");
[$file, $key] = synapse_backup::create("$dir/a.db", "$dir/a.cfg", 'test');
$check(strlen(preg_replace('/\s/', '', $key)) === 52, 'backup key is 52 characters');
$check(strpos($file, 'alice') === false, 'backup file is encrypted');
$bad = false;
try { synapse_backup::open($file, synapse_backup::key_to_text(random_bytes(32))); } catch (RuntimeException $e) { $bad = true; }
$check($bad, 'wrong backup key is refused');
$data = synapse_backup::open($file, strtolower($key));
$check(strpos(base64_decode($data['db']), 'alice') !== false, 'backup opens with its key (any case)');
synapse_backup::restore($data, "$dir/b.db", "$dir/b.cfg");
$pdo = new PDO("sqlite:$dir/b.db");
$check($pdo->query('SELECT group_concat(username) FROM users')->fetchColumn() === 'alice@example.com', 'restore replaces users');
$check((int) $pdo->query('SELECT COUNT(*) FROM session')->fetchColumn() === 0, 'restore ends all sessions');
$cfg = file_get_contents("$dir/b.cfg");
$check(strpos($cfg, 'AAAAAAAAAAAAAAAAAAAAAAAA') !== false && strpos($cfg, "'keep'") !== false, 'restore takes des_key, keeps mail settings');
$check(strpos($cfg, "\$config['synapse_keys'] = ['k3' => '$bk_ring'];") !== false && strpos($cfg, "\$config['synapse_key_id'] = 'k3';") !== false,
    'restore takes the key ring of the backup');
$check(count(glob("$dir/before-restore-*.db")) === 1, 'snapshot taken before restore');
// a crafted backup: extra SQL in its schema, an unknown table, a PHP object in the settings
$mk("$dir/c.db", 'carol@example.com');
$pdo = new PDO("sqlite:$dir/c.db");
$pdo->exec('ALTER TABLE users ADD COLUMN preferences TEXT');
$pdo->exec("CREATE TABLE evil (x TEXT)");
$pdo->exec("INSERT INTO evil VALUES ('<?php echo 1;')");
$pdo = null;
[$file, $key] = synapse_backup::create("$dir/c.db", "$dir/a.cfg", 'test');
$data = synapse_backup::open($file, $key);
sleep(1); // the before-restore snapshot is named by the second
synapse_backup::restore($data, "$dir/b.db", "$dir/b.cfg");
$pdo = new PDO("sqlite:$dir/b.db");
$check(!in_array('evil', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN), true), 'restore skips tables this server does not have');
$check($pdo->query('SELECT group_concat(username) FROM users')->fetchColumn() === 'carol@example.com', 'restore copies shared columns');
$pdo->exec('ALTER TABLE users ADD COLUMN preferences TEXT');
$pdo = null;
$pdo = new PDO("sqlite:$dir/c.db");
$pdo->exec("UPDATE users SET preferences = " . $pdo->quote(serialize(['x' => new ArrayObject()])));
$pdo = null;
[$file, $key] = synapse_backup::create("$dir/c.db", "$dir/a.cfg", 'test');
$refused = false;
sleep(1);
try { synapse_backup::restore(synapse_backup::open($file, $key), "$dir/b.db", "$dir/b.cfg"); } catch (RuntimeException $e) { $refused = true; }
$pdo = new PDO("sqlite:$dir/b.db");
$check($refused && $pdo->query('SELECT group_concat(username) FROM users')->fetchColumn() === 'carol@example.com', 'backup with PHP objects in settings refused, data unchanged');
$pdo = null;
$check(!synapse_backup::plain_serialized(serialize(new ArrayObject())) && synapse_backup::plain_serialized(serialize(['a' => [1, 'b']])), 'settings may hold arrays, not objects');
array_map('unlink', glob("$dir/*"));
rmdir($dir);

// update manifest signatures
$kp = sodium_crypto_sign_keypair();
$pub = base64_encode(sodium_crypto_sign_publickey($kp));
$man = json_encode(['product' => 'SynapseMail', 'type' => 'synapsemail-release', 'version' => '9.1', 'expires' => '2099-01-01', 'url' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)]);
$sig = base64_encode(sodium_crypto_sign_detached($man, sodium_crypto_sign_secretkey($kp)));
$check(synapse_update::verify($man, $sig, $pub)['version'] === '9.1', 'signed manifest accepted');
$check(synapse_update::verify(str_replace('9.1', '9.2', $man), $sig, $pub) === null, 'altered manifest refused');
$check(synapse_update::verify($man, $sig, synapse_update::PUBLIC_KEY) === null, 'manifest signed by another key refused');
$otherpub = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
$check(synapse_update::verify($man, $sig, [$otherpub, $pub])['version'] === '9.1' && synapse_update::verify($man, $sig, [$otherpub]) === null
    && synapse_update::accepted_keys()[0] === synapse_update::PUBLIC_KEY
    && strpos((string) @file_get_contents(__DIR__ . '/../../../../docker/verify-release.php') ?: 'const PUBLIC_KEYS_EXTRA', 'const PUBLIC_KEYS_EXTRA') !== false,
    'release keys: a signature by any accepted key is valid during a key change; the signing key comes first');
$check(!empty(synapse_update::check('file:///etc/passwd', '1.0')['error']), 'non-web update URL refused');
$check(!empty(synapse_update::check('http://example.com/release.json', '1.0')['error']), 'http update URL refused');
$check(synapse_update::verify(str_replace('https:', 'http:', $man), base64_encode(sodium_crypto_sign_detached(str_replace('https:', 'http:', $man), sodium_crypto_sign_secretkey($kp))), $pub) === null, 'signed manifest with an http download refused');

// signed release zips: install, keep per-install files, refuse tampering
$sk = sodium_crypto_sign_secretkey($kp);
$pkgdir = sys_get_temp_dir() . '/sm-upd-' . bin2hex(random_bytes(4));
mkdir("$pkgdir/site/config", 0700, true);
mkdir("$pkgdir/site/db", 0700);
file_put_contents("$pkgdir/site/config/synapse.inc.php", 'SECRET');
file_put_contents("$pkgdir/site/db/synapsemail.db", 'DATA');
file_put_contents("$pkgdir/site/old.txt", 'old');
file_put_contents("$pkgdir/site/.htaccess", "Old\n# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler x\n# php -- END cPanel-generated handler, do not edit\n");
$mkzip = static function ($name, array $files, $version = '9.9', array $extra = [], $type = 'synapsemail-package') use ($pkgdir, $sk) {
    $list = [];
    foreach ($files as $p => $c) {
        $list[$p] = hash('sha256', $c);
    }
    $man = json_encode(['product' => 'SynapseMail', 'type' => $type, 'version' => $version, 'files' => $list]);
    $z = new ZipArchive();
    $z->open("$pkgdir/$name", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files + $extra as $p => $c) {
        $z->addFromString($p, $c);
    }
    $z->addFromString(synapse_update::PACKAGE_MANIFEST, $man);
    $z->addFromString(synapse_update::PACKAGE_SIG, base64_encode(sodium_crypto_sign_detached($man, $sk)));
    $z->close();

    return "$pkgdir/$name";
};
$good = ['old.txt' => 'new', 'plugins/x/new.php' => '<?php', 'config/synapse.inc.php' => 'EVIL', 'db/synapsemail.db' => 'EVIL', '.htaccess' => "New\n"];
$pkg = synapse_update::open($mkzip('good.zip', $good), '3.4', $pub);
$res = synapse_update::apply($pkg, "$pkgdir/site", "$pkgdir/rollback.zip");
$check($res['changed'] === 2 && $res['added'] === 1 && file_get_contents("$pkgdir/site/old.txt") === 'new' && is_file("$pkgdir/site/plugins/x/new.php"), 'signed update installs changed and new files');
$check(file_get_contents("$pkgdir/site/config/synapse.inc.php") === 'SECRET' && file_get_contents("$pkgdir/site/db/synapsemail.db") === 'DATA', 'update never touches config secrets or the database');
$check(strpos(file_get_contents("$pkgdir/site/.htaccess"), "New\n") === 0 && strpos(file_get_contents("$pkgdir/site/.htaccess"), 'AddHandler x') !== false, 'update keeps the cPanel PHP handler in .htaccess');
$rb = new ZipArchive();
$check($rb->open("$pkgdir/rollback.zip") === true && $rb->getFromName('old.txt') === 'old' && in_array('plugins/x/new.php', explode("\n", trim($rb->getFromName('ROLLBACK-NEW-FILES.txt'))), true), 'rollback copy holds the replaced files');
$rb->close();
$refused = static function ($fn) { try { $fn(); return false; } catch (RuntimeException $e) { return true; } };
$check($refused(static function () use ($mkzip, $pub) { synapse_update::open($mkzip('old.zip', ['a' => 'b'], '3.4'), '3.4', $pub); }), 'same or older version refused');
$check($refused(static function () use ($mkzip) { synapse_update::open($mkzip('other.zip', ['a' => 'b']), '3.4', synapse_update::PUBLIC_KEY); }), 'zip signed by another key refused');
$check($refused(static function () use ($mkzip, $pub) { synapse_update::open($mkzip('extra.zip', ['a' => 'b'], '9.9', ['evil.php' => 'x']), '3.4', $pub); }), 'file outside the signed list refused');
$check($refused(static function () use ($mkzip, $pub) { synapse_update::open($mkzip('slip.zip', ['../escape.php' => 'x']), '3.4', $pub); }), 'path traversal refused');
$tamper = $mkzip('tamper.zip', ['a.txt' => 'good']);
$z = new ZipArchive();
$z->open($tamper);
$z->addFromString('a.txt', 'evil');
$z->close();
$check($refused(static function () use ($tamper, $pub, $pkgdir) { synapse_update::apply(synapse_update::open($tamper, '3.4', $pub), "$pkgdir/site", "$pkgdir/rb2.zip"); }), 'changed file content refused');
$unsigned = new ZipArchive();
$unsigned->open("$pkgdir/unsigned.zip", ZipArchive::CREATE);
$unsigned->addFromString('a.txt', 'x');
$unsigned->close();
$check($refused(static function () use ($pkgdir, $pub) { synapse_update::open("$pkgdir/unsigned.zip", '3.4', $pub); }), 'unsigned zip refused');
// CORE-016: the next update removes files the new release no longer has (only unchanged, listed, outside data folders)
$check(is_file("$pkgdir/site/" . synapse_update::PACKAGE_MANIFEST) && is_file("$pkgdir/site/" . synapse_update::PACKAGE_SIG),
    'update writes its signed file list into the install');
file_put_contents("$pkgdir/site/kept-edit.txt", 'edited by the admin');
$second = ['old.txt' => 'newer', '.htaccess' => "New\n", 'kept-edit.txt' => 'original'];
$pkg1 = synapse_update::open($mkzip('first.zip', $good + ['kept-edit.txt' => 'original', 'plugins/y/gone.php' => 'g']), '9.8', $pub);
synapse_update::apply($pkg1, "$pkgdir/site", "$pkgdir/rb-first.zip", $pub);
file_put_contents("$pkgdir/site/kept-edit.txt", 'edited by the admin');
unset($second['kept-edit.txt']);
$pkg2 = synapse_update::open($mkzip('second.zip', $second, '9.10'), '9.9', $pub);
$r2 = synapse_update::apply($pkg2, "$pkgdir/site", "$pkgdir/rb-second.zip", $pub);
$check($r2['removed'] === 2 && !is_file("$pkgdir/site/plugins/x/new.php") && !is_dir("$pkgdir/site/plugins/y") && is_file("$pkgdir/site/kept-edit.txt")
    && file_get_contents("$pkgdir/site/config/synapse.inc.php") === 'SECRET' && file_get_contents("$pkgdir/site/db/synapsemail.db") === 'DATA',
    'update removes dropped files and their empty folders; keeps changed files, config and the database');
$restored = synapse_update::rollback("$pkgdir/site", "$pkgdir/rb-second.zip");
$check($restored['restored'] >= 3 && $restored['failed'] === [] && file_get_contents("$pkgdir/site/plugins/x/new.php") === '<?php' && file_get_contents("$pkgdir/site/old.txt") === 'new'
    && json_decode(file_get_contents("$pkgdir/site/" . synapse_update::PACKAGE_MANIFEST), true)['version'] === '9.9',
    'rollback puts back replaced and removed files and the previous file list');
file_put_contents("$pkgdir/site/" . synapse_update::PACKAGE_SIG, base64_encode(str_repeat('x', 64)));
$check(synapse_update::dropped("$pkgdir/site", [], $pub) === [], 'without a valid signature on the installed list nothing is removed');
// CORE-007: an update that stops half way is undone by the next request; one still running is left alone
$check(!is_file("$pkgdir/site/" . synapse_update::JOURNAL) && synapse_update::recover("$pkgdir/site") === null, 'a finished update leaves no journal');
$pkg3 = synapse_update::open($mkzip('third.zip', ['old.txt' => 'third', '.htaccess' => "New\n"], '9.11'), '9.9', $pub);
synapse_update::apply($pkg3, "$pkgdir/site", "$pkgdir/site/db/rollback-v9.9-20260101-000000.zip", $pub);
// as if the process had died after writing: the journal is still there and nobody holds its lock
file_put_contents("$pkgdir/site/" . synapse_update::JOURNAL, json_encode(['rollback' => 'rollback-v9.9-20260101-000000.zip', 'to' => '9.11', 'started' => time()]));
$held = fopen("$pkgdir/site/" . synapse_update::JOURNAL, 'r');
flock($held, LOCK_EX);
$while_running = synapse_update::recover("$pkgdir/site");
flock($held, LOCK_UN);
fclose($held);
$rec = synapse_update::recover("$pkgdir/site");
$check($while_running === null && is_array($rec) && $rec['to'] === '9.11' && $rec['restored'] >= 1 && $rec['error'] === null
    && file_get_contents("$pkgdir/site/old.txt") === 'new' && !is_file("$pkgdir/site/" . synapse_update::JOURNAL),
    'update journal: an interrupted update is put back by the next request, never while an update still runs');
// U1 (review): once the database moved on for the new version, the previous files are not put back
$pkg4 = synapse_update::open($mkzip('fourth.zip', ['old.txt' => 'fourth', '.htaccess' => "New\n"], '9.12'), '9.9', $pub);
synapse_update::apply($pkg4, "$pkgdir/site", "$pkgdir/site/db/rollback-v9.9-20260102-000000.zip", $pub, ['schema_before' => 3]);
file_put_contents("$pkgdir/site/" . synapse_update::JOURNAL, json_encode(['rollback' => 'rollback-v9.9-20260102-000000.zip', 'to' => '9.12', 'started' => time(), 'schema_before' => 3]));
$u1 = synapse_update::recover("$pkgdir/site", 5);
$check(is_array($u1) && strpos((string) $u1['error'], 'database is already updated') !== false && file_get_contents("$pkgdir/site/old.txt") === 'fourth'
    && is_file("$pkgdir/site/" . synapse_update::JOURNAL) && synapse_update::recover("$pkgdir/site", 5) === null,
    'update journal: after migrations ran, the new files stay; the journal is kept and not retried at once');
// A3: a stuck journal can be cleared when the files of the running version are complete, never while an update runs
$in1 = synapse_update::installed_intact("$pkgdir/site", '9.12', $pub);
$in2 = synapse_update::installed_intact("$pkgdir/site", '9.11', $pub);
file_put_contents("$pkgdir/site/old.txt", 'changed');
$in3 = synapse_update::installed_intact("$pkgdir/site", '9.12', $pub);
file_put_contents("$pkgdir/site/old.txt", 'fourth');
$ht = (string) file_get_contents("$pkgdir/site/.htaccess");
file_put_contents("$pkgdir/site/.htaccess", rtrim($ht, "\n") . "\n\n# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler x .php\n# php -- END cPanel-generated handler, do not edit\n");
$in4 = synapse_update::installed_intact("$pkgdir/site", '9.12', $pub);
file_put_contents("$pkgdir/site/.htaccess", $ht);
$jf = "$pkgdir/site/" . synapse_update::JOURNAL;
$held = fopen($jf, 'r+');
flock($held, LOCK_EX);
$busy = synapse_update::clear_journal("$pkgdir/site");
flock($held, LOCK_UN);
fclose($held);
$job3 = synapse_update::journal("$pkgdir/site");
$cleared = synapse_update::clear_journal("$pkgdir/site");
$check($in1['ok'] && $in1['checked'] === 2 && !$in2['ok'] && !$in3['ok'] && $in3['bad'] === ['old.txt'] && $in4['ok']
    && $busy === false && is_array($job3) && ($job3['to'] ?? '') === '9.12' && $cleared && !is_file($jf) && synapse_update::journal("$pkgdir/site") === null,
    'update journal: the files of a version are checked against its signed list (cPanel handler allowed); a journal is cleared only when no update holds it');
$core_a3 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$adm_a3 = (string) file_get_contents(__DIR__ . '/../admin/admin.php');
$check(strpos($core_a3, "\$res['to'] === self::VERSION\n            && synapse_update::installed_intact(INSTALL_PATH, self::VERSION)['ok'] && synapse_update::clear_journal(INSTALL_PATH)") !== false
    && strpos($adm_a3, "case 'update_journal_clear':\n            // the journal stops migrations and re-encryption: only after a fresh authenticator code (A3)\n            if ((\$err = admin_stepup(") !== false,
    'update journal: cleared by itself only for complete files of the running version; the admin clear needs an authenticator code');
@unlink("$pkgdir/site/" . synapse_update::JOURNAL);
// A4: Roundcube's own tables count for the rollback guard; its schema step waits for a journal and takes the lock
file_put_contents("$pkgdir/site/" . synapse_update::JOURNAL, json_encode(['rollback' => 'rollback-v9.9-20260102-000000.zip', 'to' => '9.12', 'started' => time(),
    'schema_before' => 5, 'rc_schema_before' => 2025111800]));
$a4 = synapse_update::recover("$pkgdir/site", 5, 2026010100);
$rcs = substr($core_a3, strpos($core_a3, 'public static function ensure_roundcube_schema()'), 2400);
$check(is_array($a4) && strpos((string) $a4['error'], 'database is already updated') !== false && file_get_contents("$pkgdir/site/old.txt") === 'fourth'
    && strpos($rcs, 'if (is_file(INSTALL_PATH . synapse_update::JOURNAL)) {') !== false && strpos($rcs, "/synapse-schema.lock', 'c');") !== false
    && strpos($rcs, 'flock($lock, LOCK_EX | LOCK_NB)') !== false && strpos($adm_a3, "'rc_schema_before' => \$rc_before") !== false
    && strpos($adm_a3, "(int) synapse_core::roundcube_schema() > (int) \$job['rc_schema_before']") !== false,
    'update journal: no rollback once Roundcube\'s tables moved on; Roundcube\'s schema step waits for an update and runs once at a time');
$upd_a5 = (string) file_get_contents(__DIR__ . '/../lib/synapse_update.php');
$check(strpos($upd_a5, "ftruncate(\$jh, 0);\n            fflush(\$jh);\n            @unlink(\$root . self::JOURNAL);") !== false
    && strpos($upd_a5, "\$now['ino'] !== fstat(\$jh)['ino']") !== false && strpos($upd_a5, 'clearstatcache(true, $file);') !== false,
    'update journal: a finished update empties its journal before removing it, and recovery only acts on the file still at that path');
$adm_a6 = (string) file_get_contents(__DIR__ . '/../admin/admin.php');
$check(strpos($adm_a6, "\$waiting = \$ver < 3 ? otp_waiting(\$db) : 0;") !== false && substr_count($adm_a6, 'with two-factor sign-in from 3.5 cannot sign in until') === 2
    && strpos($adm_a6, 'function otp_waiting($db)') !== false,
    'overview: while migration 3 has not run, the schema row counts the users with a 3.5 two-factor record who cannot sign in');
$core_a7 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$ui_a7 = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$check(preg_match('/function action_session_end\(\).*?if \(\$others\) \{\s*\$this->require_stepup\(\);.*?synapse_devices::end_sessions\(/s', $core_a7) === 1
    && strpos($ui_a7, "b.dataset.sessionOthers ? stepUp(end) : end();") !== false && strpos($ui_a7, 'if (res.stepup) { st.stepup_until = 0; return stepUp(end); }') !== false
    && strpos($ui_a7, 'st.sessions = res.sessions === undefined ? [] : res.sessions;') !== false,
    'sessions: signing out every other session needs a fresh confirmation; with sessions outside the database the card stays "unavailable"');
$at_a9 = (string) file_get_contents(__DIR__ . '/../lib/synapse_atomic.php');
$check(strpos($at_a9, "['sqlite' => 'INSERT OR IGNORE', 'mysql' => 'INSERT IGNORE'][\$provider] ?? 'INSERT'") !== false
    && strpos($at_a9, "\$provider === 'postgres' ? ' ON CONFLICT (`k`) DO NOTHING' : ''") !== false,
    'counters: a counter row that already exists is no duplicate-key error on MySQL or PostgreSQL');
$bk_a10 = (string) file_get_contents(__DIR__ . '/../lib/synapse_backup.php');
$ok_a10 = strpos($bk_a10, "if (!@touch(\$src) || !@chmod(\$src, 0600) || file_put_contents(\$src, base64_decode(\$backup['db'])) === false) {") !== false;
foreach (['tasks', 'schema'] as $b) {
    $ok_a10 = $ok_a10 && strpos((string) file_get_contents(__DIR__ . "/../bin/$b.php"), "if (strpos(PHP_SAPI, 'cgi') === 0 && empty(\$_SERVER['REQUEST_METHOD'])) {") !== false;
}
$check($ok_a10, 'restore: the unpacked backup is owner-only before the data goes in; cron with php-cgi says what to use instead of ending silently');
// B3: the RTF body of a winmail.dat is offered as message.rtf (Roundcube's RTF to HTML converter is not shipped)
require_once __DIR__ . '/../../../program/lib/Roundcube/rcube_tnef_decoder.php';
require_once __DIR__ . '/../../../program/lib/Roundcube/rcube_message_part.php';
require_once __DIR__ . '/../lib/synapse_tnef.php';
$tnef = static function ($rtf, $file = null) {
    $attr = static function ($lvl, $id, $data) { return chr($lvl) . pack('V', $id) . pack('V', strlen($data)) . $data . pack('v', 0); };
    $out = pack('V', 0x223E9F78) . pack('v', 1) . $attr(1, 0x89006, pack('V', 0x10000));
    if ($rtf !== null) {
        $blob = pack('V', strlen($rtf) + 12) . pack('V', strlen($rtf)) . pack('V', 0x414C454D) . pack('V', 0) . $rtf;
        $props = pack('V', 1) . pack('v', 0x0102) . pack('v', 0x1009) . pack('V', 1) . pack('V', strlen($blob)) . str_pad($blob, strlen($blob) + (4 - strlen($blob) % 4) % 4, "\0");
        $out .= $attr(1, 0x69003, $props);
    }
    if ($file !== null) {
        $out .= $attr(2, 0x69002, str_repeat("\0", 14)) . $attr(2, 0x18010, $file[0] . "\0") . $attr(2, 0x6800F, $file[1]);
    }

    return $out;
};
$rtf_text = '{\\rtf1\\ansi Hello from the \\b RTF\\b0 body.\\par}';
$tp = new rcube_message_part();
[$tp->ctype_primary, $tp->ctype_secondary, $tp->mime_id] = ['application', 'ms-tnef', '2'];
$hp = new rcube_message_part();
$rtf_part = synapse_tnef::part('2', (string) synapse_tnef::rtf_body($tnef($rtf_text, ['notes.txt', 'file inside'])));
$check(synapse_tnef::rtf_body($tnef($rtf_text, ['notes.txt', 'file inside'])) === $rtf_text && synapse_tnef::rtf_body($tnef(null, ['notes.txt', 'x'])) === null
    && synapse_tnef::rtf_body('not tnef') === null && synapse_tnef::tnef_ids(['1' => $hp, '2' => $tp]) === ['2']
    && synapse_tnef::tnef_ids(['2' => $tp, 'winmail.2.html' => $hp]) === [] && synapse_tnef::tnef_ids(['2' => $tp, 'winmail.2.rtf' => $hp]) === []
    && $rtf_part->mime_id === 'winmail.2.rtf' && $rtf_part->mimetype === 'application/rtf' && $rtf_part->filename === 'message.rtf' && $rtf_part->body === $rtf_text
    && strpos((string) file_get_contents(__DIR__ . '/../synapse_core.php'), "\$this->add_hook('message_load', ['synapse_tnef', 'message_load']);") !== false,
    'winmail.dat: an RTF body Roundcube cannot show is offered as message.rtf; parts with an HTML body are left alone');
@unlink("$pkgdir/site/" . synapse_update::JOURNAL);
// U2 (review): a file that cannot be written back is counted, never reported as put back
$rbz = new ZipArchive();
$rbz->open("$pkgdir/u2.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
$rbz->addFromString('blocked/file.txt', 'old');
$rbz->addFromString('fine.txt', 'old');
$rbz->addFromString('ROLLBACK-NEW-FILES.txt', "\n");
$rbz->close();
file_put_contents("$pkgdir/site/blocked", 'a file where a folder is needed');
$u2 = synapse_update::rollback("$pkgdir/site", "$pkgdir/u2.zip");
$check($u2['restored'] === 1 && $u2['failed'] === ['blocked/file.txt'] && file_get_contents("$pkgdir/site/fine.txt") === 'old'
    && !glob("$pkgdir/site/*.sm-*"), 'rollback: files that cannot be written are listed, no half-written file is left');
// CORE-009: each signed document says what it is; a list older than one seen before is refused; expiry
$pkgman = json_encode(['product' => 'SynapseMail', 'type' => 'synapsemail-package', 'version' => '9.1', 'url' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)]);
$untyped = json_encode(['product' => 'SynapseMail', 'version' => '9.1', 'url' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)]);
$noexp = json_encode(['product' => 'SynapseMail', 'type' => 'synapsemail-release', 'version' => '9.1', 'url' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)]);
$check(synapse_update::verify($noexp, base64_encode(sodium_crypto_sign_detached($noexp, $sk)), $pub) === null
    && synapse_update::verify($pkgman, base64_encode(sodium_crypto_sign_detached($pkgman, $sk)), $pub) === null
    && synapse_update::verify($untyped, base64_encode(sodium_crypto_sign_detached($untyped, $sk)), $pub) === null
    && $refused(static function () use ($mkzip, $pub) { synapse_update::open($mkzip('typed-wrong.zip', ['a' => 'b'], '9.9', [], 'synapsemail-release'), '3.4', $pub); }),
    'a signed package list is not accepted as a release list, nor the other way round, nor one without a type');
$m91 = synapse_update::verify($man, $sig, $pub);
$check(!empty(synapse_update::judge($m91, '3.6', '9.2')['error']) && synapse_update::judge($m91, '3.6', '9.1')['newer'] === true
    && synapse_update::stale(['expires' => '2020-01-01']) && !synapse_update::stale(['expires' => gmdate('Y-m-d', time() + 86400)]) && !synapse_update::stale([]),
    'update check refuses a list older than one seen before; an expired list is reported');
exec('rm -rf ' . escapeshellarg($pkgdir));

// hosting panel detection from install paths
foreach ([
    '/home/alice/public_html/mail' => 'cpanel', '/home2/bob/public_html' => 'cpanel',
    '/home/alice/domains/example.com/public_html/mail' => 'directadmin',
    '/home/alice/web/example.com/public_html/mail' => 'hestia',
    '/home/site/htdocs/example.com/mail' => 'cloudpanel',
    '/var/www/vhosts/example.com/httpdocs/mail' => 'plesk',
    '/var/www/clients/client1/web3/web/mail' => 'ispconfig',
    '/www/wwwroot/example.com/mail' => 'aapanel',
    '/var/www/html/mail' => 'plain', '/srv/synapsemail' => 'plain',
] as $path => $want) {
    $check(synapse_platform::panel($path) === $want, "panel $path -> $want");
}
$check(synapse_platform::web_server('nginx/1.24.0') === 'nginx' && synapse_platform::web_server('LiteSpeed') === 'litespeed'
    && synapse_platform::web_server('Apache/2.4.58 (Ubuntu)') === 'apache', 'web server detection');
$check(synapse_platform::base_url('/mail/public_html/install.php') === '/mail' && synapse_platform::base_url('/install.php') === '', 'install base URL');
$snip = synapse_platform::nginx_snippet('/mail');
$check(strpos($snip, 'location ^~ /mail/db/ { return 404;') !== false && strpos($snip, 'location ^~ /mail/config/') !== false, 'nginx rules deny db and config');
foreach (array_keys(synapse_platform::PANELS) as $p) {
    foreach (['php', 'ext', 'perms', 'https', 'protect', 'mail'] as $topic) {
        if (synapse_platform::help($topic, $p, 'intl') === '') {
            $check(false, "help text $p/$topic");
        }
    }
}
$check(strpos(synapse_platform::help('ext', 'plain', 'pdo_sqlite'), 'php8.3-sqlite3') !== false, 'extension package names');

// Send As: the network guard refuses every private, local and reserved address, also when hidden inside IPv6
foreach (['127.0.0.1', '10.1.2.3', '172.16.5.4', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '198.18.0.1', '224.0.0.1', '255.255.255.255',
    '::1', '::', 'fe80::1', 'fc00::1', 'fd12::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '2002:7f00:1::', '::127.0.0.1'] as $ip) {
    $check(!synapse_sendas::is_public($ip), "send as blocks $ip");
}
foreach (['8.8.8.8', '142.250.1.108', '2a00:1450:4001::6d', '::ffff:8.8.8.8', '64:ff9b::808:808'] as $ip) {
    $check(synapse_sendas::is_public($ip), "send as allows $ip");
}
$check(synapse_sendas::resolve('127.0.0.1', false) === 'blocked' && synapse_sendas::resolve('10.0.0.5', true) === ['10.0.0.5'], 'local servers only with the admin switch');
$check(synapse_sendas::resolve('bad host!', false) === 'host' && !synapse_sendas::valid_host('mail.local') && !synapse_sendas::valid_host('localhost')
    && synapse_sendas::valid_host('smtp.gmail.com'), 'server names are checked');
$check(in_array(465, synapse_sendas::PORTS, true) && !in_array(22, synapse_sendas::PORTS, true) && !in_array(6379, synapse_sendas::PORTS, true), 'only mail ports');
$check(synapse_sendas::name_match('mail.example.com', '*.example.com') && !synapse_sendas::name_match('a.b.example.com', '*.example.com')
    && !synapse_sendas::name_match('example.com', '*.example.com') && synapse_sendas::name_match('smtp.x.io', 'smtp.x.io'), 'certificate name rules');
foreach ([['535-5.7.8 Username and Password not accepted', 'auth'], ['534-5.7.9 Application-specific password required', 'apppass'],
    ['535 5.7.139 Authentication unsuccessful, basic authentication is disabled', 'msauth'], ['554 5.7.60 Client does not have permissions to send as this sender', 'sendas'],
    ['synapse-notls: the connection is not encrypted', 'notls']] as [$reply, $want]) {
    $check(synapse_sendas::error_key(['label' => 'smtpautherror', 'vars' => ['msg' => $reply]]) === $want, "SMTP reply -> $want");
}
$check(synapse_sendas::error_key(['label' => 'smtpconnerror', 'vars' => ['msg' => 'Failed to connect socket']]) === 'connect', 'connection errors are probed');
$xml = '<?xml version="1.0"?><clientConfig version="1.1"><emailProvider id="example.com"><outgoingServer type="smtp"><hostname>plain.example.com</hostname><port>25</port>'
    . '<socketType>plain</socketType><authentication>password-cleartext</authentication></outgoingServer><outgoingServer type="smtp"><hostname>smtp.%EMAILDOMAIN%</hostname>'
    . '<port>587</port><socketType>STARTTLS</socketType><authentication>password-cleartext</authentication><username>%EMAILLOCALPART%</username></outgoingServer></emailProvider></clientConfig>';
$got = synapse_mailconfig::parse_xml($xml, 'sara@example.com');
$check($got && $got['host'] === 'smtp.example.com' && $got['port'] === 587 && $got['security'] === 'starttls' && $got['username'] === '%EMAILLOCALPART%', 'autoconfig: first encrypted SMTP server');
$check(synapse_mailconfig::parse_xml('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><clientConfig><emailProvider><outgoingServer type="smtp">'
    . '<hostname>&e;</hostname><port>465</port><socketType>SSL</socketType></outgoingServer></emailProvider></clientConfig>', 'a@b.com') === null, 'autoconfig refuses entities (XXE)');
$check(synapse_mailconfig::parse_xml(str_replace(['STARTTLS', 'plain'], 'plain', $xml), 'a@example.com') === null, 'autoconfig never uses plain text servers');
$p = synapse_mailconfig::provider_by_domain('yahoo.co.uk');
$check($p && $p['host'] === 'smtp.mail.yahoo.com' && synapse_mailconfig::provider_by_domain('hotmail.de')['tip'] === 'oauth', 'known providers');
$check(synapse_mailconfig::provider_by_mx('example-com.mail.protection.outlook.com.')['key'] === 'microsoft365' && synapse_mailconfig::provider_by_mx('aspmx.l.google.com')['key'] === 'gmail', 'providers by MX');
$check(synapse_mailconfig::base_domain('mx1.example.co.uk') === 'example.co.uk' && synapse_mailconfig::base_domain('mx.mail.example.com') === 'example.com', 'MX base domain');
$check(synapse_sendas::clean_password('abcd efgh ijkl mnop') === 'abcdefghijklmnop' && synapse_sendas::clean_password("abcd\u{00A0}efgh ijkl mnop\n") === 'abcdefghijklmnop'
    && synapse_sendas::clean_password('my pass phrase 1') === 'my pass phrase 1' && synapse_sendas::clean_password("Secret 9\r\n") === 'Secret 9', 'App Password spaces removed, other passwords kept');
$src = (string) file_get_contents(__DIR__ . '/../lib/synapse_sendas.php');
$inbox = (string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php');
preg_match_all("/rl_(?:fail|blocked)\(\['(\w+)'/", $src . $inbox, $m);
$core = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check($m[1] && !array_filter(array_unique($m[1]), static function ($k) use ($core) { return !preg_match("/'$k' => \d+/", $core); }), 'send as rate limits are registered');
$check(strpos($src, "'smtp_auth_type' => synapse_smtp_tls::METHOD") !== false, 'send as signs in only after TLS');
$check(strpos($src, "'verify_peer' => true, 'verify_peer_name' => true") !== false, 'send as checks server certificates');
$check(strpos($inbox, 'public const PORT = 993;') !== false && strpos($inbox, "'ssl_mode' => 'ssl'") !== false, 'other inboxes use IMAP over TLS on port 993 only');
$check(strpos($inbox, "'verify_peer' => true, 'verify_peer_name' => true") !== false && strpos($inbox, 'synapse_sendas::resolve($host)') !== false, 'other inboxes check certificates and block private addresses');
$check(strpos($inbox, "\$rcmail->task === 'mail'") !== false, 'other inboxes only replace the mailbox on the mail screens');
// All inboxes: folder names of other inboxes, and every message call routed to the right server
require_once __DIR__ . '/../lib/synapse_inbox.php';
$check(synapse_inbox::parse_folder(synapse_inbox::folder_of(12, 'Sent Items')) === [12, 'Sent Items'] && synapse_inbox::parse_folder('INBOX') === null
    && synapse_inbox::parse_folder('@sm#x:INBOX') === null && synapse_inbox::parse_folder('@sm#3:') === null, 'all inboxes: folder names of other inboxes round-trip, own folders stay own');
$router = (string) file_get_contents(__DIR__ . '/../lib/synapse_router.php');
$routed = ['count', 'list_messages', 'get_message_headers', 'get_message', 'get_message_part', 'get_raw_body', 'get_raw_headers', 'print_raw_body', 'set_flag',
    'move_message', 'copy_message', 'delete_message', 'expunge_message', 'list_flags', 'index', 'folder_status', 'folder_info', 'folder_data', 'folder_exists'];
$check(!array_filter($routed, static function ($f) use ($router) { return strpos($router, "public function {$f}(") === false; }), 'all inboxes: every message call of another inbox goes to its own server');
// core reads the connection settings by driver name (imap_conn_options, imap_auth_type...): the driver name must not change
$check(strpos($inbox, "config->set('storage_driver'") === false && strpos($inbox, "add_hook('storage_init'") !== false, 'all inboxes: own mailbox keeps the imap_* connection settings');
$check(strpos($router, 'isset(synapse_inbox::$others[$iid])') !== false && strpos($inbox, 'self::rows($rcmail->user->ID)') !== false, 'all inboxes: only the signed-in user\'s own inboxes can be opened');

// CE-003: list previews of other inboxes come from their own server; next and previous follow the All inboxes order
$preview3 = (string) file_get_contents(__DIR__ . '/../../synapse_preview/synapse_preview.php');
$check(strpos($preview3, "method_exists(\$storage, 'sm_conn') && strncmp((string) \$folder, '@sm#', 4) === 0") !== false
    && strpos($preview3, '$this->fetch_previews($kid_conn, $real, $uids)') !== false
    && strpos($router, 'public function sm_conn($folder, callable $fn)') !== false && strpos($router, '$k->conn instanceof rcube_imap_generic ? $fn($k->conn, $r) : null') !== false,
    'all inboxes: a list preview of another inbox is fetched over that inbox\'s own connection, never the own one');
$check(strpos($router, "if (\$this->sm_raw || !synapse_inbox::\$all || !synapse_inbox::\$others || rcmail::get_instance()->action !== 'pagenav'") !== false
    && strpos($router, "if (\$nav = \$this->sm_nav(\$folder, \$sort_field, \$sort_order)) {") !== false
    && substr_count($router, '$this->sm_merged(') === 2 && strpos($router, 'class synapse_merged_index extends rcube_result_multifolder') !== false,
    'all inboxes: next and previous use the same merged order as the list, only for pagenav, never while the own mailbox is asked directly');
require_once __DIR__ . '/../../../program/lib/Roundcube/rcube_result_multifolder.php';
$mfi = new rcube_result_multifolder(['INBOX', '@sm#2:INBOX']);
$mfh = [];
foreach ([[1, 'INBOX'], [1, '@sm#2:INBOX'], [2, 'INBOX']] as [$u, $f]) {
    $mfh[] = (object) ['uid' => $u, 'folder' => $f];
}
$mfi->set_message_index($mfh, '', 'DESC');
$mfi->folder = '@sm#2:INBOX';
$check($mfi->exists('1', true) === 1 && $mfi->get_element(0) === '1-INBOX' && $mfi->get_element(2) === '2-INBOX' && $mfi->count() === 0,
    'all inboxes: core finds the shown message of another inbox in the merged order by its plain uid');

// CE-002: time limits for other inboxes; one slow or dead server cannot hold up the list
$met = ini_get('max_execution_time');
ini_set('max_execution_time', '0');
$b0 = [synapse_inbox::budget_left(), synapse_inbox::timeout()];
ini_set('max_execution_time', '12');
$b12 = [synapse_inbox::budget_left(), synapse_inbox::timeout()];
ini_set('max_execution_time', '3');
$b3 = [synapse_inbox::budget_left(), synapse_inbox::timeout()];
ini_set('max_execution_time', (string) $met);
$check($b0 === [8.0, 5] && $b12 === [4.0, 4] && $b3 === [2.0, 2],
    'all inboxes: other inboxes share 8 s per request (less when PHP\'s limit is short), at most 5 s each');
$inbox2 = (string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php');
$router2 = (string) file_get_contents(__DIR__ . '/../lib/synapse_router.php');
$skiplang = true;
foreach (['en_US', 'ar_SA', 'fa_IR'] as $l) {
    $messages = [];
    include __DIR__ . "/../localization/$l.inc";
    $skiplang = $skiplang && strpos((string) ($messages['ib_skipped'] ?? ''), '$email') !== false;
}
$check($skiplang && strpos($router2, 'synapse_inbox::timed($iid, function () use ($iid) {') !== false && strpos($router2, '}, $fail, $grace) : $fail;') !== false && strpos($router2, "fetch_headers(\$r, \$uids, false); }, [], INF)") !== false
    && strpos($inbox2, "\$timeout = self::timeout();\n        \$o = \$pw ? self::conn_options(\$row['host'], \$timeout) : 'failed';") !== false && strpos($inbox2, "self::test(\$r['host'], \$r['username'], \$pw, \$timeout)") !== false
    && strpos($inbox2, "if (\$down > time() - self::DOWN_FOR) {") !== false && strpos($router2, 'synapse_inbox::say_skipped($iid); // only when its rows are missing') !== false
    && substr_count($inbox2, 'self::failed_within($iid, $timeout);') === 2 && strpos($inbox2, 'if ($timeout >= self::ACCOUNT_TIMEOUT) {') !== false,
    'all inboxes: connecting, every call and the unread counts of other inboxes run within the time limit; a skipped inbox is named, a dead one (failed with its full timeout) rests 60 s');

// CE-001: All inboxes pages from per-inbox sorted UID sets, merged by sort key; count, rows and next/previous agree
$ms = [0 => ['uids' => [5, 3, 1], 'keys' => [5 => 100, 3 => 80, 1 => 60]], 2 => ['uids' => [9, 8], 'keys' => [9 => 90, 8 => 70]]];
$asc = [0 => ['uids' => [1, 3], 'keys' => [1 => 60, 3 => 80]], 2 => ['uids' => [8, 9], 'keys' => [8 => 70, 9 => 90]]];
$tie = [0 => ['uids' => [4], 'keys' => [4 => 50]], 3 => ['uids' => [6], 'keys' => [6 => 50]]];
$odd = [0 => ['uids' => [1, 2], 'keys' => [1 => 10, 2 => 50]], 2 => ['uids' => [7], 'keys' => [7 => 30]]];
$check(synapse_inbox::merge($ms, 4, true) === [[0, 5], [2, 9], [0, 3], [2, 8]] && count(synapse_inbox::merge($ms, 10, true)) === 5
    && synapse_inbox::merge($asc, 3, false) === [[0, 1], [2, 8], [0, 3]] && synapse_inbox::merge($tie, 2, true) === [[0, 4], [3, 6]]
    && synapse_inbox::merge($odd, 3, true) === [[2, 7], [0, 1], [0, 2]] && synapse_inbox::merge([], 5, true) === [],
    'all inboxes: pages merge the inboxes by sort key, each inbox in its server\'s order, ties to the own inbox first');
$router3 = (string) file_get_contents(__DIR__ . '/../lib/synapse_router.php');
$check(substr_count($router3, '$this->sm_drop(); // the merged list sets (CE-001) may change') === 5
    && strpos($router3, "\$c['exists'] !== \$exists || \$c['next'] !== \$next") !== false && strpos($router3, '$c[\'t\'] < time() - synapse_inbox::SET_TTL') !== false
    && strpos($router3, 'return $this instanceof rcube_imap && self::sm_sortkey($field) !== null;') !== false
    && strpos($router3, "return (int) \$this->sm_order(max(1, (int) \$this->list_page) * \$this->page_size, \$field, \$order)['count'];") !== false
    && strpos($router3, '$all = $this->sm_page($page, $size, $field, $sort_order ?? $this->sort_order);') !== false
    && strpos($router3, '$res->set_ids(array_map(') !== false && strpos($router3, '$conn->fetchHeaderIndex($folder, $missing, $key, false, true, true)') !== false
    && synapse_inbox::SET_TTL === 60
    && strpos($router3, "\$text = !in_array(\$key, ['ARRIVAL', 'DATE', 'SIZE'], true);") !== false
    && preg_match('/if \(\$text\) \{\s*\$this->sm_text_keys\[\$a\]\[\$sort\] = \$keys;\s*\$c\[\'keys\'\] = \[\];\s*\} else \{\s*\$c\[\'keys\'\] = \$keys;\s*\}\s*\$_SESSION\[\'synapse_sets\'\]\[\$a\] = \$c;/', $router3) === 1,
    'all inboxes: count, page rows and next/previous come from the same cached sets (UIDs and numeric keys only, never subjects or addresses); new mail or any change here renews them; the demo keeps the plain merge');

// All inboxes: one moved, deleted, flagged or copied message keeps INBOX as the request folder (core would switch it)
$kept = static function ($action, array $post, array $get = []) {
    [$p0, $g0, $r0] = [$_POST, $_GET, $_REQUEST];
    [$_POST, $_GET] = [$post, $get];
    synapse_inbox::keep_list_folder($action);
    $out = $_POST['_uid'] ?? null;
    [$_POST, $_GET, $_REQUEST] = [$p0, $g0, $r0];

    return $out;
};
$check($kept('move', ['_uid' => '4-@sm#2:INBOX', '_mbox' => 'INBOX']) === ['4-@sm#2:INBOX'] && $kept('delete', ['_uid' => '7-INBOX', '_mbox' => 'INBOX']) === ['7-INBOX']
    && $kept('mark', ['_uid' => '12-@sm#3:INBOX', '_mbox' => 'INBOX']) === ['12-@sm#3:INBOX'] && $kept('copy', ['_uid' => '1-@sm#2:INBOX', '_mbox' => 'INBOX']) === ['1-@sm#2:INBOX']
    && $kept('move', ['_uid' => '4-@sm#2:INBOX', '_mbox' => '@sm#2:INBOX']) === '4-@sm#2:INBOX' && $kept('move', ['_uid' => '4', '_mbox' => 'INBOX']) === '4'
    && $kept('plugin.move2archive', ['_uid' => '6-@sm#2:INBOX', '_mbox' => 'INBOX']) === ['6-@sm#2:INBOX']
    && $kept('show', ['_uid' => '4-@sm#2:INBOX', '_mbox' => 'INBOX']) === '4-@sm#2:INBOX' && $kept('move', ['_uid' => '4-Archive', '_mbox' => 'INBOX']) === '4-Archive'
    && $kept('move', ['_uid' => ['4-@sm#2:INBOX', '5-INBOX'], '_mbox' => 'INBOX']) === ['4-@sm#2:INBOX', '5-INBOX']
    && $kept('move', ['_uid' => '4-@sm#2:INBOX', '_mbox' => 'INBOX'], ['_uid' => '4-@sm#2:INBOX']) === '4-@sm#2:INBOX'
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php'), "\$p->add_hook('message_read', [\$this, 'message_read']);\n                    self::keep_list_folder(\$rcmail->action);") !== false,
    'all inboxes: one message moved, deleted, flagged, copied or archived from the list keeps the count and fill-in rows of All inboxes');

// CE-004: one search across all inboxes. The result keeps each folder's UIDs in its server's sorted order under this
// storage's folder name, also after the session round trip; pages merge them by key like the list
require_once __DIR__ . '/../../../program/lib/Roundcube/rcube_result_index.php';
$sr = new rcube_result_multifolder(['INBOX', '@sm#2:INBOX', '@sm#3:Sent']);
$sr->add(new rcube_result_index('INBOX', '* SORT 3 1 7'));
$sr->add(new rcube_result_index('@sm#2:INBOX', '* SORT ' . implode(' ', (new rcube_result_index('INBOX', '* SORT 9 4'))->get())));
$sr->add(new rcube_result_index('@sm#3:Sent', '* SORT'));
$sr2 = unserialize(serialize($sr));
$per = [];
foreach ($sr2->sets as $set) {
    $per[$set->get_parameters('MAILBOX')] = array_map('intval', $set->get());
}
$check($sr->count() === 5 && $sr2->count() === 5 && $per === ['INBOX' => [3, 1, 7], '@sm#2:INBOX' => [9, 4], '@sm#3:Sent' => []]
    && synapse_inbox::merge(['INBOX' => ['uids' => [7, 1], 'keys' => [7 => 30, 1 => 10]], '@sm#2:INBOX' => ['uids' => [9, 4], 'keys' => [9 => 20, 4 => 5]]], 3, true)
        === [['INBOX', 7], ['@sm#2:INBOX', 9], ['INBOX', 1]],
    'search: each inbox\'s matches keep their folder and server order through the session, and pages merge them by sort key');
$router4 = (string) file_get_contents(__DIR__ . '/../lib/synapse_router.php');
$inbox4 = (string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php');
$labels4 = true;
foreach (['en_US', 'fa_IR', 'ar_SA'] as $lang4) {
    $labels = [];
    $messages = [];
    include __DIR__ . '/../localization/' . $lang4 . '.inc';
    $labels4 = $labels4 && !empty($messages['ib_search_failed']) && !empty($messages['ib_search_capped']) && strpos($messages['ib_search_capped'], '$n') !== false;
}
$check(strpos($router4, '$targets = $search && $search !== \'ALL\' ? $this->sm_search_targets($folder) : null;') !== false
    && strpos($router4, "\$found[\$name] = new rcube_result_index(\$name, '* SORT ' . implode(' ', \$r->get()));") !== false
    && strpos($router4, 'synapse_inbox::say_search($iid, \'ib_search_failed\');') !== false && strpos($router4, 'synapse_inbox::say_search($iid, \'ib_search_capped\');') !== false
    && strpos($router4, "if (\$got === null && synapse_inbox::is_skipped(\$iid)) {\n                synapse_inbox::say_skipped(\$iid);") !== false
    && strpos($router4, 'return $this->sm_search_page($page ?: $this->list_page, $size,') !== false
    && strpos($router4, 'return $this->search_set->count(); // the inboxes that answered the search (CE-004)') !== false
    && strpos($router4, 'if ($nav = $this->sm_search_nav($folder, $sort_field, $sort_order)) {') !== false
    && strpos($router4, "public function fetch_headers(\$folder, \$msgs, \$sort = true, \$force = false)\n    {\n        if (\$v = self::sm_parse(\$folder)) {") !== false
    && strpos($router4, "\$numeric = in_array(\$key, ['ARRIVAL', 'DATE', 'SIZE'], true);") !== false
    && strpos($router4, "if (\$numeric) {\n            \$_SESSION['synapse_search_keys'] = ['sig' => \$sig, 'keys' => \$cache];") !== false
    && synapse_inbox::SEARCH_FOLDERS === 20 && substr_count($inbox4, "!in_array(\$rcmail->action, ['list', 'search'], true)") === 2 && $labels4,
    'search: All inboxes searches every inbox (INBOX, subfolders or all folders, at most 20 each); a skipped, failed or capped inbox is named; count, pages and next/previous share one result; only UIDs and numeric keys stay in the session');

// review M-R1: in All inboxes the own folders are searched one by one too, with the same time as another inbox's; the
// folders searched in time count and the own mailbox is named
$check(strpos($router4, "if (\$out && synapse_inbox::over(\$t0, synapse_inbox::BUDGET / 2)) {\n                            break; // the time is used up: the folders searched so far count") !== false
    && strpos($router4, "if (count(\$own) < count(\$folders)) {\n                    synapse_inbox::say_search(0, 'ib_search_partial');") !== false,
    'M-R1: an All inboxes search of the own folders stops when its time is used up; the folders searched count and the own mailbox is named');

// CE-004 R1: a search over many folders of a slow inbox stops when the time for other inboxes is used up; the folders
// not searched or not sorted in time leave the result (its total still matches the rows) and the inbox is named
$partial4 = true;
foreach (['en_US', 'fa_IR', 'ar_SA'] as $lang4) {
    $messages = [];
    include __DIR__ . '/../localization/' . $lang4 . '.inc';
    $partial4 = $partial4 && !empty($messages['ib_search_partial']) && strpos($messages['ib_search_partial'], '$email') !== false;
}
$check(!synapse_inbox::over(microtime(true), 0) && synapse_inbox::over(microtime(true) - 100, 0) && synapse_inbox::over(microtime(true) - 100, 60) === (synapse_inbox::budget_left() - 40 <= 0)
    && strpos($router4, "if (\$out && synapse_inbox::over(\$t0, synapse_inbox::BUDGET / 2)) {\n                        break; // the time for other inboxes is used up") !== false
    && strpos($router4, "if (\$iid && \$missing && \$out && synapse_inbox::over(\$t0, synapse_inbox::BUDGET / 2)) {\n                            continue;") !== false
    && strpos($router4, "if (\$drop) {\n            \$this->sm_search_drop(\$drop);") !== false
    && strpos($router4, "\$_SESSION['search'] = \$this->get_search_set();\n        foreach (\$names as \$name) {") !== false
    && strpos($router4, '$result = new rcube_result_multifolder(array_keys($found));') !== false
    && strpos($router4, "\$scope = \$rcmail->action === 'search' ? rcube_utils::get_input_string('_scope', rcube_utils::INPUT_GET) : 'base';") !== false
    && strpos($router4, "synapse_inbox::say_search(0, 'ib_search_failed');") !== false && $partial4,
    'search: a slow inbox\'s folders are searched and sorted only within the time limit; what is left out leaves the total and is named; the scope also applies when the own INBOX has no subfolders');

// CE-013: search operators through Roundcube's own parser (hook mail_search_option, tools/roundcube-patches/)
require_once __DIR__ . '/../lib/synapse_search.php';
$now13 = new DateTimeImmutable('2026-03-15T12:00:00Z');
synapse_search::$attachment_criteria = 'OR HEADER Content-Type x KEYWORD $HasAttachment NOT KEYWORD $HasNoAttachment';
$op13 = static function ($o, $v) use ($now13) { return synapse_search::criteria($o, $v, $now13); };
$check($op13('after', '2026-01-31') === 'SINCE 31-Jan-2026' && $op13('on', '2026/1/5') === 'ON 5-Jan-2026' && $op13('until', '2026-01-31') === 'BEFORE 1-Feb-2026'
    && $op13('until', '2026-12-31') === 'BEFORE 1-Jan-2027' && $op13('after', '2026-02-30') === null && $op13('on', '31-01-2026') === null
    && $op13('older_than', '30d') === 'BEFORE 13-Feb-2026' && $op13('newer_than', '2w') === 'SINCE 1-Mar-2026' && $op13('newer_than', '1m') === 'SINCE 15-Feb-2026'
    && $op13('older_than', '1Y') === 'BEFORE 15-Mar-2025' && $op13('older_than', '0d') === null && $op13('older_than', '5x') === null
    && $op13('is', 'Starred') === 'FLAGGED' && $op13('is', 'unreplied') === 'UNANSWERED' && $op13('is', 'unread') === null
    && $op13('has', 'attachment') === '(OR HEADER Content-Type x KEYWORD $HasAttachment NOT KEYWORD $HasNoAttachment)'
    && $op13('has', 'noattachment') === 'NOT (OR HEADER Content-Type x KEYWORD $HasAttachment NOT KEYWORD $HasNoAttachment)'
    && $op13('in', 'inboxes') === 'ALL' && $op13('in', 'trash') === null && $op13('subject', 'x') === null && $op13('from', 'on:2026-01-01') === null,
    'search operators: after, on, until, older_than/newer_than (d, w, m, y), is:starred and friends, has:attachment and its opposite, in:; an invalid value is left to Roundcube (plain text)');
synapse_search::$attachment_criteria = null;
// review M-R4: sizes are a number with an optional K, M or G (and B) up to 4 GB; anything else is plain text (false)
$check($op13('larger', '2M') === 'LARGER 2097152' && $op13('smaller', '500k') === 'SMALLER 512000' && $op13('larger', '1.5MB') === 'LARGER 1572864'
    && $op13('larger', '300') === 'LARGER 300' && $op13('smaller', '4G') === false && $op13('larger', '3g') === 'LARGER 3221225472'
    && $op13('larger', '5gbps') === false && $op13('larger', '99999999999999MB') === false && $op13('smaller', '-5M') === false && $op13('larger', '') === false
    && $op13('larger', '5G') === false,
    'M-R4: larger: and smaller: take a size up to 4 GB (K, M, G); a typing mistake or a size too big is searched as plain text, never sent as a broken LARGER');
// a-R1: days IMAP servers refuse stay plain text; in: is read the way Roundcube splits the text
$check($op13('older_than', '9999y') === 'BEFORE 1-Jan-1970' && $op13('newer_than', '2500y') === 'SINCE 1-Jan-1970' && $op13('older_than', '9999w') === 'BEFORE 1-Jan-1970'
    && $op13('until', '9999-12-31') === null
    && $op13('until', '9999-12-30') === 'BEFORE 31-Dec-9999' && $op13('after', '1969-12-31') === null && $op13('on', '1970-01-01') === 'ON 1-Jan-1970'
    && synapse_search::scope_of('report in:all') === ['in' => 'all', 'q' => null] && synapse_search::scope_of('"see in:all" x') === null
    && synapse_search::scope_of('a -in:sub "b c"') === ['in' => 'sub', 'q' => 'a in:sub "b c"'] && synapse_search::scope_of('in:this in:inboxes') === ['in' => 'inboxes', 'q' => null]
    && synapse_search::scope_of('in:trash') === null,
    'search operators: absolute dates outside 1970 to 9999 stay plain text, relative ones stop at 1970 (never an invalid IMAP date); in: inside quotes is text, "-in:all" is read as in:all, the last in: wins');
// the same operators inside Roundcube's real parser (a child process with a stand-in rcmail): OR, "-", quotes
$app13 = realpath(__DIR__ . '/../../..');
$h13 = sys_get_temp_dir() . '/sm-search-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($h13, '<?php
$app = $argv[1];
require "$app/program/lib/Roundcube/bootstrap.php";
class rcmail { public $plugins; private static $i; public static function get_instance() { return self::$i ??= new self(); }
    public function __construct() { $this->plugins = new class { public function exec_hook($n, $a) { return $n === "mail_search_option" ? synapse_search::option_hook($a) : $a; } }; } }
require "$app/program/include/rcmail_action.php";
require "$app/program/actions/mail/index.php";
require "$app/program/actions/mail/search.php";
require "$app/plugins/synapse_core/lib/synapse_search.php";
foreach (array_slice($argv, 2) as $q) { echo rcmail_action_mail_search::search_input($q, "subject", "ALL"), "\n"; }
');
$q13 = ['on:2026-01-31 OR until:2026-01-01', '-has:attachment from:anna', '"older_than:30d"', 'after:2026-02-30', 'subject:"hello world" -is:starred in:all',
    'older_than:1y is:unread', 'larger:2M report -"draft copy"', 'larger:5gbps report', 'smaller:99999999999999MB'];
$out13 = explode("\n", rtrim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($h13) . ' ' . escapeshellarg($app13) . ' ' . implode(' ', array_map('escapeshellarg', $q13)) . ' 2>&1')));
unlink($h13);
$att13 = '(OR OR OR OR HEADER Content-Type application/ HEADER Content-Type multipart/mixed HEADER Content-Type multipart/signed HEADER Content-Type multipart/report KEYWORD $HasAttachment NOT KEYWORD $HasNoAttachment)';
$check(count($out13) === 9 && $out13[7] === 'HEADER SUBJECT larger:5gbps HEADER SUBJECT report' && $out13[8] === 'HEADER SUBJECT smaller:99999999999999MB'
    && $out13[0] === 'OR ON 31-Jan-2026 BEFORE 2-Jan-2026' && $out13[1] === "NOT $att13 HEADER FROM anna"
    && $out13[2] === 'HEADER SUBJECT older_than:30d' && $out13[3] === 'HEADER SUBJECT after:2026-02-30' && $out13[4] === 'HEADER SUBJECT "hello world" NOT FLAGGED ALL'
    && preg_match('/^BEFORE \d{1,2}-[A-Z][a-z]{2}-\d{4} UNSEEN$/', $out13[5]) && $out13[6] === 'LARGER 2097152 HEADER SUBJECT report NOT HEADER SUBJECT "draft copy"',
    'search operators inside Roundcube\'s parser: OR joins two dates, "-has:attachment" negates the whole test, quotes, invalid dates and invalid sizes (M-R4) stay plain text');
// the hook in Roundcube's search.php (a Roundcube upgrade overwrites it: re-apply the patch) and upstream's older_than fix
$core13 = (string) file_get_contents(__DIR__ . '/../../../program/actions/mail/search.php');
$patch13 = (string) file_get_contents(__DIR__ . '/../../../../tools/roundcube-patches/mail-search-option-hook.patch');
$hook13 = "\$plugin = rcmail::get_instance()->plugins->exec_hook('mail_search_option', ['option' => strtolower(\$option), 'value' => \$value, 'result' => null]);";
$check(strpos($core13, $hook13) !== false && strpos($patch13, '+        ' . $hook13) !== false
    && strpos($core13, "if ((\$plugin['result'] ?? null) === false) {\n            return null;") !== false && strpos($patch13, "+        if ((\$plugin['result'] ?? null) === false) {") !== false
    && strpos($core13, "preg_match('/^(-?[a-zA-Z_-]+):(.*)\$/', \$part, \$matches)") !== false
    && strpos($core13, "\$option = \$option == 'older_than' ? 'before' : 'since';") !== false
    && strpos((string) file_get_contents(__DIR__ . '/../synapse_core.php'), "\$this->add_hook('mail_search_option', ['synapse_search', 'option_hook']);") !== false,
    'search operators: the mail_search_option hook is in Roundcube\'s search.php (after a Roundcube upgrade: git apply tools/roundcube-patches/mail-search-option-hook.patch)');

// CE-013b: the search panel. The bar text is the query; the panel reads its tokens and writes them back
// (skins/synapse/search-tokens.js, run here with Node when it is installed)
$skin13 = __DIR__ . '/../../../skins/synapse';
$node13 = trim((string) shell_exec('command -v node 2>/dev/null'));
if ($node13 === '') {
    echo "ok   search panel: round trip not run here (Node is not installed); CI runs it\n";
} else {
    $js13 = sys_get_temp_dir() . '/sm-panel-' . bin2hex(random_bytes(4)) . '.js';
    file_put_contents($js13, 'var fs = require("fs"), m = { exports: {} }; new Function("module", fs.readFileSync(process.argv[2], "utf8"))(m); var S = m.exports;
var cases = ["report from:anna has:attachment newer_than:7d in:all", "from:\"Anna Smith\" subject:invoice text:budget text:q4 -text:draft",
  "on:2026-11-27 is:unread larger:5MB", "from:a OR from:b x", "after:2026-10-30 until:2026-11-02 is:flagged smaller:100KB",
  "cc:bob -from:spam older_than:1y in:inboxes \"exact phrase\"", "newer_than:3d subject:a subject:b", "newer_than:7d newer_than:30d x"];
var out = cases.map(function (c) { var r = S.read(c), w = S.write(r.fields, r.rest), r2 = S.read(w); return [w, S.write(r2.fields, r2.rest) === w]; });
var f = S.read("x from:anna").fields, e = S.empty(); e.date = "between"; e.after = "2026-11-05"; e.until = "2026-11-01";
var e2 = S.empty(); e2.sizeop = "larger"; e2.size = "abc";
console.log(JSON.stringify({ out: out, from: f.from, order: S.invalid(e), size: S.invalid(e2), ok: S.invalid(S.empty()), split: S.split("a \"b c\"  d") }));');
    $r13 = json_decode((string) shell_exec(escapeshellarg($node13) . ' ' . escapeshellarg($js13) . ' ' . escapeshellarg($skin13 . '/search-tokens.js') . ' 2>&1'), true);
    unlink($js13);
    $w13 = array_column((array) ($r13['out'] ?? []), 0);
    $check(is_array($r13) && !in_array(false, array_column($r13['out'], 1), true)
        && $w13[0] === 'report from:anna newer_than:7d has:attachment in:all' && $w13[1] === 'from:"Anna Smith" subject:invoice text:budget text:q4 -text:draft'
        && $w13[3] === 'from:a OR from:b x' && $w13[5] === 'cc:bob -from:spam "exact phrase" older_than:1y in:inboxes' && $w13[6] === 'newer_than:3d subject:a subject:b'
        && $r13['from'] === 'anna' && $r13['order']['label'] === 'search_date_order' && $r13['size']['field'] === 'size' && $r13['ok'] === null && $r13['split'] === ['a', '"b c"', 'd'],
        'search panel: the panel reads the bar and writes it back unchanged (OR, repeated fields and unknown words stay as typed); "to" before "from" and a size that is not a number are refused');
}
$tpl13 = (string) file_get_contents($skin13 . '/templates/mail.html');
$ui13 = (string) file_get_contents($skin13 . '/ui.js');
$labels = [];
$messages = [];
include __DIR__ . '/../localization/en_US.inc';
$keys13 = ['sp_words', 'sp_body', 'sp_not', 'sp_date_between', 'sp_attach', 'sp_scope_inboxes', 'sp_scope_all_note', 'sp_more', 'sp_clear'];
$lang13 = true;
foreach (['fa_IR', 'ar_SA'] as $l) {
    $labels = [];
    $messages = [];
    include __DIR__ . '/../localization/' . $l . '.inc';
    foreach (array_merge($keys13, ['search_date_order']) as $k) {
        $lang13 = $lang13 && (!empty($labels[$k]) || !empty($messages[$k]));
    }
}
$check(strpos($tpl13, '<form id="searchPanelForm" novalidate>') !== false && strpos($tpl13, '<input type="date" id="sp_after"') !== false && strpos($tpl13, 'id="sp_error" role="alert"') !== false
    && strpos($tpl13, 's_interval') === false && strpos((string) file_get_contents($skin13 . '/templates/includes/footer.html'), '<script src="/search-tokens.js"></script>') !== false
    && strpos((string) file_get_contents($skin13 . '/templates/includes/header.html'), 'aria-haspopup="dialog" aria-expanded="false" aria-controls="searchMenu"') !== false
    && strpos($ui13, "bar.value = S.write(f, kept);") !== false && strpos($ui13, "if (rc.env.task == 'mail') rc.env.search_scope = 'base';") !== false
    && strpos((string) file_get_contents($skin13 . '/styles.css'), '.search-command kbd, .search-filter { display: none; }') === false && $lang13
    && synapse_search::without_bins(['INBOX', 'Trash', 'Trash/Old', 'Trashy', 'Junk', 'INBOX.Junk', 'Sent'], ['Trash', 'Junk', null]) === ['INBOX', 'Trashy', 'INBOX.Junk', 'Sent']
    && strpos((string) file_get_contents(__DIR__ . '/../synapse_core.php'), "\$this->add_hook('imap_search_before', ['synapse_search', 'search_before']);") !== false,
    'search panel: in both designs from one template and script, on phones too; labels in en, fa and ar; "All folders" leaves out Trash and Junk and their subfolders');
// b-R1: on phones the sheet scrolls under a fixed Search/Clear row, sits above notices, and starts on its title;
// every skin stylesheet has balanced braces (one stray "}" silently drops the rule after it)
$css13 = [];
foreach (['styles.css', 'synapse.css', 'lumen.css', 'login.css'] as $f13) {
    $src13 = preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($skin13 . '/' . $f13));
    $depth13 = 0;
    $low13 = 0;
    foreach (str_split($src13) as $c13) {
        $depth13 += ($c13 === '{') - ($c13 === '}');
        $low13 = min($low13, $depth13);
    }
    $css13[$f13] = [$depth13, $low13];
}
$syn13 = (string) file_get_contents($skin13 . '/synapse.css');
$check($css13 === ['styles.css' => [0, 0], 'synapse.css' => [0, 0], 'lumen.css' => [0, 0], 'login.css' => [0, 0]]
    && strpos($syn13, '.search-panel .popover-actions { position: sticky; bottom: 0;') !== false && strpos($syn13, '.theme-popover.search-panel.open { transform: none; z-index: 150; }') !== false
    && strpos($syn13, '.search-panel #searchPanelForm { flex: 1 1 auto; min-height: 0; overflow-y: auto;') !== false
    && strpos($tpl13, '<span id="searchPanelTitle" tabindex="-1">') !== false && strpos($ui13, "(narrow() ? byId('searchPanelTitle') : el('from')).focus();") !== false,
    'search panel on phones: the fields scroll, Search and Clear stay at the bottom above notices, focus starts on the title; skin stylesheets have balanced braces');

// CE-013c: chips, suggestions, recent searches, the open tab kept for text searches, status line
if ($node13 !== '') {
    $js13c = sys_get_temp_dir() . '/sm-assist-' . bin2hex(random_bytes(4)) . '.js';
    file_put_contents($js13c, 'var fs = require("fs"), m = { exports: {} }; new Function("module", fs.readFileSync(process.argv[2], "utf8"))(m); var S = m.exports;
console.log(JSON.stringify({ ops: S.operators("report from:\"Anna S\" -text:x has:attachment").map(function (o) { return [o.i, o.op, o.neg, o.value]; }),
  rm: [S.remove("from:x OR to:y", 2), S.remove("from:x OR to:y", 0), S.remove("a from:x OR to:y OR c", 3), S.remove("from:a b", 0)],
  cur: [S.current("report fr"), S.current("report "), S.current("subject:\"hello wo")],
  rep: [S.replaceCurrent("report fr", "from:"), S.replaceCurrent("report ", "has:attachment"), S.replaceCurrent("", "is:unread")],
  hints: [S.hints("report ha"), S.hints("a"), S.hints("from:anna"), S.hints("is:").length] }));');
    $r13c = json_decode((string) shell_exec(escapeshellarg($node13) . ' ' . escapeshellarg($js13c) . ' ' . escapeshellarg($skin13 . '/search-tokens.js') . ' 2>&1'), true);
    unlink($js13c);
    $check(is_array($r13c) && $r13c['ops'] === [[1, 'from', false, 'Anna S'], [2, 'text', true, 'x'], [3, 'has', false, 'attachment']]
        && $r13c['rm'] === ['from:x', 'to:y', 'a from:x OR c', 'b'] && $r13c['cur'] === ['fr', '', '']
        && $r13c['rep'] === ['report from:', 'report has:attachment ', 'is:unread '] && $r13c['hints'] === [['has:attachment', 'has:noattachment'], [], [], 5],
        'search chips: each operator is a chip, removing one takes the OR that joined it; suggestions complete the word being typed');
} else {
    echo "ok   search chips: token helpers not run here (Node is not installed); CI runs them\n";
}
$hdr13 = (string) file_get_contents($skin13 . '/templates/includes/header.html');
$tpl13 = (string) file_get_contents($skin13 . '/templates/mail.html');
$ui13 = (string) file_get_contents($skin13 . '/ui.js');
$core13 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$labels = [];
$messages = [];
include __DIR__ . '/../localization/ar_SA.inc';
$ar13 = !empty($labels['ss_clear_recent']) && !empty($labels['ch_from']) && strpos($labels['ss_found'], '$n') !== false;
$check(synapse_search::recent_add(['b', 'A', 'c'], 'a') === ['a', 'b', 'c'] && count(synapse_search::recent_add(array_map('strval', range(1, 20)), 'x')) === synapse_search::RECENT && synapse_search::recent_add([3, null, 'z'], 'q') === ['q', 'z']
    && synapse_search::recent_add([], 'q') === ['q'] && synapse_search::RECENT === 10
    && strpos($core13, "synapse_search::recent_start();") !== false && strpos($core13, "\$this->register_action('plugin.synapse-search-recent', ['synapse_search', 'action_recent']);") !== false
    && strpos($hdr13, 'id="searchSuggest" role="listbox"') !== false && strpos($hdr13, 'id="searchStatus" role="status"') !== false
    && strpos($tpl13, 'id="searchChips" role="group"') !== false && strpos($tpl13, '<span class="sx-native" hidden><select id="searchFilter"') !== false
    && strpos($ui13, "rc.gui_objects.search_filter = filter;") !== false && strpos($ui13, "bar.setAttribute('role', 'combobox');") !== false
    && strpos($ui13, "doc.body.appendChild(box);") !== false && strpos($ui13, "rc.addEventListener('responseaftersearch'") !== false
    && strpos((string) file_get_contents($skin13 . '/synapse.css'), '.inbox-panel:has(> .inbox-notes > :not([hidden])) { grid-template-rows: auto 48px 67px 26px minmax(0, 1fr); }') !== false
    && strpos((string) file_get_contents($skin13 . '/lumen.css'), '.inbox-panel:not(.settings-list-panel):has(> .inbox-notes > :not([hidden]))') !== false && $ar13,
    'search bar: recent searches (10, newest first, no repeats) kept in the preferences with a clear action; suggestions are a combobox; the open tab goes with text searches; results are announced');

// CE-013d: cost guards. A message-text search outside this folder or in a big folder gets a notice (not when the
// server says SEARCH=FUZZY); Roundcube's 60-second slices of a search of several folders can be stopped
$search13 = (string) file_get_contents(__DIR__ . '/../lib/synapse_search.php');
$labels = [];
$messages = [];
include __DIR__ . '/../localization/fa_IR.inc';
$fa13 = !empty($labels['search_slow']) && !empty($labels['ss_stop']) && !empty($labels['ss_stopped']);
$check(strpos($search13, "\$_SESSION['synapse_search_fuzzy'] = (bool) \$storage->get_capability('SEARCH=FUZZY');") !== false
    && strpos($search13, "\$rcmail->output->set_env('synapse_search_fuzzy', !empty(\$_SESSION['synapse_search_fuzzy']));") !== false
    && strpos($search13, "self::note_fuzzy(rcmail::get_instance()->storage);") !== false
    && strpos($core13, "\$this->add_hook('login_after', ['synapse_search', 'login_after']);") !== false
    && strpos($hdr13, 'id="searchStop"') !== false && strpos($tpl13, 'id="sp_slow" role="status" hidden') !== false
    && strpos($ui13, "if (rc.env.synapse_search_fuzzy || !String(text || '').trim()) return false;") !== false
    && strpos($ui13, "return scope == 'sub' || scope == 'all' || scope == 'inboxes' || all || folderTotal >= 5000;") !== false
    && strpos($ui13, "rc.continue_search = function (requestId) {") !== false && strpos($ui13, "clearTimeout(contTimer);") !== false
    && strpos($ui13, "rc.list_mailbox(rc.env.mailbox, 1);") !== false && $fa13,
    'search cost: a message-text search across folders or in a big folder is flagged (not with a text index); a long search of several folders can be stopped and shows what was found');
// d-R1: ui.js replaces Roundcube's rcmail.continue_search with a copy it can stop; the copy must match core's
$appjs13 = (string) file_get_contents(__DIR__ . '/../../../program/js/app.js');
$pin13 = "    this.continue_search = function (request_id) {\n        var lock = this.set_busy(true, 'stillsearching');\n\n        setTimeout(function () {\n"
    . "            var url = ref.search_params();\n            url._continue = request_id;\n"
    . "            ref.env.qsearch = { lock: lock, request: ref.http_request('search', url, lock) };\n        }, 100);\n    };\n";
$ui13 = (string) file_get_contents($skin13 . '/ui.js');
$check(strpos($appjs13, $pin13) !== false
    && strpos($ui13, "var lock = contLock = rc.set_busy(true, 'stillsearching');") !== false && strpos($ui13, "rc.set_busy(false, null, contLock);") !== false
    && strpos($ui13, "if (empty) empty.hidden = !!(rc.message_list && rc.message_list.rowcount) || searchBusy;") !== false
    && strpos((string) file_get_contents($skin13 . '/templates/mail.html'), 'id="searchingState" hidden') !== false,
    'search Stop: Roundcube\'s continue_search is still the code ui.js copies (a Roundcube upgrade that changes it fails here); an early Stop releases its busy lock; the list says Searching while slices continue');

// review M-R3: a search is kept as recent only when it is the page's own AJAX request with this session's token
$search_m3 = (string) file_get_contents(__DIR__ . '/../lib/synapse_search.php');
$check(strpos($search_m3, "\$own = !empty(\$rcmail->output) && !empty(\$rcmail->output->ajax_call) && \$rcmail->check_request(rcube_utils::INPUT_GET);") !== false
    && strpos($search_m3, "if (\$rcmail->action === 'search' && !isset(\$_GET['_continue']) && \$own) {") !== false,
    'M-R3: a search from a link of another site is not kept as a recent search (AJAX and request token checked first)');

// review M-R8: another inbox's folder other than INBOX shows its address and folder name in the row, never the internal
// name; _q[]= is no PHP warning; a valid VIP address past the limit is "the list is full", not "not valid"
$ui_m8 = (string) file_get_contents($skin13 . '/ui.js');
$vip_m8 = (string) file_get_contents(__DIR__ . '/../lib/synapse_vip.php');
$check(strpos($ui_m8, "inbox = ibNames[message.mbox] || (ibm ? ibNames['@sm#' + ibm[1] + ':INBOX'] : '')") !== false
    && strpos($ui_m8, "esc(ibFolder ? inbox + ' · ' + ibFolder : inbox)") !== false && strpos($ui_m8, ".replace(/^@sm#\\d+:/, '')") !== false
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_search.php'), "self::scope_of(is_string(\$q) ? \$q : '')") !== false
    && strpos($vip_m8, "\$over++; // a valid address past MAX") !== false && strpos($vip_m8, "'synapse_core.vip_full', 'vars' => ['max' => self::MAX]") !== false,
    'M-R8: a hit in another inbox\'s folder shows its address and folder name, not "@sm#..."; an array _q is ignored; a valid VIP address past the limit says the list is full');

// the Inbox refresh (the owner's request for 3.7.0): core's "refreshing" and "checkingmail" busy messages show a
// corner spinner and a polite status instead of a toast; the lock id ends it; every other busy message stays a toast
$ui_rf = (string) file_get_contents($skin13 . '/ui.js');
$css_rf = (string) file_get_contents($skin13 . '/synapse.css');
$foot_rf = (string) file_get_contents($skin13 . '/templates/includes/footer.html');
$check(strpos($foot_rf, '<div class="refresh-indicator" id="refreshIndicator" aria-hidden="true"><i></i></div>') !== false
    && strpos($foot_rf, '<span class="voice" id="refreshStatus" role="status"></span>') !== false
    && strpos($ui_rf, "if (a && (message == 'refreshing' || message == 'checkingmail')) {") !== false
    && strpos($ui_rf, "if (!a && id && open[id]) {") !== false && strpos($ui_rf, "return coreBusy.apply(rc, arguments);") !== false
    && strpos($ui_rf, "if (status) status.textContent = on ? t('autocheck') : '';") !== false && strpos($ui_rf, '    initRefreshIndicator();') !== false
    && preg_match('/\.refresh-indicator \{ position: fixed; z-index: 86; left: 8px; bottom: 10px; [^}]*pointer-events: none;/', $css_rf) === 1
    && strpos($css_rf, '@media (prefers-reduced-motion: reduce) { .refresh-indicator i {') !== false
    && strpos($css_rf, '.sm-refreshing #refreshButton svg { animation: sm-refresh-spin') !== false,
    'refresh: the automatic check and the refresh button show a small corner spinner (phones: the refresh button turns) and a polite status, not a toast; errors and other busy messages stay toasts');

// review M-R2: core shows messages as HTML, so names and addresses in them are escaped, in the page and on the server
$ui_m2 = (string) file_get_contents($skin13 . '/ui.js');
$vip_m2 = (string) file_get_contents(__DIR__ . '/../lib/synapse_vip.php');
$ib_m2 = (string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php');
$check(strpos($ui_m2, "t('saved_added', { name: esc(name) })") !== false && strpos($ui_m2, "t('saved_deleted', { name: esc(s.name) })") !== false
    && strpos($ui_m2, "t(on ? 'vip_added' : 'vip_removed', { email: esc(addr) })") !== false
    && strpos($vip_m2, "'vars' => ['list' => rcube::Q(implode(', ', array_slice(\$bad, 0, 5)))]") !== false
    && substr_count($ib_m2, "'email' => rcube::Q(rcube_utils::idn_to_utf8(") === 3 && substr_count($ib_m2, '->show_message(') === 3,
    'M-R2: a saved search name, a VIP address and an inbox address in a message are escaped before core shows it as HTML');

// CE-005: views under the folders (All unread, All flagged): searches of every folder and, in All inboxes, every inbox
$side5 = (string) file_get_contents($skin13 . '/templates/includes/mail-sidebar.html');
$ui5 = (string) file_get_contents($skin13 . '/ui.js');
$lang5 = true;
foreach (['en_US', 'fa_IR', 'ar_SA'] as $l5) {
    $labels = [];
    $messages = [];
    include __DIR__ . '/../localization/' . $l5 . '.inc';
    $lang5 = $lang5 && !empty($labels['view_unread']) && !empty($labels['view_flagged']) && !empty($labels['views_caps']);
}
$check(strpos($side5, 'id="viewNav"') !== false && strpos($side5, 'data-view="unread"') !== false && strpos($side5, 'data-view="flagged"') !== false
    && strpos($side5, '_synapse_view=flagged') !== false
    && strpos($ui5, "var VIEWS = { unread: 'is:unread in:all', flagged: 'is:flagged in:all',") !== false
    && strpos($ui5, "var openedWith = location.search;") !== false && strpos($ui5, "rc.addEventListener('responseafterlist', once);") !== false
    && strpos($ui5, "bar.value = ''; bar.dispatchEvent(new Event('input')); rc.reset_qsearch(); mark();") !== false
    && strpos((string) file_get_contents($skin13 . '/synapse.css'), '.view-active :is(#mailboxlist, .rc-tree) li.selected > a {') !== false && $lang5,
    'views: All unread and All flagged under the folders run their search across all folders and inboxes, show as chips, and give way when a folder is chosen');

// CE-006: attachments and VIP views; VIP senders in their own table (schema 6), is:vip as an OR chain of FROM tests
require_once __DIR__ . '/../lib/synapse_vip.php';
require_once __DIR__ . '/../../../program/lib/Roundcube/rcube_imap_generic.php';
require_once __DIR__ . '/../lib/synapse_schema.php';
$e6 = static function ($v) { return rcube_imap_generic::escape($v); };
synapse_vip::$test_list = ['files@test.local', 'b@x.org'];
$vip6 = synapse_search::criteria('is', 'vip');
synapse_vip::$test_list = [];
$none6 = synapse_search::criteria('is', 'VIP');
synapse_vip::$test_list = null;
$core6 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$side6 = (string) file_get_contents($skin13 . '/templates/includes/mail-sidebar.html');
$check(synapse_vip::clean(' <Anna@Example.ORG> ') === 'anna@example.org' && synapse_vip::clean('not an address') === null && synapse_vip::clean('a@b') !== 'x'
    && synapse_vip::criteria([]) === 'NOT ALL' && synapse_vip::criteria(['bad']) === 'NOT ALL'
    && synapse_vip::criteria(['A@x.org', 'bad', 'c@y.com']) === '(OR FROM ' . $e6('a@x.org') . ' FROM ' . $e6('c@y.com') . ')'
    && synapse_vip::criteria(['a@x.org', 'b@x.org', 'c@x.org']) === '(OR FROM ' . $e6('a@x.org') . ' OR FROM ' . $e6('b@x.org') . ' FROM ' . $e6('c@x.org') . ')'
    && $vip6 === '(OR FROM ' . $e6('files@test.local') . ' FROM ' . $e6('b@x.org') . ')' && $none6 === 'NOT ALL' && synapse_vip::MAX === 200
    && synapse_schema::LATEST >= 6 && isset(synapse_schema::TABLES['synapse_vip'])
    && strpos(synapse_schema::TABLES['synapse_vip'], 'REFERENCES `users` (`user_id`) ON DELETE CASCADE') !== false && strpos(synapse_schema::TABLES['synapse_vip'], 'PRIMARY KEY (`user_id`, `email`)') !== false
    && strpos($core6, "\$this->add_hook('preferences_list', ['synapse_vip', 'preferences_list']);") !== false && strpos($core6, "\$this->register_action('plugin.synapse-vip', ['synapse_vip', 'action_set']);") !== false
    && strpos($side6, 'data-view="attach"') !== false && strpos($side6, 'data-view="vip"') !== false
    && strpos((string) file_get_contents($skin13 . '/templates/includes/reader-body.html'), 'id="readerVip" aria-pressed="false" hidden') !== false
    && strpos((string) file_get_contents($skin13 . '/ui.js'), "attach: 'has:attachment in:all', vip: 'is:vip in:all' };") !== false
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_vip.php'), "class_exists('rcube', false) ? rcube_utils::check_email(\$email, false)") !== false
    && !in_array('synapse_vip', synapse_backup::SKIP_TABLES, true),
    'VIP senders: own table (schema 6, removed with the user); is:vip is one bracketed OR chain of escaped FROM tests, and no VIP matches nothing; views With attachments and VIP; the crown in the reader');

// saved searches (CE-007): Roundcube's searches table, their own type, only this user's rows
require_once __DIR__ . '/../lib/synapse_saved.php';
$f7 = sys_get_temp_dir() . '/smtest7-' . bin2hex(random_bytes(4)) . '.db';
$pdo7 = new PDO('sqlite:' . $f7);
$pdo7->exec((string) preg_replace('/^.*?(CREATE TABLE searches .*?;).*$/s', '$1', (string) file_get_contents(__DIR__ . '/../../../SQL/sqlite.initial.sql')));
$pdo7->exec('CREATE UNIQUE INDEX ix_searches_user_type_name ON searches (user_id, type, name)');
// the few rcube_db calls synapse_saved makes, on PDO (rcube_db itself needs a running Roundcube)
synapse_saved::$test_db = new class ($pdo7) {
    private $pdo;
    private $last;
    public function __construct($pdo) { $this->pdo = $pdo; }
    public function table_name($t, $q = false) { return $q ? '`' . $t . '`' : $t; }
    public function query($sql, ...$args) { $st = $this->pdo->prepare($sql); $st->execute($args); return $this->last = $st; }
    public function fetch_assoc($st) { return $st->fetch(PDO::FETCH_ASSOC); }
    public function affected_rows($st = null) { return ($st ?: $this->last)->rowCount(); }
    public function insert_id($t = null) { return $this->pdo->lastInsertId(); }
};
$pdo7->exec("INSERT INTO searches (user_id, type, name, data) VALUES (1, 1, 'Book search', 'a:0:{}'), (1, 20, 'Broken', 'not serialized'), (1, 20, 'Object', '" . serialize(['q' => new ArrayObject([])]) . "')");
[$a7] = synapse_saved::add(1, '  Bank   bills ', 'from:bank is:unread', 'INBOX');
[$b7] = synapse_saved::add(1, 'alpha', 'has:attachment in:all', "Work/Projects");
[, $dup7] = synapse_saved::add(1, 'BANK BILLS', 'x', 'INBOX');
[$o7] = synapse_saved::add(2, 'Bank bills', 'to:me', 'INBOX');
[, $e7] = synapse_saved::add(1, " \t ", 'x', 'INBOX');
[, $q7] = synapse_saved::add(1, 'Long', str_repeat('a', 501), 'INBOX');
[$c7] = synapse_saved::add(1, 'Ctl', "from:a\nto:b", "bad\x01box");
$list7 = synapse_saved::all(1);
$names7 = array_column($list7, 'name');
$ren7 = [synapse_saved::rename(1, $a7, 'Alpha'), synapse_saved::rename(1, $a7, 'Bills'), synapse_saved::rename(2, $a7, 'Stolen'), synapse_saved::rename(1, $a7, '')];
$del7 = [synapse_saved::delete(2, $b7), synapse_saved::delete(1, $b7), synapse_saved::delete(1, $b7)];
$book7 = (int) $pdo7->query("SELECT COUNT(*) FROM searches WHERE type = 1")->fetchColumn();
$full7 = true;
for ($i = 0; $i < synapse_saved::MAX; $i++) {
    synapse_saved::add(3, 'S' . $i, 'is:flagged', 'INBOX');
}
[, $full7] = synapse_saved::add(3, 'One more', 'is:flagged', 'INBOX');
$names7b = array_column(synapse_saved::all(1), 'name');
$ui7 = (string) file_get_contents($skin13 . '/ui.js');
$check($a7 > 0 && $b7 > 0 && $o7 > 0 && $dup7 === 'exists' && $e7 === 'name' && $q7 === 'query'
    && $names7 === ['alpha', 'Bank bills', 'Ctl'] && $list7[1]['q'] === 'from:bank is:unread' && $list7[0]['mbox'] === 'Work/Projects'
    && $list7[2]['q'] === 'from:a to:b' && $list7[2]['mbox'] === 'INBOX'
    && $ren7 === ['exists', '', 'missing', 'name'] && $del7 === [false, true, false] && $book7 === 1
    && $names7b === ['Bills', 'Ctl'] && $full7 === 'full' && count(synapse_saved::all(3)) === synapse_saved::MAX
    && synapse_saved::clean_name(str_repeat('é', 80)) === str_repeat('é', 64) && synapse_saved::TYPE !== 1 && synapse_saved::TYPE !== 2
    && strpos($core6, "\$this->register_action('plugin.synapse-saved', ['synapse_saved', 'action']);") !== false
    && strpos($side6, 'id="savedNav"') !== false && strpos((string) file_get_contents($skin13 . '/templates/mail.html'), 'id="sp_save"') !== false
    && strpos($ui7, "api('saved', data, rc.env.request_token)") !== false && strpos($ui7, "rc.command('list', s.mbox);") !== false,
    'saved searches: add, rename and delete only this user\'s own rows of their own type (address book searches untouched); names unique in any case; at most MAX; bad rows skipped');
// review M-R6: the database's own name rule (MySQL: "Résumé" and "resume" are one name) answers "exists", not "failed";
// a rename the database did not do is not reported as done. SQLite with an accent-blind unique index stands in for
// MySQL's collation, behind a wrapper that answers like rcube_db (false and an error message, no exception).
$f7m = sys_get_temp_dir() . '/smtest7m-' . bin2hex(random_bytes(4)) . '.db';
$pdo7m = new PDO('sqlite:' . $f7m);
$pdo7m->sqliteCreateCollation('ACCENTS', static function ($a, $b) {
    $fold = static function ($s) { return strtolower(strtr($s, ['é' => 'e', 'É' => 'e', 'è' => 'e', 'ü' => 'u', 'Ü' => 'u'])); };

    return strcmp($fold($a), $fold($b));
});
$pdo7m->exec((string) preg_replace('/^.*?(CREATE TABLE searches .*?;).*$/s', '$1', (string) file_get_contents(__DIR__ . '/../../../SQL/sqlite.initial.sql')));
$pdo7m->exec('CREATE UNIQUE INDEX ix_m6 ON searches (user_id, type, name COLLATE ACCENTS)');
$pdo7m->exec("CREATE TRIGGER tr_m6 BEFORE UPDATE ON searches WHEN NEW.name = 'Frozen' BEGIN SELECT RAISE(IGNORE); END");
synapse_saved::$test_db = new class ($pdo7m) {
    private $pdo;
    private $last;
    private $err = null;
    public function __construct($pdo) { $this->pdo = $pdo; }
    public function table_name($t, $q = false) { return $q ? '`' . $t . '`' : $t; }
    public function query($sql, ...$args)
    {
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute($args);
            $this->err = null;

            return $this->last = $st;
        } catch (PDOException $e) {
            $this->err = $e->getMessage();

            return false;
        }
    }
    public function is_error($res = null) { return $res === false ? $this->err : null; }
    public function fetch_assoc($st) { return $st->fetch(PDO::FETCH_ASSOC); }
    public function affected_rows($st = null) { return ($st ?: $this->last)->rowCount(); }
    public function insert_id($t = null) { return $this->pdo->lastInsertId(); }
};
[$m6a] = synapse_saved::add(1, 'Résumé', 'subject:cv', 'INBOX');
[, $m6dup] = synapse_saved::add(1, 'resume', 'subject:cv', 'INBOX');
[$m6b] = synapse_saved::add(1, 'Other', 'subject:x', 'INBOX');
$m6ren = [synapse_saved::rename(1, $m6b, 'RESUME'), synapse_saved::rename(1, $m6b, 'Frozen'), synapse_saved::rename(1, $m6a, 'Résumé'), synapse_saved::rename(1, $m6b, 'Plans')];
$m6names = array_column(synapse_saved::all(1), 'name');
synapse_saved::$test_db = null;
$pdo7m = null;
@unlink($f7m);
$check($m6a > 0 && $m6b > 0 && $m6dup === 'exists' && $m6ren === ['exists', 'failed', '', ''] && $m6names === ['Plans', 'Résumé'],
    'M-R6: a name the database itself takes as taken (MySQL\'s collation) answers "exists"; a rename the database did not do answers "failed"; renaming to the same name is fine');
synapse_saved::$test_db = null;
$pdo7 = null;
@unlink($f7);

// automatic contacts (CE-014): only Roundcube's collection check after a send is changed
require_once __DIR__ . '/../../../program/lib/Roundcube/rcube_addressbook.php';
require_once __DIR__ . '/../lib/synapse_contacts.php';
$own14 = ['Me@Example.org', 'sendas@xn--bcher-kva.example', 'other-inbox@test.local'];
$base14 = ['email' => 'Me@example.ORG', 'type' => 5, 'sources' => ['1', 4]];
$own_hit = synapse_contacts::check($base14, true, true, $own14, ['0', '1', '2', 'carddav']);
$idn_hit = synapse_contacts::check(['email' => 'SendAs@bücher.example'] + $base14, true, true, $own14, []);
$other14 = synapse_contacts::check(['email' => 'anna@x.org'] + $base14, true, true, $own14, ['0', '1', '2', 'carddav']);
$images14 = synapse_contacts::check(['type' => 2 | 1 | 8] + $base14, true, false, $own14, ['0']);
$addc14 = synapse_contacts::check(['type' => 4] + $base14, true, false, $own14, ['0']);
$nosend14 = synapse_contacts::check($base14, false, false, $own14, ['0']);
$off14 = synapse_contacts::check(['email' => 'anna@x.org'] + $base14, true, false, $own14, ['0']);
$core14 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$send14 = (string) file_get_contents(__DIR__ . '/../../../program/include/rcmail_sendmail.php');
$check(!empty($own_hit['abort']) && $own_hit['result'] === true && !empty($idn_hit['abort'])
    && empty($other14['abort']) && $other14['sources'] === ['1', 4, '0', '2', 'carddav']
    && $images14 === ['type' => 11] + $base14 && $addc14 === ['type' => 4] + $base14 && $nosend14 === $base14
    && synapse_contacts::COLLECT_TYPE === (rcube_addressbook::TYPE_DEFAULT | rcube_addressbook::TYPE_RECIPIENT)
    && strpos($send14, '$type = rcube_addressbook::TYPE_DEFAULT | rcube_addressbook::TYPE_RECIPIENT;') !== false
    && !empty($off14['abort']) && $off14['result'] === true
    && synapse_contacts::book(true) === '1' && synapse_contacts::book(false) === '' && synapse_contacts::book('0') === '0'
    && synapse_contacts::shown('1', false) && synapse_contacts::shown('', false) && !synapse_contacts::shown('0', false) && synapse_contacts::shown('0', true)
    && synapse_contacts::norm('x') === ''
    && strpos($core14, "\$this->add_hook('preferences_save', ['synapse_contacts', 'preferences_save']);") !== false
    && strpos($core14, "\$this->add_hook('contact_exists', ['synapse_contacts', 'contact_exists']);") !== false
    && strpos($core14, "\$this->add_hook('message_sent', ['synapse_contacts', 'message_sent']);") !== false,
    'automatic contacts: after a send, nothing is collected when switched off, own addresses (identities, IDN in any form) never, and every writable book is checked; remote-image, receipt and add-contact checks are left alone');

// frontend weight (CE-009): the build step (tools/build-assets.php; only in a checkout, the package has no tools/)
$tool9 = __DIR__ . '/../../../../tools/build-assets.php';
if (is_file($tool9)) {
    require_once $tool9;
    $app9 = realpath(__DIR__ . '/../../..');
    $luc9 = (string) file_get_contents($app9 . '/skins/synapse/vendor/lucide.min.js');
    [$sub9, $kept9, $all9] = synapse_build_assets::lucide_subset($luc9, $app9);
    // names built at run time or in the editor bundle must be in the subset
    $need9 = ['eye-off', 'minimize-2', 'maximize-2', 'shield-alert', 'smartphone-nfc', 'circle-help', 'undo-2', 'pilcrow-left', 'align-justify', 'crown', 'ellipsis', 'trash-2', 'x'];
    $miss9 = array_filter($need9, static function ($n) use ($sub9) { return strpos($sub9, '"' . synapse_build_assets::pascal($n) . '":') === false; });
    $ui9 = (string) file_get_contents($app9 . '/skins/synapse/ui.js');
    $min9 = synapse_build_assets::js_min($ui9);
    $edge9 = "/*! keep */\nvar a = b / c / d, r = /[/\"']+/g; // x\nfunction f(s) { return /a b\\/c/.test(s) ? a + +b - -c : `t \${a + 1} u`; }\n/* gone */ x = (y) / 2\n++i\n";
    $edgeMin9 = synapse_build_assets::js_min($edge9);
    $twice9 = false;
    try {
        synapse_build_assets::lucide_subset($sub9, $app9);
    } catch (RuntimeException $e) {
        $twice9 = true;
    }
    // R1: risky cases, run in Node before and after (an independent check of the tokenizer), and cases that must stop
    $risk9 = 'var out = [];' . "\n"
        . 'var s = "http://x */ y", s2 = \'/* not */\', r1 = /\/\/|\/\*/g, r2 = /[/*]+/, r3 = /https?:\/\//;' . "\n"
        . 'var a = 10, b = 2, arr = [8];' . "\n"
        . 'out.push((a) / b / (b), arr[0] / 2 / 1, [6][0]/3);' . "\n"
        . 'function f(t) { return /x\/\//.test(t); }' . "\n"
        . 'out.push(f("x//"), f("x/"), "a//b/*c".replace(/\/\//, "-").split(/\*/).length, [1, 2].map(function (v) { return v / 2; }));' . "\n"
        . 'out.push(s, s2, r1.source, r2.test("*"), r3.test("https://q"), (/a/).test("a"));' . "\n"
        . 'var c = 3; out.push(`t ${c} u ${c + 1} // not a comment /* nor this */`); // trailing' . "\n"
        . '/* block */ var i = 1, j = i' . "\n" . '++i' . "\n"
        . 'out.push(i, j, a + +b, a - -b, a / /2/.source.length);' . "\n"
        . 'console.log(JSON.stringify(out));' . "\n";
    $riskMin9 = synapse_build_assets::js_min($risk9);
    $same9 = synapse_build_assets::js_texts($riskMin9) === synapse_build_assets::js_texts($risk9) && strpos($riskMin9, 'block') === false && strpos($riskMin9, 'trailing') === false;
    $stop9 = 0;
    foreach (["var s = 'open;\n", 'var r = /a' . "\n" . 'b/;', 'var t = `a ${`b`} c`;', 'var x = 1 \\ 2;', '/* open'] as $bad9) {
        try {
            synapse_build_assets::js_min($bad9);
        } catch (RuntimeException $e) {
            $stop9++;
        }
    }
    // a failing step writes nothing
    $tmp9 = sys_get_temp_dir() . '/smtest9-app-' . bin2hex(random_bytes(3));
    foreach (synapse_build_assets::SCAN as $d9) {
        mkdir("$tmp9/$d9", 0700, true);
    }
    mkdir("$tmp9/skins/synapse/vendor", 0700, true);
    copy($app9 . '/skins/synapse/vendor/lucide.min.js', "$tmp9/skins/synapse/vendor/lucide.min.js");
    file_put_contents("$tmp9/skins/synapse/ui.js", "var s = 'never closed;\n");
    $nowrite9 = false;
    try {
        synapse_build_assets::run($tmp9, true);
    } catch (RuntimeException $e) {
        $nowrite9 = !is_file("$tmp9/skins/synapse/ui.min.js") && filesize("$tmp9/skins/synapse/vendor/lucide.min.js") === strlen($luc9);
    }
    foreach (["$tmp9/skins/synapse/ui.js", "$tmp9/skins/synapse/vendor/lucide.min.js"] as $f9) {
        @unlink($f9);
    }
    foreach (array_merge(['skins/synapse/vendor'], synapse_build_assets::SCAN, ['skins', 'plugins']) as $d9) {
        @rmdir("$tmp9/$d9");
    }
    @rmdir($tmp9);
    $run9 = null;
    $parse9 = true;
    if ($node13 !== '') {
        $res9 = [];
        foreach (['src' => $risk9, 'min' => $riskMin9] as $k => $code) {
            $f9 = sys_get_temp_dir() . '/smtest9-r' . $k . bin2hex(random_bytes(3)) . '.js';
            file_put_contents($f9, $code);
            $res9[$k] = trim((string) shell_exec(escapeshellarg($node13) . ' ' . escapeshellarg($f9) . ' 2>&1'));
            @unlink($f9);
        }
        $run9 = $res9['src'] !== '' && $res9['src'][0] === '[' && $res9['src'] === $res9['min'];

        foreach (['l' => $sub9, 'u' => $min9] as $k => $code) {
            $f9 = sys_get_temp_dir() . '/smtest9-' . $k . bin2hex(random_bytes(3)) . '.js';
            file_put_contents($f9, $code);
            exec(escapeshellarg($node13) . ' --check ' . escapeshellarg($f9) . ' 2>&1', $o9, $rc9);
            $parse9 = $parse9 && $rc9 === 0;
            @unlink($f9);
        }
    }
    $check($kept9 > 100 && $kept9 < $all9 / 4 && !$miss9 && strpos($sub9, '@license lucide v') !== false && $twice9
        && synapse_build_assets::js_texts($min9) === synapse_build_assets::js_texts($ui9) && strlen($min9) < strlen($ui9) * 0.85
        && $edgeMin9 === "/*! keep */\nvar a=b/c/d,r=/[/\"']+/g;\nfunction f(s){return/a b\\/c/.test(s)?a+ +b- -c:`t \${a + 1} u`;}\nx=(y)/2\n++i\n"
        && $parse9 && strpos((string) file_get_contents(__DIR__ . '/../../../../tools/build_release.sh'), '"$PHP" "$SNAP/tools/build-assets.php" "$OUT"') !== false
        && $same9 && $stop9 === 5 && $nowrite9 && $run9 !== false && strpos($sub9, 'W[n]=1;console.warn(') !== false,
        'frontend weight: the Lucide subset holds every icon the code names (also run-time and editor names) and warns once per unknown name; ui.min.js keeps every token and line break, risky code runs the same before and after, what it cannot read stops the step before anything is written; the release build runs the step' . ($node13 === '' ? ' (Node not found: parse and run checks not run)' : ''));
}

// accessibility (CE-010): zoom allowed, closed overlays inert, readable text tokens in every Cyber style
$skin10 = __DIR__ . '/../../../skins/synapse';
$meta10 = json_decode((string) file_get_contents($skin10 . '/meta.json'), true);
$hex10 = static function ($h) { $h = ltrim($h, '#'); return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))]; };
$lum10 = static function ($c) { $r = array_map(static function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4; }, $c); return 0.2126 * $r[0] + 0.7152 * $r[1] + 0.0722 * $r[2]; };
$ratio10 = static function ($a, $b) use ($lum10) { $x = $lum10($a); $y = $lum10($b); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); };
$low10 = [];
foreach (['styles.css', 'synapse.css', 'login.css'] as $css10) {
    preg_match_all('/:root(?:\[data-theme="(\w+)"\])?\s*\{([^}]*)\}/', (string) file_get_contents("$skin10/$css10"), $blocks10, PREG_SET_ORDER);
    $base10 = [];
    foreach ($blocks10 as $b10) {
        preg_match_all('/--(bg|bg-soft|text|muted|dim):\s*(#[0-9a-fA-F]{6})\b/', $b10[2], $t10);
        $tok10 = array_combine($t10[1], $t10[2]);
        if ($b10[1] === '') {
            $base10 += $tok10;
            continue;
        }
        $tok10 += $base10;
        foreach (['text', 'muted', 'dim'] as $fg10) {
            foreach (['bg', 'bg-soft'] as $bgk10) {
                if (isset($tok10[$fg10], $tok10[$bgk10]) && $ratio10($hex10($tok10[$fg10]), $hex10($tok10[$bgk10])) < 4.5) {
                    $low10[] = "$css10 {$b10[1]} --$fg10 on --$bgk10";
                }
            }
        }
    }
    if ($css10 !== 'synapse.css') {
        foreach (['text', 'muted', 'dim'] as $fg10) {
            foreach (['bg', 'bg-soft'] as $bgk10) {
                if (isset($base10[$fg10], $base10[$bgk10]) && $ratio10($hex10($base10[$fg10]), $hex10($base10[$bgk10])) < 4.5) {
                    $low10[] = "$css10 :root --$fg10 on --$bgk10";
                }
            }
        }
    }
}
$ui10 = (string) file_get_contents($skin10 . '/ui.js');
$syn10 = (string) file_get_contents($skin10 . '/synapse.css');
$check(!$low10 && strpos((string) ($meta10['meta']['viewport'] ?? ''), 'maximum-scale') === false && strpos((string) ($meta10['meta']['viewport'] ?? ''), 'user-scalable') === false
    && strpos($syn10, "[contenteditable=\"true\"] { font-size: 16px !important; }") !== false
    && strpos($ui10, "['.theme-popover, .command-palette', function (el) { return el.classList.contains('open'); }]") !== false && strpos($ui10, '    initInert();') !== false
    && strpos($ui10, 'syncInert(menu); // now, not after this task') !== false && strpos($ui10, 'function focusBack(el, fallback)') !== false
    && strpos($ui10, "var first = box.querySelector('.compose-footer .attach-btn')") !== false
    && strpos((string) file_get_contents($skin10 . '/styles.css'), '.preview { min-width: 0; overflow: hidden; text-overflow: ellipsis; color: var(--dim);') !== false,
    'accessibility: pinch zoom allowed (16px fields on touch phones), closed menus and drawers inert (lifted at once when they open, focus back when they close), text tokens of every Cyber style at least 4.5:1 on its backgrounds' . ($low10 ? ': ' . implode(', ', $low10) : ''));

// installable app (CE-011): manifest, icons, a worker that keeps only versioned static files, the offline page
$pub11 = __DIR__ . '/../../../public_html';
$man11 = json_decode((string) file_get_contents($pub11 . '/manifest.json'), true);
$sw11 = (string) file_get_contents($pub11 . '/sw.js');
$icons11 = array_column((array) ($man11['icons'] ?? []), 'src');
$iconsOk11 = $icons11 && !array_filter($icons11, static function ($src) { return !is_file(__DIR__ . '/../../../' . preg_replace('#^static\.php/#', '', $src)); });
$list11 = (string) file_get_contents(__DIR__ . '/../../../SYNAPSEMAIL-FILES.txt');
$layout11 = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/templates/includes/layout.html');
$swParse11 = true;
if ($node13 !== '') {
    exec(escapeshellarg($node13) . ' --check ' . escapeshellarg($pub11 . '/sw.js') . ' 2>&1', $o11, $rc11);
    $swParse11 = $rc11 === 0;
}
$check(is_array($man11) && ($man11['start_url'] ?? '') === './?_task=mail' && ($man11['scope'] ?? '') === './' && ($man11['display'] ?? '') === 'standalone'
    && in_array('maskable', array_column($man11['icons'], 'purpose'), true) && $iconsOk11 && is_file(__DIR__ . '/../../../skins/synapse/assets/pwa/apple-touch-icon.png')
    && strpos($sw11, "var STATIC_PATH = /\\/static\\.php\\/(skins|plugins|program)\\/") !== false && strpos($sw11, "/^\\d+$/.test(url.searchParams.get('s') || '')") !== false
    && strpos($sw11, "if (request.method !== 'GET') return false;") !== false && strpos($sw11, "if (request.mode === 'navigate' && request.method === 'GET')") !== false
    && strpos($sw11, 'cache.put(') !== false && substr_count($sw11, 'cache.put(') === 1 && strpos($sw11, "if (!keepable(request)) return;") !== false
    && is_file($pub11 . '/offline.html') && strpos((string) file_get_contents($pub11 . '/offline.html'), '<script src') === false
    && strpos($list11, "public_html/manifest.json\npublic_html/offline.html\npublic_html/sw.js\n") !== false
    && strpos($layout11, '<link rel="manifest" href="manifest.json#app">') !== false && strpos((string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js'), "register('sw.js?v=' + encodeURIComponent(v), { scope: './' })") !== false
    && $swParse11,
    'installable app: manifest with icons that exist, a worker that stores only GET static.php files with a numeric version (one put, nothing else), an offline page without outside files, all listed for the package');

// in-session notifications (CE-012): off by default, permission only on the user's tick, no push, count in the title
$ui12 = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$set12 = substr($ui12, (int) strpos($ui12, 'function initNotifySetting()'), 2000);
$core12 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$sw12 = (string) file_get_contents(__DIR__ . '/../../../public_html/sw.js');
$labels12 = true;
foreach (['en_US', 'fa_IR', 'ar_SA'] as $l12) {
    $labels = [];
    include __DIR__ . '/../localization/' . $l12 . '.inc';
    foreach (['notify_title', 'notify_label', 'notify_hint', 'notify_details_label', 'notify_details_hint', 'notify_blocked', 'notify_on', 'notify_test', 'notify_new_one', 'notify_new_many', 'notify_from'] as $k12) {
        $labels12 = $labels12 && !empty($labels[$k12]);
    }
}
require_once __DIR__ . '/../lib/synapse_notify.php';
$check(substr_count($ui12, 'Notification.requestPermission(') === 1 && strpos($set12, "box.addEventListener('change', function () {") !== false && strpos($set12, 'Notification.requestPermission(') !== false
    && strpos($ui12, "if (n <= 0 || Notification.permission != 'granted' || (!doc.hidden && doc.hasFocus())) return;") !== false
    && strpos($ui12, "rc.addEventListener('requestrefresh', start);") !== false && strpos($ui12, '!known[e.uid]') !== false
    && strpos($ui12, "navigator.setAppBadge && navigator.setAppBadge(n)") !== false && strpos($ui12, "replace(/^\\(\\d+\\)\\s+/, '')") !== false
    && strpos($sw12, "addEventListener('push'") === false && strpos($sw12, "addEventListener('notificationclick'") !== false
    && strpos($core12, "\$this->add_hook('preferences_list', ['synapse_notify', 'preferences_list']);") !== false && strpos($core12, 'synapse_notify::page_env();') !== false
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_notify.php'), "get('synapse_notify', false)") !== false && $labels12,
    'in-session notifications: off until the user ticks the box (the browser is asked only then), only while SynapseMail is open and not in view, no push; the Inbox count in the title and on the app icon');

// appearance preferences: the reading choice (double-click) passes the server check, unknown values do not
$core_src = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$ui_re = preg_match("/preg_match\('(\/\^\(\(motion[^']+)'/", $core_src, $mm) ? $mm[1] : null;
$check($ui_re && preg_match($ui_re, 'open-split') && preg_match($ui_re, 'motion-off.open-window') && !preg_match($ui_re, 'open-full') && !preg_match($ui_re, 'open-popup'), 'appearance: double-click choice is validated (full view is the default)');

// the public demo switches stay off in a normal install (only the demo build turns them on)
$cfg = (string) file_get_contents(__DIR__ . '/../../../config/config.inc.php');
$check(!preg_match('/synapse_demo|storage_driver/', $cfg), 'config.inc.php does not enable the demo');
$check(strpos((string) file_get_contents(__DIR__ . '/../synapse_core.php'), "get('synapse_demo') === true") !== false, 'demo 2FA code needs the explicit demo switch');

// compose: quoted and reopened mail sits inside the compose form, so no form control from a mail may reach it
require_once __DIR__ . '/../../../vendor/autoload.php';
spl_autoload_register(static function ($class) {
    $file = __DIR__ . '/../../../program/lib/Roundcube/' . $class . '.php';
    if (preg_match('/^rcube_\w+$/', $class) && is_file($file)) {
        require_once $file;
    }
});
require_once __DIR__ . '/../../synapse_editor/synapse_compose_guard.php';
defined('RCUBE_CHARSET') || define('RCUBE_CHARSET', 'UTF-8');
$wash =static function ($html) {
    $w = new rcube_washtml(['allow_remote' => false, 'html_elements' => [], 'container_id' => 'replybody1', 'css_prefix' => 'v1']);

    return $w->wash('<html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
};
$quoted = $wash('<p>Hello</p><button type="submit" name="_bcc" value="x@example.test" style="opacity:0">Open the invoice</button>'
    . '<input name="_to" value="y@example.test"><input type="hidden" name="h" value="hidden-value"><input type="submit" value="Go">'
    . '<textarea name="_subject">s</textarea><select name="_from"><option>first</option><option>second</option></select>'
    . '<label for="_bcc">label text</label><fieldset><legend>legend text</legend><output name="o">out</output></fieldset>'
    . '<a href="https://example.test/" formaction="/x">link</a><div id="_rc_sig">quoted signature</div>');
$check(preg_match('/<button\b[^>]*type="submit"/', $quoted) === 1, 'compose: washed mail still holds a submit button (test input is real)');
$safe = synapse_compose_guard::defuse($quoted);
$check(!preg_match('/<\s*(button|input|select|textarea|label|fieldset|legend|output|form)\b/i', $safe), 'compose: no form control survives in quoted mail');
$check(!preg_match('/\sform(action|method|enctype|target|novalidate)?\s*=/i', $safe), 'compose: form attributes are removed');
$check(strpos($safe, 'Open the invoice') !== false && strpos($safe, 'label text') !== false && strpos($safe, 'legend text') !== false && strpos($safe, '>first<') !== false, 'compose: the text of replaced controls stays visible');
$check(strpos($safe, 'hidden-value') === false && strpos($safe, 'x@example.test') === false, 'compose: hidden values and button values are not carried over');
$check(strpos($safe, 'id="v1_rc_sig"') !== false && strpos($safe, 'href="https://example.test/"') !== false, 'compose: ids and links of the quote are kept');
$rtl = '<p dir="rtl">سلام دنیا</p><p>日本語 é</p><blockquote type="cite"><div id="replybody1"><p>quote</p></div></blockquote>';
$check(synapse_compose_guard::defuse($rtl) === $rtl, 'compose: mail without form controls is left byte for byte');
$check(synapse_compose_guard::defuse($rtl . '<button>b</button>') === $rtl . '<span>b</span>', 'compose: non-Latin text survives the rewrite');
// N4: compose quotes a markdown part as plain text (core does not wash the converted HTML); other parts are untouched
$mdpart = (object) ['ctype_primary' => 'text', 'ctype_secondary' => 'markdown', 'mimetype' => 'text/markdown'];
$md = synapse_compose_guard::markdown_as_plain(['structure' => $mdpart, 'mimetype' => 'text/markdown', 'recursive' => true]);
$xmd = synapse_compose_guard::markdown_as_plain(['structure' => (object) ['ctype_secondary' => 'x-markdown', 'mimetype' => 'text/x-markdown'], 'mimetype' => 'TEXT/X-MARKDOWN']);
$htpart = (object) ['ctype_secondary' => 'html', 'mimetype' => 'text/html'];
$ht = synapse_compose_guard::markdown_as_plain(['structure' => $htpart, 'mimetype' => 'text/html']);
$ed_src = (string) file_get_contents(__DIR__ . '/../../synapse_editor/synapse_editor.php');
$check($md['mimetype'] === 'text/plain' && $mdpart->ctype_secondary === 'plain' && $mdpart->mimetype === 'text/plain' && $xmd['structure']->ctype_secondary === 'plain'
    && $ht['mimetype'] === 'text/html' && $htpart->ctype_secondary === 'html'
    && preg_match('~action === .compose.\) \{\s*require_once[^;]+;\s*\$this->add_hook\(.message_part_structure., \[.synapse_compose_guard., .markdown_as_plain.\]\);~', $ed_src) === 1,
    'compose: a markdown part is quoted as plain text, only while composing');
$editor_src = (string) file_get_contents(__DIR__ . '/../../synapse_editor/synapse_editor.js');
$check(strpos((string) file_get_contents(__DIR__ . '/../../synapse_editor/synapse_editor.php'), "add_hook('message_compose_body'") !== false, 'compose: the server-side guard is registered');
$check(strpos($editor_src, "addEventListener('submit'") !== false && strpos($editor_src, 'rcmail.submit_messageform = function') !== false, 'compose: the form is sent only by the Send and Save commands');
$check(strpos($editor_src, '[id$="_rc_sig"]') === false && strpos($editor_src, 'topLevel(wrap, /^(v\d+)?_rc_sig$/)') !== false, 'compose: only a top-level own signature is taken as the signature');
$check(strpos($editor_src, 'document.createElement(\'div\'), nodes') === false && strpos($editor_src, 'createHTMLDocument') !== false, 'compose: mail HTML is split in an inert document');
$check(preg_match('/\.lx-signature, \.lx-quoted-body \{[^}]*contain: paint/', (string) file_get_contents(__DIR__ . '/../../../skins/synapse/synapse.css')) === 1, 'compose: quote and signature boxes clip their content');

// sign-in gate and security changes (SEC-R02)
require_once __DIR__ . '/../lib/synapse_gate.php';
$check(synapse_gate::next_factor('pending', 'pending') === 'otp', 'gate: an enrolled authenticator comes before the passcode');
$check(synapse_gate::next_factor('pending', 'enroll') === 'pin', 'gate: a first enrolment waits until the passcode is entered');
$check(synapse_gate::next_factor(null, 'enroll') === 'enroll' && synapse_gate::next_factor(null, null) === null && synapse_gate::next_factor('locked', 'pending') === 'pin', 'gate: enrolment last, nothing owed when signed in, lock first');
$check(!synapse_gate::pin_step('pending', 'pending') && synapse_gate::pin_step('pending', null) && synapse_gate::pin_step('pending', 'enroll'), 'gate: passcode, hint and forgot-passcode only after a pending authenticator code');
$check(!synapse_gate::enroll_step('pending', 'enroll') && synapse_gate::enroll_step(null, 'enroll') && !synapse_gate::enroll_step(null, 'pending'), 'gate: enrolment in the gate only as the last step');
$check(synapse_gate::stepup_valid(time() + 10, time()) && !synapse_gate::stepup_valid(time() - 1, time()) && !synapse_gate::stepup_valid(0, time()), 'step-up: valid only inside its window');
$check(synapse_gate::STEPUP_SECONDS > 0 && synapse_gate::STEPUP_SECONDS <= 600, 'step-up: the window is short (at most ten minutes)');
$check(synapse_gate::password_matches('mail pass', 'mail pass') && !synapse_gate::password_matches('mail pass', 'mail') && !synapse_gate::password_matches('', '') && !synapse_gate::password_matches(null, 'x'), 'step-up: only the session password matches, never an empty one');
$body = static function ($name) use ($core_src) {
    return preg_match('/function ' . $name . '\(.*?(?=\n    (public|private|protected) (static )?function |\n}\s*$)/s', $core_src, $m) ? $m[0] : '';
};
$check(preg_match("/'stepup'[^\]]*\] as \\\$action/", $core_src) === 1 && !preg_match("/GATE_ACTIONS = \[[^\]]*stepup/s", $core_src), 'step-up: action registered, and not allowed while the gate is up');
$check(strpos($body('action_stepup'), 'rl_take') !== false && strpos($body('action_stepup'), 'rl_settle') !== false && strpos($body('action_stepup'), "\$_SESSION['password']") !== false, 'step-up: checks the session password and is rate limited');
$check(preg_match('/if \(!\$current\) \{\s*\$this->require_stepup\(\);/', $body('action_pin_save')) === 1, 'step-up: a first passcode needs it (a change needs the current passcode)');
$check(preg_match("/=== 'start'\) \{\s*if \(!\\\$gate\) \{\s*\\\$this->require_stepup\(\);/", $body('action_otp_enroll')) === 1, 'step-up: authenticator enrolment from Settings needs it');
$check(strpos($body('action_otp_recovery'), 'otp_consume') !== false && strpos($body('action_otp_disable'), 'otp_consume') !== false && strpos($body('action_pin_remove'), 'current_pin_ok') !== false, 'factor changes: new codes and 2FA off need a current code, passcode removal the passcode');
$check(strpos($body('action_pin_forgot'), 'synapse_gate::pin_step') !== false && strpos($body('action_pin_verify'), 'synapse_gate::pin_step') !== false, 'gate: forgot-passcode and passcode checks follow the gate order');
$check(strpos($body('gate_step_done'), 'regenerate_id(true)') !== false && substr_count($core_src, 'gate_step_done()') >= 4, 'gate: a new session id once the last gate step passes');
$inst = (string) file_get_contents(__DIR__ . '/../installer/installer.php');
$check(strpos($inst, "\$S['admin']['last_step'] = \$step") !== false && preg_match('/INSERT INTO synapse_admins \([^)]*totp_last_step/', $inst) === 1, 'installer: the setup code cannot be used again to sign in');
$ui_src = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$check(strpos($ui_src, "api('stepup'") !== false && strpos($ui_src, 'if (!st.has_pin) stepUp(show)') !== false, 'step-up: Settings asks for it before a first passcode or an authenticator');

// parallel requests: counters, authenticator steps and recovery codes are changed atomically (SEC-R03)
require_once __DIR__ . '/../lib/synapse_atomic.php';
if (!class_exists('synapse_selftest_db')) {
    // the three calls synapse_atomic needs from rcube_db, on a plain PDO connection
    final class synapse_selftest_db
    {
        public $db_provider = 'sqlite';
        private $pdo;

        public function __construct($file)
        {
            $this->pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        }

        public function query($sql, ...$args)
        {
            $st = $this->pdo->prepare($sql);
            $st->execute($args);

            return $st;
        }

        public function fetch_assoc($st)
        {
            return $st->fetch(PDO::FETCH_ASSOC) ?: false;
        }

        public function affected_rows($st)
        {
            return $st->rowCount();
        }

        public function table_name($table, $quoted = false)
        {
            return $quoted ? '`' . $table . '`' : $table;
        }

        public function is_error($res = null)
        {
            return false;
        }
    }
}
$rdir = sys_get_temp_dir() . '/smrace-' . bin2hex(random_bytes(4));
mkdir($rdir);
$rfile = "$rdir/race.db";
$A = new synapse_selftest_db($rfile);
$B = new synapse_selftest_db($rfile);
$A->query('CREATE TABLE rl (`k` varchar(64) NOT NULL PRIMARY KEY, `fails` integer NOT NULL DEFAULT 0, `since` integer NOT NULL DEFAULT 0, `blocked_until` integer NOT NULL DEFAULT 0)');
$A->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$A->query('CREATE TABLE admins (`id` integer PRIMARY KEY, `totp_last_step` integer NOT NULL DEFAULT 0, `recovery_codes` text NOT NULL)');
$now = time();
// counters: two connections, interleaved, lose nothing; the limit blocks exactly once
for ($i = 0; $i < 3; $i++) {
    synapse_atomic::rl_fail($A, 'rl', 'k1', $now, 900, 100, 900);
    synapse_atomic::rl_fail($B, 'rl', 'k1', $now, 900, 100, 900);
}
$check((int) $A->fetch_assoc($A->query('SELECT fails FROM rl WHERE k = ?', 'k1'))['fails'] === 6, 'race: failures from two connections are all counted');
$blocks = 0;
for ($i = 0; $i < 6; $i++) {
    $blocks += synapse_atomic::rl_fail($i % 2 ? $A : $B, 'rl', 'k2', $now, 900, 5, 900) ? 1 : 0;
}
$check($blocks === 1 && synapse_atomic::rl_wait($A, 'rl', 'k2', $now) > 0, 'race: reaching the limit blocks once, and the block is seen');
$taken = 0;
for ($i = 0; $i < 6; $i++) {
    $taken += synapse_atomic::rl_take($i % 2 ? $A : $B, 'rl', 'k3', $now, 900, 3) ? 1 : 0;
}
$check($taken === 3, 'race: only as many attempts can be taken as the limit allows');
synapse_atomic::rl_settle($A, 'rl', 'k3', true, $now, 3, 900);
$check(synapse_atomic::rl_take($B, 'rl', 'k3', $now, 900, 3) && !synapse_atomic::rl_take($B, 'rl', 'k3', $now, 900, 3), 'race: a correct guess gives its attempt back');
$check(synapse_atomic::rl_take($A, 'rl', 'k3', $now + 901, 900, 3), 'race: a new window has room again');
// preferences: a write from another connection between read and write is never lost
$A->query('INSERT INTO users (user_id, preferences) VALUES (1, ?)', serialize(['n' => 0, 'keep' => 'x']));
$first = true;
$r = synapse_atomic::prefs($A, 'users', 1, static function (array $p) use (&$first, $B) {
    if ($first) {
        $first = false;
        synapse_atomic::prefs($B, 'users', 1, static function (array $q) { return ['n' => $q['n'] + 1, 'b' => 1]; });
    }

    return ['n' => $p['n'] + 1, 'a' => 1];
});
$stored = unserialize($A->fetch_assoc($A->query('SELECT preferences FROM users WHERE user_id = 1'))['preferences']);
$check($r !== null && $stored === ['n' => 2, 'keep' => 'x', 'b' => 1, 'a' => 1], 'race: preference changes from two connections are merged, the counter counts both');
// a one-time code in the preferences: the second request sees it used and fails
$A->query('UPDATE users SET preferences = ? WHERE user_id = 1', serialize(['codes' => ['c1', 'c2']]));
$use = static function (array $p) { return in_array('c1', $p['codes'], true) ? ['codes' => array_values(array_diff($p['codes'], ['c1']))] : null; };
$first = true;
$second = null;
$won = synapse_atomic::prefs($A, 'users', 1, static function (array $p) use (&$first, &$second, $B, $use) {
    if ($first) {
        $first = false;
        $second = synapse_atomic::prefs($B, 'users', 1, $use);
    }

    return $use($p);
});
$check($second !== null && $won === null, 'race: a recovery code read by two requests is used by exactly one');
// admin table: the time step moves forward once; a recovery code works once
$A->query('INSERT INTO admins (id, totp_last_step, recovery_codes) VALUES (1, 10, ?)', json_encode([password_hash('ABCD-EFGH', PASSWORD_DEFAULT, ['cost' => 4])]));
$check(synapse_atomic::admin_step($A, 'admins', 1, 11) && !synapse_atomic::admin_step($B, 'admins', 1, 11) && !synapse_atomic::admin_step($B, 'admins', 1, 9), 'race: an admin code time step is accepted once, older steps never');
$check(synapse_atomic::admin_recovery($B, 'admins', 1, 'ABCD-EFGH') && !synapse_atomic::admin_recovery($A, 'admins', 1, 'ABCD-EFGH'), 'race: an admin recovery code works once');
// real parallel processes on one SQLite file (WAL), started together
$parallel = static function ($n, $op) use ($rfile) {
    if (!function_exists('proc_open')) {
        return null;
    }
    $code = 'require ' . var_export(__DIR__ . '/../lib/synapse_atomic.php', true) . ';'
        . 'class D { public $db_provider = "sqlite"; public $p; function __construct($f) { $this->p = new PDO("sqlite:" . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 20]); }'
        . ' function query($s, ...$a) { $t = $this->p->prepare($s); $t->execute($a); return $t; } function fetch_assoc($t) { return $t->fetch(PDO::FETCH_ASSOC) ?: false; } function affected_rows($t) { return $t->rowCount(); } }'
        . '$db = new D($argv[1]); time_sleep_until((float) $argv[2]); echo (' . $op . ') ? 1 : 0;';
    $start = microtime(true) + 0.6;
    $procs = [];
    for ($i = 0; $i < $n; $i++) {
        $procs[] = proc_open([PHP_BINARY, '-r', $code, $rfile, (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outs[] = $pipes;
    }
    $wins = 0;
    foreach ($procs as $i => $p) {
        $wins += (int) trim(stream_get_contents($outs[$i][1]));
        proc_close($p);
    }

    return $wins;
};
$A->query('UPDATE admins SET totp_last_step = 100, recovery_codes = ? WHERE id = 1', json_encode([password_hash('WXYZ-2345', PASSWORD_DEFAULT, ['cost' => 4])]));
$w = $parallel(10, 'synapse_atomic::admin_step($db, "admins", 1, 101)');
$check($w === null || $w === 1, 'race: 10 parallel processes with one admin code time step, exactly one wins' . ($w === null ? ' (skipped: no proc_open)' : ''));
$w = $parallel(10, 'synapse_atomic::admin_recovery($db, "admins", 1, "WXYZ-2345")');
$check($w === null || $w === 1, 'race: 10 parallel processes with one admin recovery code, exactly one wins');
$A->query('UPDATE users SET preferences = ? WHERE user_id = 1', serialize(['otp' => ['last_step' => 5, 'recovery' => ['r1', 'r2']]]));
$w = $parallel(10, 'synapse_atomic::prefs($db, "users", 1, function ($p) { return $p["otp"]["last_step"] < 6 ? ["otp" => ["last_step" => 6] + $p["otp"]] : null; })');
$check($w === null || $w === 1, 'race: 10 parallel processes with one user code time step, exactly one wins');
$w = $parallel(10, 'synapse_atomic::prefs($db, "users", 1, function ($p) { return in_array("r1", $p["otp"]["recovery"], true) ? ["otp" => ["recovery" => array_values(array_diff($p["otp"]["recovery"], ["r1"]))] + $p["otp"]] : null; })');
$check($w === null || $w === 1, 'race: 10 parallel processes with one user recovery code, exactly one wins');
$w = $parallel(12, 'synapse_atomic::rl_take($db, "rl", "k9", time(), 900, 4)');
$check($w === null || $w === 4, 'race: 12 parallel guesses against a limit of 4, exactly 4 are checked');
$A = $B = null;
array_map('unlink', glob("$rdir/*"));
rmdir($rdir);
$check(substr_count($core_src, 'synapse_atomic::') >= 4 && !preg_match('/\$fails = \(int\) \$rcmail->config->get\(\'synapse_(pin|otp)_fails/', $core_src), 'race: passcode and code counters are no longer read, increased and written back');
$check(strpos($core_src, 'private function otp_consume') !== false && substr_count($core_src, '$this->otp_consume(') >= 4 && substr_count($core_src, '$this->otp_check(') === 1, 'race: every authenticator or recovery code is used up atomically (sign-in, step-up, new codes, 2FA off)');
$admin_src = (string) file_get_contents(__DIR__ . '/../admin/admin.php');
$check(substr_count($admin_src, 'synapse_atomic::admin_step(') >= 2 && preg_match('/function admin_code_ok\(.*?synapse_atomic::admin_step\(/s', $admin_src) === 1 && strpos($admin_src, 'synapse_atomic::admin_recovery(') !== false && strpos($admin_src, 'SET `totp_last_step` = ? WHERE `id` = ?"') === false, 'race: admin sign-in, code checks and recovery codes use the atomic updates');

// connection tests to other accounts (SEC-R04): per-target limits, one result for account errors, local targets
$core_now = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$sa_src = (string) file_get_contents(__DIR__ . '/../lib/synapse_sendas.php');
$ib_src = (string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php');
$check(synapse_sendas::public_error('auth') === 'auth' && synapse_sendas::public_error('apppass') === 'auth' && synapse_sendas::public_error('msauth') === 'auth' && synapse_sendas::public_error('failed') === 'auth', 'tests: wrong password, unknown user, app password and blocked sign-in look the same');
$check(synapse_sendas::public_error('unreachable') === 'unreachable' && synapse_sendas::public_error('tlsfail') === 'tlsfail' && synapse_sendas::public_error('certname') === 'certname', 'tests: connection problems keep their own message');
$check(synapse_sendas::counts_as_guess('apppass') && synapse_sendas::counts_as_guess('auth') && !synapse_sendas::counts_as_guess('unreachable') && !synapse_sendas::counts_as_guess('slow') && !synapse_sendas::counts_as_guess('certbad'), 'tests: only failures that may have checked a password count against the target');
$own = ['mail.example.org', 'webmail.example.org'];
$check(synapse_sendas::is_local_target('mail.example.org', ['203.0.113.9'], $own, []) && synapse_sendas::is_local_target('alias.example.net', ['198.51.100.7'], $own, ['198.51.100.7']), 'tests: this server by name or by its own address is a local target');
$check(synapse_sendas::is_local_target('x.example.net', ['127.0.0.1'], $own, []) && synapse_sendas::is_local_target('x.example.net', ['10.1.2.3'], $own, []) && synapse_sendas::is_local_target('x.example.net', ['::1'], $own, []), 'tests: loopback and private addresses are local targets');
$check(!synapse_sendas::is_local_target('smtp.example.net', ['93.184.216.34'], $own, ['198.51.100.7']), 'tests: another public server is not a local target');
$check(preg_match("/'tgtacct' => \d+/", $core_now) && preg_match("/'tgtip' => \d+/", $core_now), 'tests: limits per target account and per client IP exist');
$check(preg_match("/return \['uip' => \\\$user \. '\|' \. \\\$client, 'user' => \\\$user, 'ip' => \\\$client\];/", $sa_src) === 1, 'tests: a local target is counted on the sign-in form counters');
$check(substr_count($sa_src, 'synapse_core::rl_take($keys)') === 1 && substr_count($sa_src, '$settle($res);') === 2 && substr_count($sa_src, 'self::public_error($res[\'error\'])') === 2, 'tests: Send As server test takes a target attempt and shows one result');
$check(strpos($ib_src, 'synapse_core::rl_take($keys)') !== false && strpos($ib_src, 'synapse_sendas::test_keys($host, $user, $ips)') !== false && strpos($ib_src, 'synapse_sendas::public_error($t[\'error\'])') !== false, 'tests: other-inbox sign-in test takes a target attempt and shows one result');

// admin step-up limits, admin sign-in timing, backups need a code (SEC-R05); one log entry per line (SEC-R06);
// actions that sign in elsewhere need POST and the token (SEC-R09)
require_once __DIR__ . '/../synapse_core.php';
$core_now = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$adm = (string) file_get_contents(__DIR__ . '/../admin/admin.php');
$adm_views = (string) file_get_contents(__DIR__ . '/../admin/views.php');
$safe = synapse_core::log_safe("eve\r\n[27-Nov-2026 10:00:00 +0000]: forged\x00\x1b[31m\u{2028}x\u{202E}y\u{2066}z");
$check(!preg_match('/[\x00-\x1F\x7F]|\xE2\x80[\xA8\xAE]|\xE2\x81\xA6/', $safe) && strpos($safe, 'eve\x0d\x0a[27-Nov') === 0, 'logs: line breaks, control characters, line separators and direction marks are written escaped');
$check(synapse_core::log_safe('سلام user@example.com mail.example.org 192.0.2.1 [ok]') === 'سلام user@example.com mail.example.org 192.0.2.1 [ok]', 'logs: ordinary text (also non-Latin) is unchanged');
$check(preg_match_all("/write_log\('synapse_security', (?!self::log_safe|synapse_core::log_safe|'[^'\$]*'\))/", $core_now . $adm) === 0, 'logs: every security log line goes through the sanitiser');
$check(strpos($adm, "write_log('synapse_security', synapse_core::log_safe('admin '") !== false, 'logs: admin audit lines are sanitised');
$check(preg_match("/'admstep' => \d+/", $core_now) === 1 && preg_match('/function admin_stepup\(.*?rl_take\(\$keys\).*?rl_settle\(\$keys, \$ok\)/s', $adm) === 1, 'admin: confirmation codes take an attempt and count wrong ones per admin');
$check(substr_count($adm, 'admin_stepup($RC, $db, $admins, $A[\'id\'])') >= 4 && strpos($adm, 'admin_code_ok($RC, $db, $admins, $A[\'id\'])') === false, 'admin: restore, updates, backups and new codes all use the counted confirmation');
$check(preg_match("/case 'backup_create':\s*\/\/[^\n]*\n\s*if \(\(\\\$err = admin_stepup/", $adm) === 1 && strpos($adm_views, "form('backup_create', code_input(") !== false, 'admin: creating a backup needs an authenticator code');
$check(strpos($adm, 'if ($row && $pass_ok) {') === false && strpos($adm, 'admin_recovery_hit($row ?') !== false && strpos($adm, 'synapse_totp::verify($secret ?: ADMIN_DUMMY_TOTP') !== false, 'admin: sign-in checks the code with the same work whatever the name and password');
$check(preg_match('/const ADMIN_DUMMY_CODES = \[(\s*\'\$2y\$10\$[^\']{53}\',){8}\s*\];/', $adm) === 1 && preg_match('/max\(8, count\(\$hashes\)\)/', $adm) === 1, 'admin: a missing account checks eight stand-in recovery hashes, like a real one');
$check(preg_match('/function require_post\(\).*?\$given === \'\' \|\| !hash_equals/s', $core_now) === 1, 'requests: POST actions need the request token explicitly (an empty POST is refused)');
$check(preg_match('/function action_list\(\)\s*\{\s*\/\/[^\n]*\n\s*\$this->plugin->require_post\(\);/', (string) file_get_contents(__DIR__ . '/../lib/synapse_inbox.php')) === 1, 'requests: the other-inbox list (it signs in elsewhere) needs POST and the token');

// skin: empty panes, contact placeholders and framed dialogs follow the theme (CE-033)
$skin = __DIR__ . '/../../../skins/synapse/';
$wm = (string) file_get_contents($skin . 'watermark.html');
$ui = (string) file_get_contents($skin . 'ui.js');
$css = (string) file_get_contents($skin . 'synapse.css');
$check(strpos($wm, "getPropertyValue('--bg-soft')") !== false && preg_match('/body\{[^}]*background:#/', $wm) === 0 && preg_match('/html,body\{[^}]*background:var\(--sm-blank/', $wm) === 1, 'skin: the blank pane takes the theme background (no fixed dark body)');
$check(strpos($ui, 'function paintBlank(f)') !== false && strpos($ui, "doc.addEventListener('load', function (e) { if (e.target && e.target.tagName === 'IFRAME') paintBlank(e.target); }, true);") !== false && strpos($ui, 'paintBlank(f); // an empty pane repaints in the new theme') !== false, 'skin: blank panes are repainted on load and on every theme switch (also with a cached old blank page)');
$ph = (string) file_get_contents($skin . 'images/contact-person.svg') . (string) file_get_contents($skin . 'images/contact-group.svg');
// (no check that the old files are gone: the updater never deletes files, so upgraded copies keep them unused;
// the templates no longer point to them, checked below)
$check(strpos($ph, '<rect') === false && strpos($ph, '#1a2117') === false, 'skin: contact placeholders have no fixed dark background (new file names, so no stale cache)');
$tpl = (string) file_get_contents($skin . 'templates/contact.html') . file_get_contents($skin . 'templates/contactedit.html') . file_get_contents($skin . 'templates/contactprint.html');
$check(substr_count($tpl, 'placeholder="/images/contact-person.svg"') === 3 && strpos($tpl, 'contactpic.svg') === false && preg_match('/\.contact-photo img \{[^}]*background: var\(--panel-2\)/', $css) === 1, 'skin: contact view, edit and print use the theme-aware placeholder');
$check(strpos($css, 'body .ui-dialog .ui-dialog-content.iframe iframe { display: block; height: 100%; }') !== false, 'skin: framed dialogs (contact import) fill their box');
$rail_tpl = (string) file_get_contents($skin . 'templates/includes/utility-rail.html');
$check(preg_match('/html\.iframe \.reader-body::after, html\.iframe \.settings-body::after \{ content: ""; display: block; height: \d+px; \}/', $css) === 1
    && strpos($css, 'html.iframe .template-credit') === false && strpos($css, ':root:not([data-look="lumen"]) .template-credit { display: none; }') !== false
    && strpos($css, '@media (max-width: 680px) { .template-credit { display: none !important; } }') !== false
    && strpos($rail_tpl, '<a class="rail-credit" href="https://synapsecyber.io" target="_blank" rel="noopener noreferrer"><roundcube:label name="synapse_core.poweredby" /> · v<roundcube:var name="env:synapse_version" /></a>') !== false,
    'skin: the credit never floats over content: Cyber shows it upright in the right rail, Lumen in its margin (framed pages leave it room), phones in About (VERIFY-3.7, the owner\'s choice)');

// Settings > Identities opens the standard identity on wide screens only (CE-034)
$ui = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$css = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/synapse.css');
$fn = preg_match('/function openStandardIdentity\(env\) \{.*?\n  \}/s', $ui, $m) ? $m[0] : '';
$bp = preg_match("/matchMedia\('\(min-width: (\d+)px\)'\)/", $fn, $mm) ? $mm[1] : null;
$check($fn !== '' && $bp !== null && strpos($css, "@media (min-width: {$bp}px) { .settings-stage .reader-pane { opacity: 1;") !== false, 'identities: the standard identity opens only where list and editor sit side by side (same breakpoint as the CSS)');
$check(strpos($fn, 'list.get_single_selection()') !== false && strpos($fn, 'watermark\\.html|about:blank') !== false && strpos($fn, "idents[i]['default']") !== false && strpos($fn, 'list.select(id)') !== false, 'identities: it never overrides a selection or an open editor, and picks the standard identity');
$check(strpos($ui, "var env = rc.env.synapse_sendas;\n    openStandardIdentity(env);") !== false, 'identities: it runs when the Identities page starts');

// two designs: Lumen (glass) and Cyber (HUD), and the one-time look chooser
require_once __DIR__ . '/../lib/synapse_look.php';
$core_now = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$ui = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$skin = __DIR__ . '/../../../skins/synapse';
$layout = (string) file_get_contents("$skin/templates/includes/layout.html");
$lumen_css = (string) file_get_contents("$skin/lumen.css");
$check(synapse_look::CYBER === ['warfare', 'blackops', 'night', 'agency', 'soft', 'auto'] && synapse_look::LUMEN === ['lumen-blush', 'lumen-lagoon', 'lumen-dusk', 'lumen-auto']
    && strpos($core_now, 'public const THEMES = [...synapse_look::CYBER, ...synapse_look::LUMEN];') !== false, 'designs: every Cyber and Lumen style is a valid theme');
$js_lists = preg_match("/var LOOKS = \{ cyber: \[([^\]]*)\], lumen: \[([^\]]*)\] \};/", $ui, $m) ? [$m[1], $m[2]] : ['', ''];
$check($js_lists[0] === "'" . implode("', '", synapse_look::CYBER) . "'" && $js_lists[1] === "'" . implode("', '", synapse_look::LUMEN) . "'", 'designs: ui.js lists the same styles as the server');
$check(strpos($layout, 'synapsemail_theme2=([a-z-]+)') !== false && strpos($ui, 'synapsemail_theme2=([a-z-]+)') !== false
    && strpos($layout, "/^lumen-(blush|lagoon|dusk)$/.test(th)") !== false && strpos($layout, '<link rel="stylesheet" href="/lumen.css">') !== false, 'designs: the head script reads Lumen styles from the cookie before the page draws');
$scoped = true;
foreach (preg_split('/\}\s*/', preg_replace('~/\*.*?\*/~s', '', $lumen_css)) as $rule) {
    $sel = trim(strtok($rule, '{'));
    if ($sel === '' || $sel[0] === '@' || strpos($rule, '{') === false) continue;
    // split the selector list on top-level commas only (not inside :is() or :not())
    $parts = [];
    $depth = 0;
    $cur = '';
    foreach (str_split($sel) as $ch) {
        $depth += $ch === '(' ? 1 : ($ch === ')' ? -1 : 0);
        if ($ch === ',' && $depth === 0) {
            $parts[] = $cur;
            $cur = '';
        } else {
            $cur .= $ch;
        }
    }
    $parts[] = $cur;
    foreach ($parts as $one) {
        $one = trim($one);
        // Lumen rules, the media query wrappers, and the design pictures / chooser / swatches shared by both designs
        if ($one === '' || preg_match('/^(:root\[data-look="lumen"\]|:root\[data-lumen=|:root:not\(\[data-look="lumen"\]\)|from|to|\.theme-swatch\.lumen-|\.ap-preview|\.look-shot|\.look-wizard|\.lw-|\.ap-(help|looks|look)\b|\.sr-only|:root\[data-motion=)/', $one)) continue;
        $scoped = false;
        echo "     unscoped: $one\n";
    }
}
$check($scoped, 'designs: lumen.css only styles Lumen, plus the shared design pictures and the look chooser (Cyber is untouched)');
$check(strpos($core_now, "public \$allowed_prefs = ['synapse_theme', 'synapse_ui', 'synapse_look_seen'];") !== false && strpos($core_now, 'synapse_tip_theme') === false, 'look chooser: the seen flag is an allowed pref saved like the theme (no extra action)');
$check(strpos($core_now, "if (\$rcmail->task === 'mail' && (string) (\$own['synapse_look_seen'] ?? '') !== self::VERSION) {") !== false && strpos($core_now, '$own = (array) $rcmail->user->get_prefs();') !== false,
    'look chooser: offered in the mail view once per account and once after every update (an admin default does not count)');
$wiz = preg_match('/function initLookWizard\(\) \{.*?\n  \}/s', $ui, $m) ? $m[0] : '';
$check(strpos($wiz, "doc.createElement('dialog')") !== false && strpos($wiz, 'dlg.showModal()') !== false && strpos($wiz, "aria-labelledby', 'lwTitle'") !== false
    && strpos($wiz, "addEventListener('cancel'") !== false && strpos($wiz, 'type="radio" name="lwlook"') !== false && strpos($wiz, 'type="radio" name="lwstyle"') !== false, 'look chooser: a labelled native modal dialog with radio cards; Escape counts as skip');
$check(strpos($wiz, "savePref(topRc(), 'synapse_look_seen', String(rc.env.synapse_version || '1'))") !== false && strpos($wiz, 'LOOK_DEFAULT[look]') !== false && strpos($wiz, 'applyTheme(start, false, false)') !== false && strpos($wiz, 'applyTheme(style, false, true)') !== false
    && strpos($wiz, 'rc.env.action') !== false && strpos($wiz, 'framed') !== false, 'look chooser: skip puts the earlier look back, finish saves it, both end it until the next update; other design opens on Blush / Secure Blue; not in frames or other views');
$check(strpos($ui, "if (trc.env.synapse_labels && lookOf(theme) != trc.env.synapse_labels) {\n          reloadAfterSave = true;") !== false && strpos($core_now, "set_env('synapse_labels', \$lumen ? 'lumen' : 'cyber')") !== false, 'designs: a new design reloads once saved, so every text matches it');
$check(strpos($lumen_css, ':root:not([data-look="lumen"]) #themePopover [data-look="lumen"], :root[data-look="lumen"] #themePopover [data-look="cyber"] { display: none; }') !== false
    && strpos($lumen_css, ':root:not([data-look="lumen"]) .theme-dock [data-look="lumen"], :root[data-look="lumen"] .theme-dock [data-look="cyber"] { display: none; }') !== false
    && strpos($ui, "LOOKS[look].map(function (th)") !== false, 'designs: the theme menu, sign-in dots and Appearance show only the active design\'s styles');
$check(strpos($lumen_css, 'Powered') === false && strpos($lumen_css, '.template-credit { display: none') === false && strpos($lumen_css, ':root[data-look="lumen"] .template-credit { font-size: 11px;') !== false
    && strpos($lumen_css, ':root[data-look="lumen"] .security-footer .credit-link { font-size: 12px;') !== false, 'designs: the "Powered by SynapseCyber" credit stays visible in Lumen');
$reader_tpl = (string) file_get_contents("$skin/templates/includes/reader-body.html");
$message_tpl = (string) file_get_contents("$skin/templates/message.html");
$mail_tpl = (string) file_get_contents("$skin/templates/mail.html");
$check(strpos($reader_tpl, 'change-format') === false && strpos($mail_tpl, 'id="formatChoice"') !== false && strpos($message_tpl, 'id="formatChoice"') !== false && strpos($message_tpl, 'id="readerMore"') !== false,
    'reader: plain or formatted text is only in the More menu, in the reading pane and the full-page view');
$check(strpos($ui, "if (framed) doc.addEventListener('pointerdown', function () { try { var tui = topUI(); if (tui && tui.closeMenus) tui.closeMenus(); } catch (e) { } }, true);") !== false,
    'menus: a click or tap inside the open message closes the page\'s menus');
$compose_tpl = (string) file_get_contents("$skin/templates/includes/compose-form.html");
$check(substr_count($compose_tpl, 'cf-extra') === 3 && strpos($lumen_css, ':root[data-look="lumen"] .compose-footer .cf-extra { display: none; }') !== false
    && strpos($ui, "expandCompose(doc.documentElement.dataset.look == 'lumen')") !== false,
    'compose: Lumen opens the large window, without the signature, responses and options buttons (Cyber keeps them)');
$check(strpos($ui, 'function openFirstItem()') !== false && strpos($ui, "!rc.env.search_request && !rc.env.group && rc.commands.add") !== false,
    'lists: responses, folders and contacts open the first item, or the add form when empty');
$drawer_tpl = (string) file_get_contents("$skin/templates/includes/compose-drawer.html");
$check(strpos($drawer_tpl, 'class="compose-skeleton"') !== false && strpos((string) file_get_contents("$skin/synapse.css"), '.compose-loader, .compose-skeleton { display: none; }') !== false
    && strpos($lumen_css, ':root[data-look="lumen"] .compose-drawer.loading .compose-skeleton { opacity: 1;') !== false && strpos($lumen_css, '@media (prefers-reduced-motion: reduce)') !== false
    && strpos($ui, "if (closed) drawer.style.transition = 'none';") !== false,
    'compose: Lumen fades the window in with a form outline while the editor loads (Cyber keeps its loader)');
$check(strpos($ui, "if (!byId('loginForm')) return;") !== false && strpos($ui, "!s.classList.contains('settings-stage'); }") !== false
    && strpos($ui, 'data-act="format"') !== false && strpos($ui, "remembered.forEach(function (kv) { store(kv[0], kv[1]); });") !== false
    && strpos($ui, "menu.style.maxHeight = ") !== false && strpos((string) file_get_contents("$skin/synapse.css"), '.reader-copy div.pre { white-space: normal;') !== false,
    'release checks: error pages, Escape on list pages, format in message windows, chooser previews, long inbox menus, plain-text line breaks');
$syn_css = (string) file_get_contents("$skin/synapse.css");
$check(strpos($ui, 'function morphTheme(apply, from)') !== false && strpos($ui, "if (!doc.startViewTransition || html.dataset.motion == 'off' || doc.hidden || framed) return apply();") !== false
    && substr_count($ui, 'morphTheme(function () {') >= 6 && strpos($syn_css, "@property --sx-r") !== false && strpos($syn_css, ':root.theme-fade::view-transition-old(root)') !== false
    && strpos($layout, "sessionStorage.getItem('synapsemail-arrive')") !== false && strpos($ui, 'run.ready.catch(function () { });') !== false,
    'theme morph: native view transition from the chosen card, crossfade under reduced motion, none when motion is off or unsupported; soft reload; a skipped transition is not reported as an error');
$login_tpl = (string) file_get_contents("$skin/templates/login.html");
$check(strpos($login_tpl, 'id="loginLookButton"') !== false && strpos($ui, 'function initLoginLook()') !== false && strpos($ui, "persistTheme(LOOK_DEFAULT[el.value]);") !== false
    && strpos($ui, "applyTheme(accountTheme || themeCookie() || store('synapsemail-theme2') || 'agency');") !== false,
    'sign-in: the look saved in this browser, else Cyber Secure Blue; an Appearance dialog changes design and style');
$cases = ['01 // VERIFYING ACCOUNT' => 'Verifying account', 'PASSWORD ACCEPTED // SECOND FACTOR' => 'Password accepted · Second factor', 'SYNAPSEMAIL // SYSTEM NOTICE' => 'System notice',
    'POWERED BY SYNAPSECYBER' => 'Powered by SynapseCyber', 'SET UP 2FA' => 'Set up 2FA', '$theme THEME LOADED' => '$theme theme loaded', 'Compose' => 'Compose', 'المظهر' => 'المظهر', 'IMAP' => 'IMAP',
    'BUILT ON ROUNDCUBE' => 'Built on Roundcube', 'CHECK CSF: ALLOW TCP_OUT' => 'Check CSF: allow TCP_OUT', 'USE STARTTLS' => 'Use STARTTLS', 'POP3/IMAP وSMTP' => 'POP3/IMAP وSMTP'];
$texts_ok = true;
foreach ($cases as $in => $want) {
    $texts_ok = $texts_ok && synapse_look::text($in) === $want;
}
$check($texts_ok, 'designs: Lumen shows the HUD\'s upper-case texts in sentence case, names and acronyms kept');
foreach (['blush', 'lagoon', 'dusk'] as $bg) {
    $svg = (string) @file_get_contents("$skin/assets/lumen/$bg.svg");
    $outside = preg_replace('~xmlns(:\w+)?="http://www\.w3\.org/[^"]*"~', '', $svg);
    $check(strpos($svg, '<svg') === 0 && strpos($svg, 'GPL-3.0-or-later') !== false && !preg_match('/<script|@import|https?:|\bon\w+=/i', $outside), "designs: Lumen background $bg is a plain local SVG (no scripts, no outside links)");
}
$langs_ok = true;
foreach (['en_US', 'ar_SA', 'fa_IR'] as $l) {
    $labels = [];
    include __DIR__ . "/../localization/$l.inc";
    foreach (['look_lumen', 'look_cyber', 'look_lumen_desc', 'look_cyber_desc', 'look_new', 'look_current', 'theme_lumen_blush', 'theme_lumen_lagoon', 'theme_lumen_dusk', 'theme_lumen_auto',
        'theme_lumen_blush_desc', 'theme_lumen_lagoon_desc', 'theme_lumen_dusk_desc', 'theme_lumen_auto_desc', 'lumen_applied', 'ap_design', 'ap_design_help', 'ap_style', 'ap_style_help',
        'switchto', 'switchto_caps', 'lw_title', 'lw_intro', 'lw_step', 'lw_style_title', 'lw_style_intro', 'lw_next', 'lw_back', 'lw_done', 'lw_skip', 'lw_close', 'lw_later', 'lw_saved'] as $k) {
        $langs_ok = $langs_ok && !empty($labels[$k]);
    }
    $langs_ok = $langs_ok && !isset($labels['themetip_title']) && strpos($labels['lw_step'], '$n') !== false && strpos($labels['switchto'], '$look') !== false
        && strpos($labels['ws4'], 'Lumen') !== false && strpos($labels['ws4'], 'Cyber') !== false; // About: the two designs, not the old theme count
}
$check($langs_ok, 'designs: texts in English, Arabic and Persian (the old light theme tip is gone; About names both designs)');
$check(strpos($ui, 'lumen_text') === false && preg_match('~/\*\* Settings > Appearance:[^\n]*\*/\s*public function action_appearance\(\)~', $core_now) === 1,
    'designs: comments name the real functions (synapse_look::text, action_appearance)');

// Lumen speed: pictures instead of SVG blur filters, the window glass pre-rendered (no live full-screen blur)
$lumen_css = (string) file_get_contents("$skin/lumen.css");
$scenes_ok = true;
foreach (['blush', 'lagoon', 'dusk'] as $bg) {
    foreach (["$bg.webp", "$bg-glass.webp"] as $f) {
        $info = @getimagesize("$skin/assets/lumen/$f");
        $scenes_ok = $scenes_ok && $info && $info[2] === IMAGETYPE_WEBP && filesize("$skin/assets/lumen/$f") < 120000;
    }
}
$check($scenes_ok && !preg_match('~assets/lumen/\w+\.svg~', $lumen_css) && preg_match('~\.app-shell::after \{[^}]*var\(--scene-glass\)[^}]*\}~', $lumen_css)
    && !preg_match('~\.app-shell::after \{[^}]*backdrop-filter~', $lumen_css) && strpos($lumen_css, ':is(*) { scrollbar-color') === false,
    'Lumen speed: WebP scenes, pre-rendered window glass, no universal scrollbar rule');
$check(strpos($ui, 'function prefetchScenes()') !== false && strpos($ui, 'setTimeout(prefetchScenes, 2500)') !== false, 'Lumen speed: the other styles\' pictures load once the page has settled');

// Lumen background pictures: type check, newest five kept, ids only from the file names
require_once __DIR__ . '/../lib/synapse_background.php';
$bgdir = sys_get_temp_dir() . '/sm-bg-' . getmypid();
@mkdir($bgdir);
$jpg = base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/2wBDAQMDAwQDBAgEBAgQCwkLEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBD/wAARCAACAAIDAREAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAVAQEBAAAAAAAAAAAAAAAAAAAFCP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/ADIugU//2Q==');
$webp = base64_decode('UklGRh4AAABXRUJQVlA4TBEAAAAvAUAAAAdQl+oUvP+BiOh/AAA=');
$put = static function ($name, $bytes) use ($bgdir) { file_put_contents("$bgdir/$name", $bytes); return "$bgdir/$name"; };
$check(synapse_background::sniff($put('a', $jpg)) === 'jpg' && synapse_background::sniff($put('b', $webp)) === 'webp'
    && synapse_background::sniff($put('c', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')) === null
    && synapse_background::sniff($put('d', "\xFF\xD8\xFF<html><script>alert(1)</script>")) === null
    && synapse_background::sniff($put('e', 'RIFF' . "\0\0\0\0" . 'WEBP<script>')) === null
    && synapse_background::sniff($put('f', $jpg), 2) === 'jpg' && synapse_background::sniff($put('g', $webp), 1) === null,
    'background pictures: only real JPEG or WebP pictures within the size limit are taken');
array_map('unlink', glob("$bgdir/*"));
for ($i = 1; $i <= 7; $i++) {
    $id = sprintf('%010d', 1700000000 + $i) . 'abcdef0' . $i;
    file_put_contents("$bgdir/$id.webp", $webp);
    file_put_contents("$bgdir/$id.glass.webp", $webp);
}
file_put_contents("$bgdir/1700000099abcdef99.webp", $webp); // no glass copy: not a picture of the list
$gone = synapse_background::prune($bgdir);
$left = array_keys(synapse_background::items($bgdir));
$check(count($gone) === 2 && $gone[0] === '1700000001abcdef01' && count($left) === 5 && $left[4] === '1700000007abcdef07' && !is_file("$bgdir/1700000001abcdef01.glass.webp"),
    'background pictures: the newest five are kept, oldest removed with their glass copy');
$check(synapse_background::find($bgdir, '1700000007abcdef07') !== null && synapse_background::find($bgdir, '../1700000007abcdef07') === null
    && synapse_background::find($bgdir, '1700000007abcdef07.webp') === null && synapse_background::find($bgdir, '') === null,
    'background pictures: only ids of the user\'s own list are found (no paths)');
// review P6: an all-digit id (about 1 upload in 43) stays a string, never a JSON number above 2^53
array_map('unlink', glob("$bgdir/*"));
foreach (['170000000112345678', '1700000002abcdef02'] as $id) {
    file_put_contents("$bgdir/$id.webp", $webp);
    file_put_contents("$bgdir/$id.glass.webp", $webp);
}
$digit_gone = synapse_background::prune($bgdir, 1);
$check($digit_gone === ['170000000112345678'] && synapse_background::find($bgdir, '1700000002abcdef02') !== null
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_background.php'), "\$id = (string) \$item['id'];") !== false,
    'background pictures: all-digit ids stay strings in the list, in pruning and in the answer to the browser');
array_map('unlink', glob("$bgdir/*"));
@rmdir($bgdir);
$bg_src = (string) file_get_contents(__DIR__ . '/../lib/synapse_background.php');
$check(strpos($bg_src, "return synapse_core::demo_build();") !== false
    && substr_count($bg_src, '$this->plugin->require_post();') === 4 && strpos($bg_src, "Content-Security-Policy: default-src 'none'; sandbox") !== false
    && strpos($bg_src, "hash('sha256', (\$user->data['username']") !== false,
    'background pictures: off in the demo, changes need a token, files served sandboxed, folders tied to the account');
$bglangs = true;
foreach (['en_US', 'ar_SA', 'fa_IR'] as $l) {
    $labels = [];
    include __DIR__ . "/../localization/$l.inc";
    foreach (['ap_bg', 'ap_bg_help', 'ap_bg_default', 'ap_bg_upload', 'ap_bg_uploading', 'ap_bg_remove', 'ap_bg_use', 'ap_bg_err_demo', 'ap_bg_err_big', 'ap_bg_err_bad', 'ap_bg_err_gone', 'ap_bg_err_failed'] as $k) {
        $bglangs = $bglangs && !empty($labels[$k]);
    }
}
$check($bglangs && strpos($ui, 'function bgPrepare(file)') !== false && strpos($lumen_css, ':has(#synapseBg)) .template-credit') !== false,
    'background pictures: texts in English, Arabic and Persian; the credit line keeps its pill over any picture');

// schema migrations (CORE-001): fresh, repeated, legacy and failing databases
require_once __DIR__ . '/../lib/synapse_schema.php';
$sdir = sys_get_temp_dir() . '/smschema-' . bin2hex(random_bytes(4));
mkdir($sdir);
$tables = static function ($file) {
    return (new PDO('sqlite:' . $file))->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'synapse_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
};
$sdb = new synapse_selftest_db("$sdir/fresh.db");
$sdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$r1 = synapse_schema::migrate($sdb, "$sdir/fresh.db", $sdir);
$r2 = synapse_schema::migrate($sdb, "$sdir/fresh.db", $sdir);
$check($r1['ok'] && $r1['from'] === 0 && $r1['to'] === synapse_schema::LATEST && $r1['snapshot'] === null
    && $tables("$sdir/fresh.db") === ['synapse_admins', 'synapse_b2_mailboxes', 'synapse_b2_runs', 'synapse_b2_servers', 'synapse_cache', 'synapse_devices', 'synapse_events', 'synapse_factors', 'synapse_inbox', 'synapse_ratelimit', 'synapse_sendas', 'synapse_settings', 'synapse_vip']
    && synapse_schema::version($sdb) === synapse_schema::LATEST, 'schema: a fresh database gets every table and the current version');
$check($r2['ok'] && $r2['from'] === $r2['to'] && $r2['snapshot'] === null, 'schema: a second run changes nothing');
// an install from before 3.6: tables made lazily, with data, and no version row
$ldb = new synapse_selftest_db("$sdir/legacy.db");
$ldb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$ldb->query(sprintf(synapse_schema::TABLES['synapse_settings'], '`synapse_settings`'));
$ldb->query(sprintf(synapse_schema::TABLES['synapse_inbox'], '`synapse_inbox`'));
$ldb->query("INSERT INTO synapse_settings (k, v) VALUES ('admin_key', 'kept')");
$ldb->query("INSERT INTO synapse_inbox (identity_id, user_id, host) VALUES (7, 1, 'imap.example.org')");
$rl = synapse_schema::migrate($ldb, "$sdir/legacy.db", $sdir);
$check($rl['ok'] && $rl['to'] === synapse_schema::LATEST && count($tables("$sdir/legacy.db")) === count(synapse_schema::TABLES)
    && $ldb->fetch_assoc($ldb->query("SELECT v FROM synapse_settings WHERE k = 'admin_key'"))['v'] === 'kept'
    && $ldb->fetch_assoc($ldb->query('SELECT host FROM synapse_inbox WHERE identity_id = 7'))['host'] === 'imap.example.org',
    'schema: an install from before 3.6 keeps its rows and gets the missing tables');
// a database that cannot be written: no success is reported and the version stays
$ldb->query("VACUUM INTO '$sdir/ro.db'");
$rw = new PDO("sqlite:$sdir/ro.db");
$rw->exec("DELETE FROM synapse_settings WHERE k = 'schema_version'");
$rw->exec('DROP TABLE synapse_sendas');
$rw = null;
$ro = new class("$sdir/ro.db") {
    private $pdo;

    public function __construct($file)
    {
        $this->pdo = new PDO('sqlite:file:' . $file . '?mode=ro', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function query($sql, ...$args)
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);

        return $st;
    }

    public function fetch_assoc($st)
    {
        return $st->fetch(PDO::FETCH_ASSOC) ?: false;
    }

    public function table_name($table, $quoted = false)
    {
        return $quoted ? '`' . $table . '`' : $table;
    }
};
$rf = synapse_schema::migrate($ro, "$sdir/ro.db", $sdir);
$check(!$rf['ok'] && $rf['to'] === 0 && strpos((string) $rf['error'], 'migration to version 1 failed') === 0
    && !in_array('synapse_sendas', $tables("$sdir/ro.db"), true) && synapse_schema::version($ro) === 0,
    'schema: a failing migration reports the error, keeps the old version and claims nothing');
// the copy taken before a migration changes an existing install (newest three kept)
$snap = new ReflectionMethod('synapse_schema', 'snapshot');
$snap->setAccessible(true);
foreach ([1, 2, 3, 4] as $n) {
    touch("$sdir/before-migrate-v0-2026010{$n}-000000.db");
}
$name = $snap->invoke(null, $sdb, "$sdir/fresh.db", 1);
$copies = glob("$sdir/before-migrate-v*.db");
$check(is_file("$sdir/$name") && in_array('synapse_settings', $tables("$sdir/$name"), true) && count($copies) === 4 && in_array("$sdir/$name", $copies, true)
    && in_array("$sdir/before-migrate-v0-20260101-000000.db", $copies, true) && !in_array("$sdir/before-migrate-v0-20260102-000000.db", $copies, true),
    'schema: the copy before a migration is a readable database; the newest three and the oldest are kept');
// review P3: retries after a failure never push out the copy from before the first migration
foreach ([1, 2, 3, 4, 5] as $n) {
    touch("$sdir/before-migrate-v2-2026060{$n}-000000.db");
}
$name2 = $snap->invoke(null, $sdb, "$sdir/fresh.db", 2);
$copies = glob("$sdir/before-migrate-v*.db");
$check(count($copies) === 4 && in_array("$sdir/before-migrate-v0-20260101-000000.db", $copies, true) && in_array("$sdir/$name2", $copies, true),
    'schema: retries at a later version keep the oldest copy, the way back to the previous release');
// a failure recorded a moment ago is not repeated by a request that waited for the lock, and takes no new copy
$sdb->query('DELETE FROM synapse_settings WHERE k = ?', 'schema_version');
$sdb->query('INSERT INTO synapse_settings (k, v) VALUES (?, ?)', 'schema_version', '2');
$sdb->query('DELETE FROM synapse_settings WHERE k = ?', 'schema_error');
$sdb->query('INSERT INTO synapse_settings (k, v) VALUES (?, ?)', 'schema_error', json_encode(['time' => time(), 'version' => 2, 'error' => 'migration to version 3 failed: x']));
$before = count(glob("$sdir/before-migrate-v*.db"));
$rw = synapse_schema::migrate($sdb, "$sdir/fresh.db", $sdir, 300);
$rn = synapse_schema::migrate($sdb, "$sdir/fresh.db", $sdir);
$check(!$rw['ok'] && $rw['snapshot'] === null && $rw['error'] === 'migration to version 3 failed: x' && $before === count(glob("$sdir/before-migrate-v*.db"))
    && $rn['ok'] && $rn['to'] === synapse_schema::LATEST,
    'schema: a recent failure is not retried by requests that waited for it (no new copy); the command line retries at once');
array_map('unlink', glob("$sdir/*"));
rmdir($sdir);
$core_src = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check(strpos($core_src, "self::ensure_schema();\n") !== false && strpos((string) file_get_contents(__DIR__ . '/../admin/admin.php'), 'synapse_core::ensure_schema();') !== false
    && substr_count($core_src . file_get_contents(__DIR__ . '/../lib/synapse_inbox.php') . file_get_contents(__DIR__ . '/../lib/synapse_sendas.php'), 'CREATE TABLE') === 0
    // the Docker start script is in the repository, not in an installed copy
    && (!is_file($ep = __DIR__ . '/../../../../docker/entrypoint.sh') || strpos((string) file_get_contents($ep), 'plugins/synapse_core/bin/schema.php') !== false),
    'schema: webmail, the admin panel and the Docker start run the migrations; table definitions live only in synapse_schema');
$check(preg_match('/(?<![\\\\\w])synapse_schema::/', (string) file_get_contents(__DIR__ . '/../admin/admin.php') . file_get_contents(__DIR__ . '/../admin/views.php')) === 0,
    'schema: the admin panel (its own namespace) names the class from the global namespace');

// SEC-002: cookie default, installer hardening, admin address, demo shortcuts
$cfg_src = (string) file_get_contents(__DIR__ . '/../../../config/config.inc.php');
$inst_src = (string) file_get_contents(__DIR__ . '/../installer/installer.php');
$inst_js = (string) file_get_contents(__DIR__ . '/../installer/installer.js');
$adm_src = (string) file_get_contents(__DIR__ . '/../admin/admin.php');
$check(strpos($cfg_src, "\$config['session_samesite'] = 'Lax';") !== false, 'cookies: SameSite=Lax by default');
$check(strpos($inst_src, "(\$_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && in_array(\$_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)") !== false
    && strpos($inst_src, "if (\$GLOBALS['https_direct']) {") !== false && strpos($inst_src, "\$config['force_https'] = true;") !== false,
    'installer: X-Forwarded-Proto only from this machine; force_https written when the web server served https');
$check(strpos($inst_src, "if (\$p[2] !== '1' && !local_host(\$p[1])) {") !== false && strpos($inst_js, "(r.cert_ok || /^(localhost|127\\.0\\.0\\.1|::1)$/.test(host))") !== false,
    'installer: an unverified certificate only for a mail server on this machine (server and page)');
$check(strpos($inst_src, "purge_setup_sessions(\$ROOT . 'temp', 0);") !== false && strpos($inst_src, "purge_setup_sessions(\$ROOT . 'temp', 3 * 3600);") !== false
    && strpos($inst_src, "strpos((string) @file_get_contents(\$file, false, null, 0, 64), 'synapse_setup|') === 0") !== false
    && strpos($inst_src, "if (\$step !== null && preg_match(") !== false && strpos($inst_src, "</a>', null, true);") !== false,
    'installer: old setup sessions removed (all once locked), other sessions kept; the locked page shows no version');
$check(strpos($inst_src, "\$CANARIES = [\$CANARY, \$ROOT . 'temp/install-probe.txt', \$ROOT . 'logs/install-probe.txt', \$ROOT . 'config/install-probe.txt'];") !== false && strpos($inst_src, "['db', 'temp', 'logs', 'config']") !== false && strpos($inst_js, "probe.dataset.url.split(' ')") !== false
    && strpos($inst_src, "array_map('unlink', array_filter(\$CANARIES, 'is_file'));") !== false,
    'installer: the web exposure test covers db/, config/, temp/ and logs/ and removes its files');
$check(strpos($adm_src, "if (\$KEY === '') {\n    // the private address could not be written") !== false && strpos($adm_src, "|| \$KEY === ''") === false
    && strpos($adm_src, "note_origin(INSTALL_PATH) . \$base . 'admin/' . \$key") !== false
    && preg_match("/function admin_key\\(.*?\\n\\}/s", $adm_src, $ak) === 1 && strpos($ak[0], 'HTTP_HOST') === false,
    'admin: never answers without its private address; the address note never takes the host from the request');
$demo_files = '';
foreach (['synapse_core.php', 'lib/synapse_inbox.php', 'lib/synapse_sendas.php', 'lib/synapse_background.php', 'admin/admin.php'] as $f) {
    $demo_files .= file_get_contents(__DIR__ . '/../' . $f);
}
$check(substr_count($demo_files, "get('synapse_demo')") === 1 && substr_count($demo_files, 'demo_build()') >= 6
    && strpos($demo_files, "\$config->get('storage_driver') === 'demo'") !== false,
    'demo: fixed codes and skipped checks need the flag, the demo plugin and the sample-mail storage together');

// CORE-002..004: key ring, sm2 vault with owners, purpose keys, re-encryption, rotation, config and backup keys
require_once __DIR__ . '/../lib/synapse_keys.php';
$k1 = synapse_secret::new_key();
$k2 = synapse_secret::new_key();
$ring1 = synapse_secret::make_ring(['k1' => $k1], 'k1', 'legacy-des-key-24-chars!');
$ring12 = synapse_secret::make_ring(['k1' => $k1, 'k2' => $k2], 'k2', 'legacy-des-key-24-chars!');
$none = synapse_secret::make_ring([], '', 'legacy-des-key-24-chars!');
$v = synapse_secret::seal('JBSWY3DP', 'otp:7', $ring1);
$check(strpos($v, 'sm2:k1:') === 0 && synapse_secret::open($v, 'otp:7', $ring1) === 'JBSWY3DP' && synapse_secret::is_current($v, $ring1),
    'vault: sm2 round trip with the current key');
$check(synapse_secret::open($v, 'otp:8', $ring1) === null && synapse_secret::open($v, 'inbox:7', $ring1) === null,
    'vault: a value moved to another user or column does not open');
$check(synapse_secret::open(substr($v, 0, -3) . 'AA=', 'otp:7', $ring1) === null && synapse_secret::open(str_replace('sm2:k1:', 'sm2:k9:', $v), 'otp:7', $ring1) === null
    && synapse_secret::open($v, 'otp:7', synapse_secret::make_ring(['k1' => $k2], 'k1')) === null,
    'vault: a changed value, an unknown key id or another key is refused');
$old = synapse_secret::encrypt('pw-3.5', 'legacy-des-key-24-chars!');
$check(synapse_secret::open($old, 'inbox:7', $ring1) === 'pw-3.5' && !synapse_secret::is_current($old, $ring1)
    && strpos(synapse_secret::seal('x', 'inbox:7', $none), 'sm1:') === 0 && synapse_secret::open(synapse_secret::seal('x', 'inbox:7', $none), 'inbox:7', $none) === 'x',
    'vault: 3.5 values (sm1) still open; without a key ring new values keep the 3.5 format');
$check(synapse_secret::open($v, 'otp:7', $ring12) === 'JBSWY3DP' && !synapse_secret::is_current($v, $ring12) && strpos(synapse_secret::seal('y', 'otp:7', $ring12), 'sm2:k2:') === 0
    && synapse_secret::next_kid(['k1', 'k9', 'x3']) === 'k10' && count(synapse_secret::make_ring(['k1' => 'short', 'bad id' => $k1], 'k1')['keys']) === 0,
    'vault: after a rotation old values open and new ones use the new key; ids and key sizes are checked');
$pk = [synapse_secret::purpose_key('device', $ring1), synapse_secret::purpose_key('sendas-code', $ring1), synapse_secret::purpose_key('device', $ring12), synapse_secret::purpose_key('device', $none)];
$check(count(array_unique($pk)) === 4 && strlen($pk[0]) === 32 && !in_array(base64_decode($k1), $pk, true),
    'vault: device and Send As keys are separate, change with the current key, and are never the ring key itself');
// A1 (3.6.2): with the HMAC key, device and code keys stay the same across a rotation; the older keys are still listed
$kh = synapse_secret::new_key();
$ringH1 = synapse_secret::make_ring(['k1' => $k1], 'k1', 'legacy-des-key-24-chars!', $kh);
$ringH12 = synapse_secret::make_ring(['k1' => $k1, 'k2' => $k2], 'k2', 'legacy-des-key-24-chars!', $kh);
$pkH = synapse_secret::purpose_keys('device', $ringH12);
$check(synapse_secret::purpose_key('device', $ringH1) === synapse_secret::purpose_key('device', $ringH12) && $pkH[0] === synapse_secret::purpose_key('device', $ringH1)
    && !in_array($pkH[0], $pk, true) && in_array($pk[0], $pkH, true) && in_array($pk[2], $pkH, true) && in_array($pk[3], $pkH, true)
    && synapse_secret::purpose_key('device', $ringH1) !== synapse_secret::purpose_key('sendas-code', $ringH1)
    && $pk[0] === hash_hkdf('sha256', base64_decode($k1), 32, 'synapsemail-device-v2')
    && synapse_secret::make_ring(['k1' => $k1], 'k1', '', 'tooshort=')['hmac'] === null,
    'vault: the HMAC key keeps device and Send As keys across a rotation; keys of 3.6.0 and 3.6.1 are still tried');
$sec_a2 = (string) file_get_contents(__DIR__ . '/../lib/synapse_secret.php');
$check(strpos($sec_a2, "!isset((\$ring = self::ring())['keys'][\$m[1]])\n            && self::reload()") !== false && strpos($sec_a2, 'static $done = false;') !== false,
    'vault: a value on a key the request has not loaded yet reads the ring from the file again, once per request');
// re-encryption of every stored secret (sm1 to sm2), by compare-and-swap; unreadable values are left alone
$kdir = sys_get_temp_dir() . '/smkeys-' . bin2hex(random_bytes(4));
mkdir($kdir);
$kdb = new synapse_selftest_db("$kdir/k.db");
synapse_schema::migrate($kdb);
$kdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$leg = 'legacy-des-key-24-chars!';
$kdb->query('INSERT INTO users (user_id, preferences) VALUES (?, ?), (?, ?)', 7, serialize(['synapse_otp' => ['secret' => synapse_secret::encrypt('OTP7', $leg), 'last_step' => 3], 'x' => 1]), 8, serialize(['language' => 'en_US']));
$kdb->query("INSERT INTO synapse_sendas (identity_id, user_id, password) VALUES (1, 7, ?), (2, 7, 'sm1:garbage')", synapse_secret::encrypt('SMTP7', $leg));
$kdb->query('INSERT INTO synapse_inbox (identity_id, user_id, password) VALUES (1, 7, ?)', synapse_secret::encrypt('IMAP7', $leg));
$kdb->query("INSERT INTO synapse_admins (id, username, password_hash, totp_secret, recovery_codes, created_at) VALUES (1, 'root', 'h', ?, '[]', 0)", synapse_secret::encrypt('ADM1', $leg));
$r1 = synapse_keys::rekey_all($kdb, $ring1);
$r2 = synapse_keys::rekey_all($kdb, $ring1);
$one = static function ($sql) use ($kdb) { return $kdb->fetch_assoc($kdb->query($sql)); };
$prefs7 = unserialize($one('SELECT preferences FROM users WHERE user_id = 7')['preferences']);
$check($r1 === ['done' => 4, 'kept' => 0, 'failed' => 1] && $r2 === ['done' => 0, 'kept' => 4, 'failed' => 1]
    && synapse_secret::open($one('SELECT password FROM synapse_sendas WHERE identity_id = 1')['password'], 'sendas:7', $ring1) === 'SMTP7'
    && synapse_secret::open($one('SELECT password FROM synapse_inbox WHERE identity_id = 1')['password'], 'inbox:7', $ring1) === 'IMAP7'
    && synapse_secret::open($one('SELECT totp_secret FROM synapse_admins WHERE id = 1')['totp_secret'], 'admin:1', $ring1) === 'ADM1'
    && synapse_secret::open($prefs7['synapse_otp']['secret'], 'otp:7', $ring1) === 'OTP7' && $prefs7['synapse_otp']['last_step'] === 3 && $prefs7['x'] === 1
    && $one('SELECT password FROM synapse_sendas WHERE identity_id = 2')['password'] === 'sm1:garbage',
    'keys: every stored secret moves to the key ring once; other preferences and unreadable values are untouched');
$r3 = synapse_keys::rekey_all($kdb, $ring12);
$check($r3['done'] === 4 && synapse_secret::open($one('SELECT password FROM synapse_inbox WHERE identity_id = 1')['password'], 'inbox:1', $ring12) === null
    && synapse_secret::open($one('SELECT password FROM synapse_inbox WHERE identity_id = 1')['password'], 'inbox:7', synapse_secret::make_ring(['k2' => $k2], 'k2')) === 'IMAP7',
    'keys: a rotation re-encrypts everything with the new key, so the old key can be removed');
// config file: values written in place or appended, read back without running anything else; backup keys
$cf = "$kdir/synapse.inc.php";
file_put_contents($cf, "<?php\n\$config['des_key'] = 'abc';\n\$config['synapse_key_id'] = 'k0';\n");
$okw = synapse_keys::write_config($cf, ['synapse_keys' => ['k1' => $k1, 'k2' => $k2], 'synapse_key_id' => 'k2']);
$rc = synapse_keys::read_config($cf);
$bk = synapse_backup::backup_keys((string) file_get_contents($cf));
$check($okw && $rc['des_key'] === 'abc' && $rc['synapse_key_id'] === 'k2' && $rc['synapse_keys'] === ['k1' => $k1, 'k2' => $k2] && substr_count((string) file_get_contents($cf), 'synapse_key_id') === 1
    && $bk === ['synapse_keys' => ['k1' => $k1, 'k2' => $k2], 'synapse_key_id' => 'k2']
    && synapse_backup::backup_keys("<?php\n\$config['synapse_keys'] = ['k1' => 'tooshort='];\n\$config['synapse_key_id'] = 'k1';\n") === null,
    'keys: the config gets one line per value; a backup gives back only a complete, well-formed key ring');
$bkh = synapse_backup::backup_keys((string) file_get_contents($cf) . "\$config['synapse_hmac_key'] = '{$kh}';\n");
$check(($bkh['synapse_hmac_key'] ?? null) === $kh && !isset($bk['synapse_hmac_key'])
    && !isset(synapse_backup::backup_keys((string) file_get_contents($cf) . "\$config['synapse_hmac_key'] = 'bad';\n")['synapse_hmac_key']),
    'keys: a backup carries the HMAC key when it has a well-formed one');
// A11: an error from a migration this version does not have (an update that failed and was undone) is cleared
$a11dir = sys_get_temp_dir() . '/sma11-' . bin2hex(random_bytes(4));
mkdir($a11dir);
$a11 = new synapse_selftest_db("$a11dir/a.db");
$a11->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
synapse_schema::migrate($a11);
$a11->query("DELETE FROM synapse_settings WHERE k = 'schema_error'");
$a11->query("INSERT INTO synapse_settings (k, v) VALUES ('schema_error', ?)", json_encode(['time' => time(), 'version' => synapse_schema::LATEST, 'error' => 'migration to version ' . (synapse_schema::LATEST + 1) . ' failed']));
$a11r = synapse_schema::migrate($a11);
$a11e = $a11->fetch_assoc($a11->query("SELECT v FROM synapse_settings WHERE k = 'schema_error'"));
$core_a11 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check($a11r['ok'] && (string) ($a11e['v'] ?? '') === ''
    && strpos($core_a11, "if ((string) self::setting('schema_error') !== '') {\n                self::set_setting('schema_error', '');") !== false,
    'schema: an error left by an undone update for a migration this version does not have is cleared, so the next update can finish');
array_map('unlink', glob("$a11dir/*"));
rmdir($a11dir);
array_map('unlink', glob("$kdir/*"));
rmdir($kdir);
$secret_users = '';
foreach (['synapse_core.php', 'lib/synapse_sendas.php', 'lib/synapse_inbox.php', 'admin/admin.php', '../synapse_demo/synapse_demo.php'] as $f) {
    $secret_users .= file_get_contents(__DIR__ . '/../' . $f);
}
$check(strpos($secret_users, "get_crypto_key('des_key')") === false && strpos($secret_users, 'synapse_secret::encrypt(') === false && strpos($secret_users, 'synapse_secret::decrypt(') === false
    && strpos($cfg_src = (string) file_get_contents(__DIR__ . '/../../../config/config.inc.php'), "\$config['cipher_method'] = 'AES-256-GCM';") !== false
    && strpos($inst_src = (string) file_get_contents(__DIR__ . '/../installer/installer.php'), 'for ($i = 0; $i < 32; $i++)') !== false
    && strpos($inst_src, "synapse_secret::seal(\$S['admin']['totp'], 'admin:' . \$id, \$ring)") !== false,
    'keys: des_key is only Roundcube\'s (AES-256-GCM, 32 characters for new installs); SynapseMail code uses the key ring');

// CORE-005: a reinstall keeps the stored secrets with the previous keys, or starts over only when confirmed
$inst_now = (string) file_get_contents(__DIR__ . '/../installer/installer.php');
$check(strpos($inst_now, "\$KEEP_FILE = \$ROOT . 'config/synapse.inc.php.keep';") !== false
    && strpos($inst_now, "['total'] > 0 && !\$keep['keys'] && empty(\$_POST['start_over'])") !== false
    && strpos($inst_now, "\$out['keys'] = \$old && \$out['opened'] > 0 ? \$old : null;") !== false
    && strpos($inst_now, "hash_equals(\$S['keep'], hash('sha256', (string) @file_get_contents(\$KEEP_FILE)))") !== false
    && strpos($inst_now, "@unlink(\$KEEP_FILE); // its keys are in the new config now") !== false
    && strpos($inst_now, "\$des_key = \$kept['des_key'];") !== false,
    'reinstall: previous keys are reused only when they open stored secrets; otherwise a start over must be confirmed');
// classes used inside the admin and installer namespaces must be imported or written with a leading backslash
$ns_ok = true;
foreach (['admin/admin.php', 'admin/views.php', 'installer/installer.php'] as $f) {
    $src = (string) file_get_contents(__DIR__ . '/../' . $f);
    preg_match_all('/^use ([a-z_]+);/m', $src, $uses);
    preg_match_all('/(?<![\\\\\w$>:])(synapse_[a-z_]+|rcube_[a-z_]+|rcmail_[a-z_]+)::/', $src, $calls);
    $missing = array_diff(array_unique($calls[1]), $uses[1]);
    if ($missing) {
        $ns_ok = false;
        echo "     $f: " . implode(', ', $missing) . "\n";
    }
}
$check($ns_ok, 'admin and installer: every SynapseMail and Roundcube class is imported into their namespace');

// CORE-010a: trusted devices in a table (listed, removable), revoked by a passcode or password change
$core_dev = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$dev_src = (string) file_get_contents(__DIR__ . '/../lib/synapse_devices.php');
$ui_dev = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$check(isset(synapse_schema::TABLES['synapse_devices']) && synapse_schema::LATEST >= 2
    && strpos($dev_src, "hash_hmac('sha256', (string) \$token, synapse_secret::purpose_key('device'))") !== false
    && strpos($core_dev, 'device_sig') === false && strpos($core_dev, 'synapse_devices::trust(') !== false && strpos($core_dev, 'synapse_devices::verified_within(') !== false,
    'devices: the cookie holds a random token, the table only its keyed hash; the 3.5 signed cookie is gone');
$keys_a1 = (string) file_get_contents(__DIR__ . '/../lib/synapse_keys.php');
$inst_a1 = (string) file_get_contents(__DIR__ . '/../installer/installer.php');
$check(substr_count($dev_src, 'self::find($db, $uid, $token)') === 3 && strpos($dev_src, "synapse_secret::purpose_keys('device')") !== false
    && strpos($dev_src, 'UPDATE {$t} SET `id` = ? WHERE `id` = ? AND `user_id` = ?') !== false
    && strpos($dev_src, 'DELETE FROM {$t} WHERE `id` = ? AND `user_id` = ?", $new, $uid)') !== false
    && strpos($keys_a1, "\$add['synapse_hmac_key'] = synapse_secret::new_key();") !== false
    && preg_match('/\$lock = self::lock\(!\$has_ring, \$opened\);\s*if \(!\$lock\) \{\s*if \(!\$opened\) \{\s*rcube::write_log\(\'errors\'/', $keys_a1) === 1
    && strpos($inst_a1, "\$hmac = \$kept['hmac'] ?? \$hmac;") !== false && strpos($inst_a1, "\$config['synapse_hmac_key'] = \" . var_export(\$hmac, true)") !== false,
    'devices: a device hashed with an older key is found and moved to the current id; installs and reinstalls keep an HMAC key; an unopenable key lock is logged');
$check(substr_count($core_dev, 'synapse_devices::remove(') >= 4
    && strpos($core_dev, "synapse_devices::end_sessions(\$db, \$uid, session_id())") !== false
    && preg_match('/function action_device_remove\(\)\s*\{\s*\$this->require_post\(\);/', $core_dev) === 1
    && strpos($core_dev, "'stepup', 'device-remove'") !== false,
    'devices: a new passcode, a removed or forgotten passcode and a password change remove devices; the password change also ends other sessions');
$devlangs = true;
foreach (['en_US', 'ar_SA', 'fa_IR'] as $l) {
    $labels = [];
    include __DIR__ . "/../localization/$l.inc";
    foreach (['trusteddevices_caps', 'devices_intro', 'devices_none', 'device_current', 'device_lastused', 'device_remove', 'device_removeothers', 'device_removed'] as $k) {
        $devlangs = $devlangs && !empty($labels[$k]);
    }
}
$check($devlangs && strpos($ui_dev, 'function devicesCard()') !== false && strpos($ui_dev, "api('device-remove'") !== false,
    'devices: Settings > Security lists and removes them, in English, Arabic and Persian');

// CORE-010b (N9): the 2FA record in its own table, changed only by compare-and-swap; migrated out of the preferences
$fdir = sys_get_temp_dir() . '/smfac-' . bin2hex(random_bytes(4));
mkdir($fdir);
$fdb = new synapse_selftest_db("$fdir/f.db");
$fdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$fdb->query('INSERT INTO users (user_id, preferences) VALUES (?, ?), (?, ?)', 1, serialize(['synapse_otp' => ['secret' => 'sm1:x', 'recovery' => ['h1', 'h2'], 'last_step' => 9], 'language' => 'fa_IR']),
    2, serialize(['synapse_pin' => ['hash' => 'p']]));
synapse_schema::migrate($fdb);
$f1 = synapse_factors::get($fdb, 1);
$p1 = unserialize($fdb->fetch_assoc($fdb->query('SELECT preferences FROM users WHERE user_id = 1'))['preferences']);
$check($f1 && $f1['data']['secret'] === 'sm1:x' && $f1['data']['last_step'] === 9 && !isset($p1['synapse_otp']) && $p1['language'] === 'fa_IR' && synapse_factors::get($fdb, 2) === null,
    'factors: migration 3 moves each 2FA record out of the preferences and keeps the other preferences');
$won = [synapse_factors::create($fdb, 2, ['secret' => 'a']), synapse_factors::create($fdb, 2, ['secret' => 'b'])];
$check($won === [true, false] && synapse_factors::get($fdb, 2)['data']['secret'] === 'a', 'factors: of two enrolments only the first is stored');
// a parallel change between read and write makes the change run again on the new record
$B2 = new synapse_selftest_db("$fdir/f.db");
$runs = 0;
$res = synapse_factors::change($fdb, 1, static function (array $d) use (&$runs, $B2) {
    $runs++;
    if ($runs === 1) {
        $B2->query('UPDATE synapse_factors SET data = ? WHERE user_id = 1', json_encode(['secret' => 'sm1:x', 'recovery' => ['h2'], 'last_step' => 10]));
    }
    if ($d['last_step'] >= 10) {
        return null; // the time step was used by the parallel request
    }
    $d['last_step'] = 10;

    return $d;
});
$check($res === null && $runs === 2 && synapse_factors::get($fdb, 1)['data']['recovery'] === ['h2'],
    'factors: a code used by a parallel request is refused, and its change is not overwritten');
$check(synapse_factors::change($fdb, 2, static function () { return false; }) === ['data' => null] && synapse_factors::get($fdb, 2) === null
    && synapse_factors::users($fdb) === [1], 'factors: 2FA can be removed; the admin list reads the table');
// review P2: a record whose row could not be stored stays in the preferences, and the migration stops for a retry
$g = new synapse_selftest_db("$fdir/g.db");
$g->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$g->query('INSERT INTO users (user_id, preferences) VALUES (?, ?)', 3, serialize(['synapse_otp' => ['secret' => 'sm1:y', 'recovery' => [], 'last_step' => 1]]));
synapse_schema::table($g, 'synapse_factors');
$g->query('CREATE TRIGGER lose BEFORE INSERT ON synapse_factors WHEN NEW.user_id = 3 BEGIN SELECT RAISE(IGNORE); END');
$m1 = synapse_schema::migrate($g);
$p3 = unserialize($g->fetch_assoc($g->query('SELECT preferences FROM users WHERE user_id = 3'))['preferences']);
$f3a = synapse_factors::get($g, 3);
$g->query('DROP TRIGGER lose');
$m2 = synapse_schema::migrate($g);
$p3b = unserialize($g->fetch_assoc($g->query('SELECT preferences FROM users WHERE user_id = 3'))['preferences']);
$check(!$m1['ok'] && $m1['to'] === 2 && ($p3['synapse_otp']['secret'] ?? '') === 'sm1:y' && $f3a === null
    && $m2['ok'] && $m2['to'] === synapse_schema::LATEST && !isset($p3b['synapse_otp']) && synapse_factors::get($g, 3)['data']['secret'] === 'sm1:y',
    'factors: a record that could not be stored stays in the preferences, the migration stops, and the retry moves it');
unset($g);
array_map('unlink', glob("$fdir/*"));
rmdir($fdir);
$core_f = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
// review P1: before migration 3 the 3.5 record is kept, and sign-in with it fails closed instead of skipping the code
$check(strpos($core_f, "if ((int) self::setting('schema_version') >= 3) {\n            unset(\$args['old']['synapse_otp'], \$args['prefs']['synapse_otp']);") !== false
    && strpos($core_f, "} elseif (\$this->otp_unmoved()) {") !== false
    && strpos($core_f, "'message' => \$this->gettext('otp_paused')") !== false,
    'factors: until migration 3 has run, the 3.5 record stays in the preferences and its sign-in is refused, not waved through');
$check(strpos($core_f, "config->get('synapse_otp')") === false && strpos($core_f, "\$this->add_hook('preferences_update', [\$this, 'preferences_update']);") !== false
    && strpos($core_f, "unset(\$args['old']['synapse_otp'], \$args['prefs']['synapse_otp']);") !== false
    && strpos((string) file_get_contents(__DIR__ . '/../../synapse_demo/synapse_demo.php'), 'synapse_factors::create(') !== false,
    'factors: core saves take SynapseMail state fresh from the database and never write the 2FA record back');

// CORE-013 (L12): cached lookups in their own table with an expiry, out of synapse_settings
$cdir = sys_get_temp_dir() . '/smcache-' . bin2hex(random_bytes(4));
mkdir($cdir);
$cdb = new synapse_selftest_db("$cdir/c.db");
$cdb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
synapse_schema::migrate($cdb);
// as before 3.6: cache rows among the real settings, and the version just before the cache
$cdb->query("UPDATE synapse_settings SET v = '3' WHERE k = 'schema_version'");
$cdb->query('DROP TABLE synapse_cache');
$cdb->query("INSERT INTO synapse_settings (k, v) VALUES ('mc:abc', '{\"time\":1}'), ('deliv:example.org', '{\"score\":90}'), ('2fa_policy', 'required')");
$rm = synapse_schema::migrate($cdb, "$cdir/c.db");
$left = $cdb->query("SELECT k FROM synapse_settings WHERE k NOT LIKE 'schema_%' ORDER BY k")->fetchAll(PDO::FETCH_COLUMN);
$check($rm['ok'] && $rm['to'] >= 4 && $left === ['2fa_policy'] && synapse_cache::get($cdb, 'deliv:example.org') === '{"score":90}' && synapse_cache::get($cdb, 'mc:abc') === '{"time":1}',
    'cache: migration 4 moves lookups out of the settings and keeps the real settings');
synapse_cache::set($cdb, 'old', 'x', -10);
synapse_cache::set($cdb, 'new', 'y', 60);
// (set() itself purges now and then, so the count purge() returns is not checked, only that the row is gone)
$check(synapse_cache::get($cdb, 'old') === null && synapse_cache::get($cdb, 'new') === 'y' && synapse_cache::purge($cdb) >= 0
    && $cdb->fetch_assoc($cdb->query("SELECT COUNT(*) AS n FROM synapse_cache WHERE k = 'old'"))['n'] == 0
    && synapse_cache::get($cdb, 'new') === 'y',
    'cache: expired rows are not returned and are removed');
array_map('unlink', glob("$cdir/*"));
rmdir($cdir);
$cache_users = (string) file_get_contents(__DIR__ . '/../admin/admin.php') . file_get_contents(__DIR__ . '/../admin/views.php') . file_get_contents(__DIR__ . '/../lib/synapse_mailconfig.php');
$check(preg_match("/setting\\('(mc|deliv):/", $cache_users) === 0, 'cache: no code writes lookups into synapse_settings any more');

// CORE-007: a backup unpacks only up to a size limit (N7); a malformed key in it is refused before anything changes (R14)
$bdir = sys_get_temp_dir() . '/smbk7-' . bin2hex(random_bytes(4));
mkdir($bdir);
$bp = new PDO("sqlite:$bdir/a.db");
$bp->exec('CREATE TABLE users (user_id integer primary key, preferences text)');
$bp = null;
file_put_contents("$bdir/a.cfg", "<?php\n\$config['des_key'] = 'AAAAAAAAAAAAAAAAAAAAAAAA';\n");
[$bfile, $bkey] = synapse_backup::create("$bdir/a.db", "$bdir/a.cfg", 'test');
$too_big = false;
try { synapse_backup::open($bfile, $bkey, 1000); } catch (RuntimeException $e) { $too_big = strpos($e->getMessage(), 'unpacks to more than') !== false; }
$check($too_big && is_array(synapse_backup::open($bfile, $bkey)), 'backup: unpacking stops at the size limit; a normal backup opens');
$bad = synapse_backup::open($bfile, $bkey);
$bad['config'] = base64_encode("<?php\n\$config['des_key'] = 'short';\n");
copy("$bdir/a.db", "$bdir/b.db");
$bsum = md5_file("$bdir/b.db");
$key_refused = false;
try { synapse_backup::restore($bad, "$bdir/b.db", "$bdir/a.cfg"); } catch (RuntimeException $e) { $key_refused = strpos($e->getMessage(), 'Nothing was changed') !== false; }
$check($key_refused && md5_file("$bdir/b.db") === $bsum && !glob("$bdir/before-restore-*"), 'backup: a malformed encryption key is refused before the database is touched');
array_map('unlink', glob("$bdir/*"));
rmdir($bdir);

// CORE-006: a restore brings back data, not the old install's state; tables the backup lacks end up empty; the newest
// three copies from before a restore are kept
$rdir6 = sys_get_temp_dir() . '/smrst6-' . bin2hex(random_bytes(4));
mkdir($rdir6);
$old35 = new PDO("sqlite:$rdir6/old.db");
$old35->exec('CREATE TABLE users (user_id integer primary key, username text, preferences text)');
$old35->exec("INSERT INTO users VALUES (1, 'u1', 'a:0:{}')");
$old35->exec('CREATE TABLE synapse_settings (k varchar(64) PRIMARY KEY, v text NOT NULL)');
$old35->exec("INSERT INTO synapse_settings VALUES ('2fa_policy', 'required'), ('update_finish', '{\"to\":\"9.9\"}'), ('keys_kid', 'k7'), ('schema_error', 'x')");
$old35 = null;
file_put_contents("$rdir6/old.cfg", "<?php\n\$config['des_key'] = 'AAAAAAAAAAAAAAAAAAAAAAAA';\n");
[$f6, $k6] = synapse_backup::create("$rdir6/old.db", "$rdir6/old.cfg", '3.5.7');
// this server: migrated, with a 2FA record the backup does not know
$live6 = new synapse_selftest_db("$rdir6/live.db");
$live6->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `username` text, `preferences` text)');
$live6->query('CREATE TABLE session (`sess_id` varchar(128) PRIMARY KEY, `changed` datetime, `ip` varchar(40), `vars` text)');
synapse_schema::migrate($live6);
$live6->query("INSERT INTO users (user_id, username, preferences) VALUES (1, 'u1', 'a:0:{}')");
synapse_factors::create($live6, 1, ['secret' => 'sm2:k1:x']);
$live6 = null;
foreach (['20260101', '20260102', '20260103', '20260104'] as $d) {
    touch("$rdir6/before-restore-$d-000000.db");
}
file_put_contents("$rdir6/live.cfg", "<?php\n\$config['des_key'] = 'BBBBBBBBBBBBBBBBBBBBBBBB';\n");
synapse_backup::restore(synapse_backup::open($f6, $k6), "$rdir6/live.db", "$rdir6/live.cfg");
$after6 = new PDO("sqlite:$rdir6/live.db");
$set6 = $after6->query('SELECT k FROM synapse_settings ORDER BY k')->fetchAll(PDO::FETCH_COLUMN);
$check($after6->query('SELECT COUNT(*) FROM synapse_factors')->fetchColumn() == 0 && $set6 === ['2fa_policy'] && count(glob("$rdir6/before-restore-*.db")) === 4
    && is_file("$rdir6/before-restore-20260101-000000.db") && !is_file("$rdir6/before-restore-20260102-000000.db"),
    'restore: tables the backup lacks are emptied; the old install state does not come back; the newest three copies and the oldest are kept');
$after6 = null;
array_map('unlink', glob("$rdir6/*"));
rmdir($rdir6);

// CORE-012: bounded security events; every log line is an event; the hook carries each event
$edir = sys_get_temp_dir() . '/smev-' . bin2hex(random_bytes(4));
mkdir($edir);
$edb = new synapse_selftest_db("$edir/e.db");
$edb->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
synapse_schema::migrate($edb);
$k1 = synapse_events::record($edb, 'otp', 'authenticator 2FA turned on', 7, '192.0.2.1');
$k2 = synapse_events::record($edb, 'nonsense', 'x', 7);
for ($i = 0; $i < 30; $i++) {
    synapse_events::record($edb, 'signin', "signed in $i", 8);
}
$edb->query('UPDATE synapse_events SET time = ? WHERE detail = ?', time() - 100 * 86400, 'x');
$pruned = synapse_events::prune($edb, 90, 20);
$left = (int) $edb->fetch_assoc($edb->query('SELECT COUNT(*) AS n FROM synapse_events'))['n'];
$mine = synapse_events::latest($edb, 8, 5);
$check($k1 === 'otp' && $k2 === 'general' && $left === 20 && $pruned === 12 && count($mine) === 5 && $mine[0]['detail'] === 'signed in 29',
    'events: stored with a known kind, pruned by age and to the newest rows, listed per user newest first');
$check(synapse_events::kind_of('sendas: x added by y') === 'sendas' && synapse_events::kind_of('password changed for y') === 'password'
    && synapse_events::kind_of('user a opened the inbox of b') === 'inbox' && synapse_events::kind_of('something else') === 'general',
    'events: existing security log lines get their kind');
array_map('unlink', glob("$edir/*"));
rmdir($edir);
$core_ev = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check(strpos($core_ev, "exec_hook('synapse_security_event'") !== false && strpos($core_ev, "self::event(\$kind ?? synapse_events::kind_of(\$message), \$message);") !== false
    && strpos($core_ev, "self::event('signin',") !== false && strpos($core_ev, "self::event('signin_failed',") !== false
    && strpos((string) file_get_contents(__DIR__ . '/../admin/admin.php'), "synapse_core::event('admin',") !== false,
    'events: sign-ins, failed sign-ins, factor changes and admin actions are recorded and passed to the hook');

// CORE-013: capabilities (what this host can do) and the features that need them
$caps = synapse_capabilities::probe('3.26.0', '', 0);
$caps2 = synapse_capabilities::probe('3.45.1', '', time() - 3600);
$check(!$caps['sqlite']['ok'] && $caps2['sqlite']['ok'] && !$caps['cron']['ok'] && $caps2['cron']['ok'] && $caps['php']['ok']
    && $caps['managesieve']['ok'] === false && $caps['managesieve']['detail'] === 'no mail server set'
    && count(array_diff(array_keys(synapse_capabilities::LABELS), array_keys($caps))) === 0,
    'capabilities: SQLite version, scheduled tasks and network probes are judged; every capability has a label');
$check(synapse_capabilities::host('ssl://mail.example.com:993') === 'mail.example.com' && synapse_capabilities::host('tls://[2001:db8::1]:143') === '2001:db8::1'
    && synapse_capabilities::host('mail.example.com') === 'mail.example.com' && synapse_capabilities::host('ssl://bad host') === ''
    && synapse_capabilities::needed_by('zip') === ['updates'] && synapse_capabilities::needed_by('gd') === [],
    'capabilities: the mail server host is read from the setting; each capability names the features that need it');

// CORE-011: the user's own sessions and "sign out everywhere else"
$core11 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$dev11 = (string) file_get_contents(__DIR__ . '/../lib/synapse_devices.php');
$ui11 = (string) file_get_contents(__DIR__ . '/../../../skins/synapse/ui.js');
$lang11 = true;
foreach (['en_US', 'ar_SA', 'fa_IR'] as $l) {
    $labels = [];
    include __DIR__ . "/../localization/$l.inc";
    foreach (['sessions_caps', 'sessions_intro', 'session_current', 'session_unknown', 'session_lastactive', 'session_end', 'session_endothers', 'session_ended'] as $k) {
        $lang11 = $lang11 && !empty($labels[$k]);
    }
}
$check($lang11 && preg_match('/function action_session_end\(\)\s*\{\s*\$this->require_post\(\);/', $core11) === 1
    && strpos($core11, "'device-remove', 'session-end'] as \$action") !== false
    && strpos($dev11, "(string) \$sid !== (string) \$current_sid && hash_equals(self::session_ref(\$sid), (string) \$ref)") !== false
    && strpos($dev11, "synapse_secret::purpose_key('session-ref')") !== false && strpos($ui11, 'function sessionsCard()') !== false,
    'sessions: listed by a keyed short id (never the session id), ended one by one or all others, never this one; three languages');

// CORE-017 and CORE-019: plugins the admin adds survive updates; a required plugin that is missing stops sign-in
$pdir = sys_get_temp_dir() . '/smplug-' . bin2hex(random_bytes(4));
mkdir($pdir);
copy(__DIR__ . '/../../../config/config.inc.php', "$pdir/config.inc.php");
file_put_contents("$pdir/synapse.inc.php", "<?php\n\$config['synapse_plugins_extra'] = ['managesieve', 'synapse_core', '../evil', 'Bad-Name'];\n");
$plugcfg = (static function ($file) { $config = []; include $file; return $config; })("$pdir/config.inc.php");
array_map('unlink', glob("$pdir/*"));
rmdir($pdir);
$core17 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check(end($plugcfg['plugins']) === 'managesieve' && count(array_keys($plugcfg['plugins'], 'synapse_core', true)) === 1 && !in_array('../evil', $plugcfg['plugins'], true)
    && !in_array('Bad-Name', $plugcfg['plugins'], true),
    'plugins: extra plugins from synapse.inc.php are added once, after the shipped ones; odd names are ignored');
$check(preg_match('/public function authenticate\(\$args\)\s*\{\s*if \(\$missing = self::missing_plugins\(\)\) \{/', $core17) === 1
    && strpos($core17, "\$args['abort'] = true;") !== false && strpos((string) @file_get_contents(__DIR__ . '/../../../../docker/entrypoint.sh') ?: 'ln -sfn "$D/plugins/$name"', 'ln -sfn "$D/plugins/$name"') !== false,
    'plugins: sign-in is refused while a required plugin is not loaded; Docker links /data/plugins');

// CORE-020: scheduled tasks from the command line, one run at a time, each with a time budget, and a heartbeat
$tasks_src = (string) file_get_contents(__DIR__ . '/../bin/tasks.php');
$check(strpos($tasks_src, "if (PHP_SAPI !== 'cli') {") !== false && strpos($tasks_src, 'flock($lock, LOCK_EX | LOCK_NB)') !== false
    && strpos($tasks_src, 'microtime(true) - $start + $budget > TOTAL_BUDGET') !== false && strpos($tasks_src, "synapse_core::set_setting('cron_last', (string) time());") !== false
    && count(array_intersect(['schema', 'cache', 'events', 'devices', 'sessions', 'update_check'], array_map(static function ($m) { return $m; }, preg_match_all("/^    '([a-z_]+)' => \[\d+,/m", $tasks_src, $tm) ? $tm[1] : []))) === 6,
    'tasks: command line only, one run at a time, time budgets, heartbeat; schema, purges and the update check');

// docs and requirements match the code (4.0 review, section 3); Roundcube's schema is updated after a manual update
$core_d = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$inst_d = (string) file_get_contents(__DIR__ . '/../installer/installer.php');
$check(strpos($core_d, "self::ensure_schema();\n        self::ensure_roundcube_schema();") !== false && strpos($core_d, "self::set_setting('roundcube_version', RCMAIL_VERSION);") !== false
    && strpos($inst_d, "'sodium' => 'Signed updates from the admin panel'") !== false
    && strpos((string) file_get_contents(__DIR__ . '/../../../public_html/.htaccess'), 'static.php/skins/synapse/assets/synapse-cyber-logo.svg') !== false
    && is_file(__DIR__ . '/../../../skins/synapse/assets/synapse-cyber-logo.svg'),
    'manual updates also update Roundcube\'s database; the installer checks sodium; the favicon address exists');

// CORE-018: SynapseMail tables for MySQL and PostgreSQL as well as SQLite
$fakedb = static function ($provider) {
    return new class($provider) {
        public $db_provider;
        public function __construct($p) { $this->db_provider = $p; }
        public function table_name($t, $q = false) { return $q ? "`$t`" : $t; }
    };
};
$my = synapse_schema::ddl($fakedb('mysql'), 'synapse_events');
$pg = synapse_schema::ddl($fakedb('postgres'), 'synapse_admins');
$lite = synapse_schema::ddl($fakedb('sqlite'), 'synapse_events');
$check(strpos($my, 'AUTO_INCREMENT PRIMARY KEY') !== false && stripos($my, "text NOT NULL DEFAULT ''") === false && stripos(synapse_schema::ddl($fakedb('mysql'), 'synapse_inbox'), "text NOT NULL DEFAULT ''") === false && substr($my, -strlen(' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) === ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    && strpos($pg, 'SERIAL PRIMARY KEY') !== false && strpos($pg, 'AUTOINCREMENT') === false && strpos($lite, 'INTEGER PRIMARY KEY AUTOINCREMENT') !== false
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_factors.php'), "ON CONFLICT DO NOTHING") !== false,
    'tables: MySQL and PostgreSQL get their own auto-increment and insert-if-missing; SQLite is unchanged');
// review M-R5: MySQL tables have DYNAMIC rows (a key over varchar(255) utf8mb4 needs them where COMPACT is the default),
// and the VIP table is made once per request
$myvip = synapse_schema::ddl($fakedb('mysql'), 'synapse_vip');
$check(strpos($myvip, 'PRIMARY KEY (`user_id`, `email`)') !== false && substr($myvip, -strlen(' ROW_FORMAT=DYNAMIC ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) === ' ROW_FORMAT=DYNAMIC ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    && strpos(synapse_schema::ddl($fakedb('postgres'), 'synapse_vip'), 'ROW_FORMAT') === false && strpos(synapse_schema::ddl($fakedb('sqlite'), 'synapse_vip'), 'ROW_FORMAT') === false
    && strpos((string) file_get_contents(__DIR__ . '/../lib/synapse_vip.php'), "if (!\$ready) {\n            synapse_schema::table(\$db, 'synapse_vip');") !== false,
    'M-R5: MySQL tables are made with DYNAMIC rows (the VIP key fits on servers that default to COMPACT); the VIP table is made once per request');

// an install from before 3.6 (schema version 0, with users) gets a database copy before its first migration
$sdir2 = sys_get_temp_dir() . '/smsnap0-' . bin2hex(random_bytes(4));
mkdir($sdir2);
$s0 = new synapse_selftest_db("$sdir2/old.db");
$s0->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$s0->query("INSERT INTO users (user_id, preferences) VALUES (1, 'a:0:{}')");
$r0 = synapse_schema::migrate($s0, "$sdir2/old.db", $sdir2);
$f0 = new synapse_selftest_db("$sdir2/fresh.db");
$f0->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
$rf0 = synapse_schema::migrate($f0, "$sdir2/fresh.db", $sdir2);
$check($r0['ok'] && $r0['from'] === 0 && is_string($r0['snapshot']) && is_file("$sdir2/{$r0['snapshot']}") && $rf0['snapshot'] === null,
    'schema: a 3.5 install with users gets a copy before its first migration; a new empty database does not');
array_map('unlink', glob("$sdir2/*"));
rmdir($sdir2);

// the sign-in title: the product name becomes the service name once, a title that has it stays as it is
$core_t = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check(strpos($core_t, "strpos(\$m[0], \$want . '</title>') === false ? str_replace(\$default . '</title>', \$want . '</title>', \$m[0]) : \$m[0]") !== false,
    'sign-in title: "Welcome to <service>" is set once, never doubled');

// K1 (review): a row changed between read and write is read again, never counted done while it holds the old key;
// rotation keeps every key a stored value still uses
$kdir2 = sys_get_temp_dir() . '/smk1-' . bin2hex(random_bytes(4));
mkdir($kdir2);
$k1db = new class("$kdir2/k.db") {
    public $db_provider = 'sqlite';
    public $race = null;
    private $pdo;
    public function __construct($f) { $this->pdo = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
    public function query($sql, ...$a)
    {
        if ($this->race && strpos($sql, 'UPDATE `synapse_factors` SET `data`') === 0) {
            $fn = $this->race;
            $this->race = null;
            $fn($this->pdo); // a parallel request uses up a time step right now
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($a);

        return $st;
    }
    public function fetch_assoc($st) { return $st->fetch(PDO::FETCH_ASSOC) ?: false; }
    public function affected_rows($st) { return $st->rowCount(); }
    public function table_name($t, $q = false) { return $q ? "`$t`" : $t; }
    public function is_error($r = null) { return false; }
};
$k1db->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
synapse_schema::migrate($k1db);
$kA = synapse_secret::new_key();
$kB = synapse_secret::new_key();
$ringA = synapse_secret::make_ring(['k1' => $kA], 'k1');
$ringAB = synapse_secret::make_ring(['k1' => $kA, 'k2' => $kB], 'k2');
synapse_factors::create($k1db, 5, ['secret' => synapse_secret::seal('OTPSECRET', 'otp:5', $ringA), 'recovery' => [], 'last_step' => 100]);
$k1db->race = static function (PDO $pdo) {
    $row = $pdo->query('SELECT data FROM synapse_factors WHERE user_id = 5')->fetch(PDO::FETCH_ASSOC);
    $d = json_decode($row['data'], true);
    $d['last_step'] = 101;
    $pdo->prepare('UPDATE synapse_factors SET data = ? WHERE user_id = 5')->execute([json_encode($d, JSON_UNESCAPED_SLASHES)]);
};
$rk = synapse_keys::rekey_all($k1db, $ringAB);
$after = synapse_factors::get($k1db, 5)['data'];
$check($rk === ['done' => 1, 'kept' => 0, 'failed' => 0] && strpos($after['secret'], 'sm2:k2:') === 0 && $after['last_step'] === 101
    && synapse_secret::open($after['secret'], 'otp:5', $ringAB) === 'OTPSECRET',
    'keys: a row changed in parallel is read again: the new key is used and the parallel change is kept');
synapse_factors::create($k1db, 6, ['secret' => synapse_secret::seal('OTHER', 'otp:6', $ringA)]);
$used = synapse_keys::used_kids($k1db);
sort($used);
$check($used === ['k1', 'k2'], 'keys: the scan finds every key a stored value still uses, so rotation keeps it');
array_map('unlink', glob("$kdir2/*"));
rmdir($kdir2);
$core_k2 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check(strpos($core_k2, 'synapse_keys::locked(static function () use ($kid) {') !== false
    && strpos((string) file_get_contents(__DIR__ . '/../bin/schema.php'), 'synapse_core::ensure_keys();') !== false,
    'keys: the first re-encryption runs once under a lock, also from the command line');
// review P4: a rotation builds on the ring in the file it holds the lock on, and records keys_kid before letting go;
// web requests do not queue behind it
$keys_src = (string) file_get_contents(__DIR__ . '/../lib/synapse_keys.php');
$rot = substr($keys_src, strpos($keys_src, 'public static function rotate()'), 3000);
$check(strpos($rot, "if (!\$lock) {") !== false && strpos($rot, '$found = self::read_config($file);') !== false
    && strpos($rot, "\$rc->config->get('synapse_keys');\n") === false
    && strpos($rot, "synapse_core::set_setting('keys_kid', \$kid);") < strpos($rot, 'self::unlock($lock);')
    && strpos($keys_src, '$wait ? LOCK_EX : LOCK_EX | LOCK_NB') !== false && strpos($core_k2, "}, PHP_SAPI === 'cli');") !== false,
    'keys: a rotation reads the ring from the locked file and records the new key before releasing the lock; webmail does not wait');
// review P5: the command line never migrates under an update journal either
$es = substr($core_k2, strpos($core_k2, 'public static function ensure_schema('), 600);
$check(strpos($es, "if (is_file(INSTALL_PATH . synapse_update::JOURNAL)) {\n            return null;") !== false && strpos($es, '!$force && is_file') === false
    && strpos((string) file_get_contents(__DIR__ . '/../bin/schema.php'), 'if ($res === null) {') !== false,
    'schema: no migration while an update journal exists, also not from cron or the command line');

// E1 (review): failed sign-ins have their own cap; refused attempts are no events; the hook gets the safe text
$edir2 = sys_get_temp_dir() . '/smev2-' . bin2hex(random_bytes(4));
mkdir($edir2);
$edb2 = new synapse_selftest_db("$edir2/e.db");
$edb2->query('CREATE TABLE users (`user_id` integer PRIMARY KEY, `preferences` text)');
synapse_schema::migrate($edb2);
synapse_events::record($edb2, 'otp', 'real event', 7);
for ($i = 0; $i < 40; $i++) {
    $edb2->query("INSERT INTO synapse_events (time, user_id, kind, detail, ip) VALUES (?, 0, 'signin_failed', 'x', '')", time());
}
synapse_events::prune($edb2, 90, 30, 10);
$kinds = $edb2->query('SELECT kind, COUNT(*) AS n FROM synapse_events GROUP BY kind ORDER BY kind')->fetchAll(PDO::FETCH_KEY_PAIR);
$core_e1 = (string) file_get_contents(__DIR__ . '/../synapse_core.php');
$check($kinds === ['otp' => 1, 'signin_failed' => 10] && strpos($core_e1, 'rcmail::ERROR_COOKIES_DISABLED, rcmail::ERROR_RATE_LIMIT], true)) {') !== false
    && strpos($core_e1, "'detail' => \$detail, 'user_id' => \$uid") !== false,
    'events: failed sign-ins are capped on their own and cannot push other events out; refused attempts are not recorded');
array_map('unlink', glob("$edir2/*"));
rmdir($edir2);

// DB1 (review): on MySQL the user link is a table-level foreign key on Roundcube's unsigned id, so deleting a user
// deletes its rows (tested on SQLite, MySQL 8.4 and 9, PostgreSQL 16)
$myf = synapse_schema::ddl($fakedb('mysql'), 'synapse_sendas');
$check(strpos($myf, '`user_id` int UNSIGNED NOT NULL') !== false && strpos($myf, ', FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE)') !== false
    && strpos($myf, 'integer NOT NULL REFERENCES') === false && strpos($myf, '`password` mediumtext NOT NULL') !== false,
    'tables: MySQL gets a real foreign key on the unsigned user id, and mediumtext');

// CE-015 mailbox backups to B2: its own file (a local B2 stand-in runs for it)
require __DIR__ . '/selftest-b2.php';

exit($fail ? 1 : 0);
