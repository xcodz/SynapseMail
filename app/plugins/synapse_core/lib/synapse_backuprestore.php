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

require_once __DIR__ . '/synapse_backupengine.php';

/**
 * Restore of the mailbox backups (CE-015 part e).
 *
 * The recovery key is typed for each step and used for that request only: the manifest is opened with the keys made
 * from it (never with keys stored here), so a backup that was not written by an install with this key is refused. Each
 * volume is downloaded and its size and SHA-256 checked against the manifest before it is decrypted; only the volumes
 * the manifest lists are used, in order, and every count is checked. A job (one at a time, in the b2_restore setting)
 * holds what is restored where and the cursor (volume, message); never a key or a password.
 *
 * Mail goes into "Restored <day>" (default) or into the original folders, over IMAP (a master login, a stored password,
 * or a password typed for this restore) or into the Maildir of an account on this server (R1). A Test restore does all
 * the checks and writes nothing. The app data restore is the Admin › Backup restore, keeping this server's own backup
 * connection, install id, mail servers and mailbox list (app_restore()).
 */
class synapse_backuprestore
{
    public const JOB = 'b2_restore';
    /** the cursor, saved after every written message (small, so saving it often costs little) */
    public const POS = 'b2_restore_pos';
    /** a message larger than this is held in temp/ (owner-only) while it is written, then deleted */
    public const BIG = 33554432;
    private const MANIFEST_MAX = 16777216;
    private const DAY = '/^\d{4}-\d{2}-\d{2}$/';
    private const FOLDER = '/^(_app|[A-Za-z0-9@._+-]{1,191})$/';

    /**
     * Settings rows of this server that an app data restore keeps: the B2 connection, its keys, this install's id, and
     * when this server's own scheduled tasks last ran
     */
    public const KEEP_SETTINGS = ['b2', 'install_id', 'b2_status', 'b2_rate', 'b2_pruned', 'b2_retention', self::JOB, self::POS, 'cron_last'];
    public const KEEP_SEALED = ['b2_app_key' => 'b2:admin', 'b2_auth' => 'b2:auth', 'b2_names' => 'b2:names'];

    /** tests: the key ring of this server; stop like a killed request after this many written messages */
    public static $test_ring = null;
    public static $test_die = null;

    /* ---------------- the app data, keeping this server's backup settings ---------------- */

    /**
     * Restores the app data (a .smbk file, or the _app copy of a B2 backup) and keeps what belongs to this server: the
     * backup connection and keys, its install id, the mail servers, the mailbox list with its stored passwords, and the
     * backup runs. Their secrets are opened with this server's keys first and sealed again with the restored ones.
     *
     * @return string the copy of the data from before the restore (db/before-restore-*.db)
     */
    public static function app_restore(array $backup, $db_file, $cfg_file)
    {
        $ring = self::$test_ring ?? synapse_secret::ring();
        $pdo = new PDO('sqlite:' . $db_file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        $keep = ['settings' => [], 'sealed' => [], 'synapse_b2_servers' => [], 'synapse_b2_mailboxes' => [], 'synapse_b2_runs' => []];
        if (in_array('synapse_settings', $tables, true)) {
            $q = $pdo->prepare('SELECT "v" FROM "synapse_settings" WHERE "k" = ?');
            foreach (self::KEEP_SETTINGS as $k) {
                $q->execute([$k]);
                ($v = $q->fetchColumn()) !== false && $keep['settings'][$k] = (string) $v;
            }
            foreach (self::KEEP_SEALED as $k => $ctx) {
                $q->execute([$k]);
                $v = (string) $q->fetchColumn();
                $keep['sealed'][$k] = $v === '' ? '' : synapse_secret::open($v, $ctx, $ring);
            }
        }
        foreach (['synapse_b2_servers' => ['master_password', 'b2:server:'], 'synapse_b2_mailboxes' => ['password', 'b2:mbox:'], 'synapse_b2_runs' => null] as $t => $sealed) {
            if (!in_array($t, $tables, true)) {
                continue;
            }
            foreach ($pdo->query("SELECT * FROM \"{$t}\"")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($sealed && $r[$sealed[0]] !== '') {
                    $r[$sealed[0]] = synapse_secret::open($r[$sealed[0]], $sealed[1] . $r['id'], $ring);
                }
                $keep[$t][] = $r;
            }
        }
        $pdo = null;

        $before = synapse_backup::restore($backup, $db_file, $cfg_file);

        // the restored config's key ring now opens the stored secrets: seal what this server keeps with it
        $k = synapse_backup::backup_keys((string) base64_decode((string) ($backup['config'] ?? '')));
        $new = $k ? synapse_secret::make_ring($k['synapse_keys'], $k['synapse_key_id'], '', $k['synapse_hmac_key'] ?? '') : $ring;
        $pdo = new PDO('sqlite:' . $db_file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->beginTransaction();
        try {
            if (in_array('synapse_settings', $tables, true)) {
                $del = $pdo->prepare('DELETE FROM "synapse_settings" WHERE "k" = ?');
                $ins = $pdo->prepare('INSERT INTO "synapse_settings" ("k", "v") VALUES (?, ?)');
                foreach (array_merge(self::KEEP_SETTINGS, array_keys(self::KEEP_SEALED)) as $key) {
                    $del->execute([$key]);
                }
                foreach ($keep['settings'] as $key => $v) {
                    $ins->execute([$key, $v]);
                }
                foreach ($keep['sealed'] as $key => $plain) {
                    // a secret this server could not open stays empty: it is entered again in Mailbox backup
                    $ins->execute([$key, $plain === null || $plain === '' ? '' : synapse_secret::seal($plain, self::KEEP_SEALED[$key], $new)]);
                }
            }
            $users = in_array('users', $tables, true) ? $pdo->query('SELECT "user_id", "username" FROM "users"')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
            $by_login = array_change_key_case(array_flip(array_map('strval', $users)), CASE_LOWER);
            foreach (['synapse_b2_servers' => ['master_password', 'b2:server:'], 'synapse_b2_mailboxes' => ['password', 'b2:mbox:'], 'synapse_b2_runs' => null] as $t => $sealed) {
                if (!in_array($t, $tables, true)) {
                    continue;
                }
                $pdo->exec("DELETE FROM \"{$t}\"");
                foreach ($keep[$t] as $r) {
                    if ($sealed) {
                        $plain = $r[$sealed[0]];
                        $r[$sealed[0]] = $plain === null || $plain === '' ? '' : synapse_secret::seal($plain, $sealed[1] . $r['id'], $new);
                        if ($sealed[0] === 'password' && $r['password'] === '') {
                            $r['password_by'] = '';
                        }
                    }
                    if ($t === 'synapse_b2_mailboxes') {
                        // the users are the restored ones now: a row is linked to the user with its sign-in name, or to none
                        $r['user_id'] = (int) ($by_login[strtolower((string) $r['login'])] ?? 0);
                    }
                    $cols = array_keys($r);
                    $pdo->prepare("INSERT INTO \"{$t}\" (\"" . implode('", "', $cols) . '") VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($r));
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw new RuntimeException('The app data was restored, but this server\'s backup settings could not be put back: ' . $e->getMessage());
        }

        return $before;
    }

    /* ---------------- what can be restored ---------------- */

    /** Day folders in the bucket, newest first */
    public static function days(synapse_store $store, array $c)
    {
        $root = $c['path'] . '/';
        $out = [];
        $cursor = null;
        do {
            $page = $store->list($root, '/', $cursor, 1000);
            foreach ($page['files'] as $f) {
                $d = rtrim(substr($f['name'], strlen($root)), '/');
                $f['folder'] && preg_match(self::DAY, $d) && $out[] = $d;
            }
            $cursor = $page['next'];
        } while ($cursor !== null);
        $out = array_values(array_unique($out));
        rsort($out, SORT_STRING);

        return $out;
    }

    /**
     * The backups of a day: folder => ['good' => has its manifest, 'label' => the address, "App data", or the hashed name
     * when no mailbox in the list has it]
     */
    public static function backups(synapse_store $store, array $c, $day)
    {
        if (!preg_match(self::DAY, (string) $day)) {
            return [];
        }
        $base = $c['path'] . '/' . $day . '/';
        $out = [];
        $cursor = null;
        do {
            $page = $store->list($base, null, $cursor, 10000);
            foreach ($page['files'] as $f) {
                $rel = (string) substr($f['name'], strlen($base));
                if (($slash = strpos($rel, '/')) !== false) {
                    $folder = substr($rel, 0, $slash);
                    $out[$folder] = ($out[$folder] ?? false) || substr($rel, $slash + 1) === 'manifest.smb';
                }
            }
            $cursor = $page['next'];
        } while ($cursor !== null);
        $names = [];
        $keys = synapse_mailbackup::writer_keys() ?? self::reader_names_key();
        if ($keys !== null) {
            foreach (synapse_mailroutes::mailboxes() as $mb) {
                $names[synapse_backupkey::hashed_name($keys['names'], $mb['address'])] = $mb['address'];
            }
        }
        $list = [];
        foreach ($out as $folder => $good) {
            $folder = (string) $folder;
            $list[$folder] = ['good' => $good, 'label' => $folder === '_app' ? 'App data' : ($names[$folder] ?? $folder)];
        }
        ksort($list);

        return $list;
    }

    /** The name key on a restore-only install (it is stored there too) */
    private static function reader_names_key()
    {
        $v = (string) synapse_mailbackup::setting('b2_names');
        $k = $v === '' ? null : synapse_secret::open($v, 'b2:names', synapse_mailbackup::$test_ring);

        return $k === null ? null : ['names' => $k];
    }

    /* ---------------- the job ---------------- */

    /** The job, with the newest saved cursor (a request that died after a message keeps its place) */
    public static function job()
    {
        $j = json_decode((string) synapse_mailbackup::setting(self::JOB), true);
        if (!is_array($j)) {
            return null;
        }
        $p = json_decode((string) synapse_mailbackup::setting(self::POS), true);
        if (is_array($p) && ($p['id'] ?? null) === ($j['id'] ?? false) && [(int) $p['vi'], (int) $p['mi']] > [(int) $j['vi'], (int) $j['mi']]) {
            foreach (['vi', 'mi', 'written', 'checked', 'skipped'] as $k) {
                $j[$k] = (int) $p[$k];
            }
        }

        return $j;
    }

    private static function save(array $job)
    {
        $job['updated'] = time();
        synapse_mailbackup::set_setting(self::JOB, json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::mark($job);

        return $job;
    }

    /** Saves only the cursor: after every written message, so a step that dies writes at most one message twice */
    private static function mark(array $job)
    {
        synapse_mailbackup::set_setting(self::POS, json_encode(array_intersect_key($job, array_flip(['id', 'vi', 'mi', 'written', 'checked', 'skipped']))));
    }

    public static function cancel()
    {
        $j = self::job();
        $j && self::drop_files($j);
        synapse_mailbackup::set_setting(self::JOB, '');
        synapse_mailbackup::set_setting(self::POS, '');
    }

    /** The checked, encrypted volume kept in temp/ between steps (owner-only) */
    private static function volume_file(array $job, $vi)
    {
        return synapse_backupengine::tmp_dir() . '/b2rst-' . preg_replace('/[^0-9a-f]/', '', (string) ($job['id'] ?? 'x')) . '-' . (int) $vi . '.smb';
    }

    /** Deletes the job's kept volumes, and the backup and restore temp files older than a day */
    private static function drop_files(?array $job)
    {
        if ($job) {
            foreach (glob(synapse_backupengine::tmp_dir() . '/b2rst-' . preg_replace('/[^0-9a-f]/', '', (string) ($job['id'] ?? 'x')) . '-*') ?: [] as $f) {
                @unlink($f);
            }
        }
        synapse_backupengine::sweep_tmp(); // and what killed requests left, of every kind (review W-R7)
    }

    /** The keys made from the typed recovery key, or an error text */
    private static function keys($text)
    {
        $secret = synapse_backupkey::from_text($text, $why);
        if ($secret === null) {
            return synapse_backupkey::why_text($why);
        }
        $d = synapse_backupkey::derive($secret);
        sodium_memzero($secret);

        return $d;
    }

    /**
     * Opens the manifest with the typed key and checks what the admin chose. Nothing is written yet.
     *
     * @param array $o day, folder (in the bucket), target (mailbox id, for a mailbox that is not a test), mode
     *                 (restored | original), only (one folder of the backup, or ''), test (bool)
     * @return array ['ok', 'error', 'job']
     */
    public static function start(synapse_store $store, array $c, array $o, $key_text, $mbox_pw = '')
    {
        // one restore at a time, whoever starts it (the page, the command line): a running job is never replaced (review W-R6)
        $cur = self::job();
        if ($cur && ($cur['state'] ?? '') === 'running') {
            return ['ok' => false, 'error' => 'A restore is going on (' . (($cur['address'] ?? '') ?: ($cur['folder'] ?? '')) . ' from ' . ($cur['day'] ?? '') . '). Let it finish or stop it on the Restore tab first.'];
        }
        $day = (string) ($o['day'] ?? '');
        $folder = (string) ($o['folder'] ?? '');
        if (!preg_match(self::DAY, $day) || !preg_match(self::FOLDER, $folder) || strpos($folder, '..') !== false) {
            return ['ok' => false, 'error' => 'Pick a backup from the list.'];
        }
        $d = self::keys($key_text);
        if (is_string($d)) {
            return ['ok' => false, 'error' => $d];
        }
        $base = $c['path'] . '/' . $day . '/' . $folder . '/';
        try {
            $data = $store->get_data($base . 'manifest.smb', self::MANIFEST_MAX);
            if ($data === null) {
                return ['ok' => false, 'error' => 'This backup has no manifest: it never finished, so it cannot be restored. Pick another day.'];
            }
            $m = synapse_backupvolume::manifest_read($data, $d['keypair'], $d['auth'], $base . 'manifest.smb');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (($m['day'] ?? '') !== $day || ($m['folder'] ?? '') !== $folder || !is_array($m['volumes'] ?? null) || !is_array($m['folders'] ?? null)) {
            return ['ok' => false, 'error' => 'The manifest does not describe this backup. It is not used.'];
        }
        $kind = $m['kind'] === 'app' ? 'app' : 'mailbox';
        $test = !empty($o['test']);
        $job = ['id' => bin2hex(random_bytes(8)), 'day' => $day, 'folder' => $folder, 'base' => $base, 'kind' => $kind, 'fingerprint' => $d['fingerprint'], 'test' => $test,
            'address' => (string) ($m['address'] ?? ''), 'mode' => ($o['mode'] ?? '') === 'original' ? 'original' : 'restored', 'only' => '', 'target' => null,
            'folders' => array_values($m['folders']), 'volumes' => array_values($m['volumes']), 'messages' => (int) ($m['messages'] ?? 0),
            'vi' => 0, 'mi' => 0, 'written' => 0, 'checked' => 0, 'skipped' => 0, 'state' => 'running', 'error' => '', 'started' => time()];
        $only = trim((string) ($o['only'] ?? ''));
        if ($only !== '') {
            if (!in_array($only, array_column($job['folders'], 'name'), true)) {
                return ['ok' => false, 'error' => 'This backup has no folder "' . $only . '". Its folders: ' . implode(', ', array_column($job['folders'], 'name')) . '.'];
            }
            $job['only'] = $only;
        }
        if ($kind === 'app' && !$test && synapse_backupengine::app_files() === null) {
            return ['ok' => false, 'error' => 'App data can be restored only into the SQLite database of the shared edition.'];
        }
        if ($kind === 'mailbox' && !$test) {
            $mb = synapse_mailroutes::mailbox((int) ($o['target'] ?? 0));
            if (!$mb) {
                return ['ok' => false, 'error' => 'Pick the mailbox to restore into. Add it on the Mailboxes tab first if it is not in the list.'];
            }
            $t = self::target($mb, $c, $job, (string) $mbox_pw);
            if (is_string($t)) {
                return ['ok' => false, 'error' => $t];
            }
            $t->close();
            $job['target'] = ['id' => $mb['id'], 'address' => $mb['address'], 'needs_password' => self::needs_password($mb)];
        }

        return ['ok' => true, 'error' => '', 'job' => self::save($job)];
    }

    /** True when only a password typed for this restore can write into the mailbox (no master login, file route or stored password) */
    private static function needs_password(array $mb)
    {
        $s = synapse_mailroutes::server_for($mb['address'], synapse_mailroutes::servers());
        $stored = synapse_mailroutes::mailbox_password(['id' => $mb['id']]);

        return !($s && (($s['master_mode'] !== '' && synapse_mailroutes::master_password($s) !== null) || $stored !== null)) && synapse_mailroutes::maildir($mb['address']) === null;
    }

    /** Where the mail is written: IMAP whenever a credential exists (plan 4.8), else the Maildir (R1); an error text otherwise */
    private static function target(array $mb, array $c, array $job, $mbox_pw)
    {
        $s = synapse_mailroutes::server_for($mb['address'], synapse_mailroutes::servers());
        $login = $mb['login'] !== '' ? $mb['login'] : $mb['address'];
        $auth = null;
        if ($s && $s['master_mode'] !== '' && ($pw = synapse_mailroutes::master_password($s)) !== null) {
            $auth = ['master' => $pw];
        } elseif ($s && ($pw = synapse_mailroutes::mailbox_password(['id' => $mb['id']])) !== null) {
            $auth = ['password' => $pw];
        } elseif ($s && $mbox_pw !== '') {
            $auth = ['password' => $mbox_pw];
        }
        if ($auth !== null) {
            [$conn, $err] = synapse_mailroutes::imap_open($s, $login, $auth);

            return $conn ? new synapse_restoretarget_imap($conn, $job['mode'], $job['day']) : $err;
        }
        if (($dir = synapse_mailroutes::maildir($mb['address'])) !== null) {
            return new synapse_restoretarget_maildir($dir, $job['mode'], $job['day']);
        }

        return $s ? 'Nothing can write into ' . $mb['address'] . ' yet: enter its password for this restore (it is not stored), or add a master login to ' . $s['name'] . '.'
            : 'Add the mail server of ' . $mb['address'] . ' on the Mailboxes tab first.';
    }

    /**
     * One step: volumes are downloaded, checked against the manifest, decrypted and written until $deadline.
     *
     * @return array ['ok', 'done', 'text', 'job']
     */
    public static function step(synapse_store $store, array $c, $key_text, $mbox_pw, $deadline, ?callable $now = null)
    {
        $now = $now ?? static function () { return microtime(true); };
        $job = self::job();
        if (!$job || $job['state'] !== 'running') {
            return ['ok' => false, 'done' => true, 'text' => 'There is no restore going on.', 'job' => $job];
        }
        $d = self::keys($key_text);
        if (is_string($d)) {
            return ['ok' => false, 'done' => false, 'text' => $d, 'job' => $job];
        }
        if ($d['fingerprint'] !== $job['fingerprint']) {
            return ['ok' => false, 'done' => false, 'text' => 'This is another recovery key (fingerprint ' . $d['fingerprint'] . '). This restore was started with ' . $job['fingerprint'] . '.', 'job' => $job];
        }
        $fail = static function ($text) use (&$job) {
            $job['state'] = 'failed';
            $job['error'] = $text;
            self::drop_files($job);

            return ['ok' => false, 'done' => true, 'text' => $text, 'job' => self::save($job)];
        };
        self::drop_files(null); // leftovers of restores more than a day ago
        $target = null;
        if ($job['kind'] === 'mailbox' && !$job['test']) {
            $mb = synapse_mailroutes::mailbox((int) $job['target']['id']);
            $target = $mb ? self::target($mb, $c, $job, (string) $mbox_pw) : 'The mailbox to restore into is no longer in the list.';
            if (is_string($target)) {
                return ['ok' => false, 'done' => false, 'text' => $target, 'job' => $job];
            }
        }
        $delims = array_column($job['folders'], 'delimiter', 'name');
        $pause = new RuntimeException('pause');
        try {
            while ($job['vi'] < count($job['volumes'])) {
                $vol = $job['volumes'][$job['vi']];
                $name = $job['base'] . $vol['name'];
                // the volume is downloaded once and kept (encrypted, owner-only) until its last message is written (review e-R1)
                $tmp = self::volume_file($job, $job['vi']);
                if (!is_file($tmp) || filesize($tmp) !== (int) $vol['size']) {
                    $part = $tmp . '.part';
                    @unlink($part);
                    try {
                        $store->get($name, $part);
                    } catch (synapse_store_error $e) {
                        @unlink($part);
                        if ($e->status !== 0) {
                            throw $e;
                        }
                        $mb = number_format((int) $vol['size'] / 1048576, 1);

                        return ['ok' => false, 'done' => false, 'job' => $job, 'text' => 'The file ' . $vol['name'] . ' (' . $mb . ' MB) could not be downloaded within one step on this connection.'
                            . ' For a slow link, run this restore on the server\'s command line, which has no time limit: php plugins/synapse_core/bin/b2-restore.php --day=' . $job['day']
                            . ' --backup=' . $job['folder'] . ($job['test'] ? ' --test' : '') . ' (stop it here first).'];
                    }
                    @chmod($part, 0600);
                    rename($part, $tmp);
                }
                try {
                    // the file must be the one the manifest names, before any of it is decrypted (review of part c)
                    if (filesize($tmp) !== (int) $vol['size'] || !hash_equals((string) $vol['sha256'], (string) hash_file('sha256', $tmp))) {
                        @unlink($tmp);

                        return $fail('The file ' . $vol['name'] . ' of this backup is not the one its manifest lists (it was changed or replaced). The restore stopped; ' . ($job['test'] ? 'nothing was written.' : 'the messages written before it stay.'));
                    }
                    $fp = fopen($tmp, 'rb');
                    $count = 0;
                    $open = null;
                    $buf = null;
                    try {
                        $marked = $now();
                        synapse_backupvolume::read($fp, $d['keypair'], $name, static function ($type, $payload) use (&$job, &$count, &$open, &$buf, &$marked, $target, $delims, $deadline, $now, $pause) {
                            if ($type === 'M' || $type === 'A') {
                                if ($open !== null) {
                                    throw new RuntimeException('A message in this backup has no end. The restore stopped.');
                                }
                                $open = json_decode($payload, true) ?: [];
                                $wanted = $job['only'] === '' || ($open['f'] ?? '') === $job['only'];
                                $buf = $count + 1 > $job['mi'] && $target && $wanted ? new synapse_restorebuffer() : null;
                                $open['_app'] = $type === 'A';
                                $open['_data'] = $type === 'A' && $count + 1 > $job['mi'] ? '' : null;
                            } elseif ($type === 'D') {
                                if ($open === null) {
                                    throw new RuntimeException('This backup holds data outside a message. The restore stopped.');
                                }
                                $buf && $buf->write($payload);
                                if ($open['_data'] !== null) {
                                    $open['_data'] .= $payload;
                                }
                            } elseif ($type === 'X') {
                                $buf && $buf->drop();
                                $open = $buf = null;
                            } elseif ($type === 'E') {
                                if ($open === null) {
                                    throw new RuntimeException('This backup holds a message end without a message. The restore stopped.');
                                }
                                $count++;
                                if ($count > $job['mi']) {
                                    if ($open['_app']) {
                                        $job['app'] = $open['_data'];
                                    } elseif ($job['only'] !== '' && ($open['f'] ?? '') !== $job['only']) {
                                        $job['skipped']++;
                                    } elseif ($target) {
                                        $target->append((string) ($open['f'] ?? 'INBOX'), (string) ($delims[$open['f'] ?? ''] ?? ''), $buf, (array) ($open['fl'] ?? []), (string) ($open['d'] ?? ''));
                                        $job['written']++;
                                        if (self::$test_die !== null && --self::$test_die === 0) {
                                            throw new LogicException('test: the request stopped here');
                                        }
                                    } else {
                                        $job['checked']++;
                                    }
                                    $job['mi'] = $count;
                                    // after a write at once; otherwise (checks, folders left out) every 2 s
                                    if ($target && !$open['_app'] || $now() - $marked >= 2) {
                                        self::mark($job);
                                        $marked = $now();
                                    }
                                    if (!$open['_app'] && $now() >= $deadline - 2) {
                                        throw $pause;
                                    }
                                }
                                $buf && $buf->drop();
                                $open = $buf = null;
                            }
                        });
                    } catch (RuntimeException $e) {
                        $buf && $buf->drop();
                        if ($e !== $pause) {
                            throw $e;
                        }
                        $job = self::save($job);

                        return ['ok' => true, 'done' => false, 'text' => self::progress($job), 'job' => $job];
                    } finally {
                        fclose($fp);
                    }
                    if ($open !== null) {
                        throw new RuntimeException('The last message of ' . $vol['name'] . ' has no end. The restore stopped.');
                    }
                    if ($count !== (int) $vol['messages']) {
                        throw new RuntimeException($vol['name'] . ' holds ' . $count . ' messages, but its manifest says ' . (int) $vol['messages'] . '. The restore stopped.');
                    }
                } catch (RuntimeException $e) {
                    if (!$e instanceof synapse_restore_write_error) {
                        @unlink($tmp);
                    }
                    throw $e;
                }
                @unlink($tmp); // its last message is written
                if ($job['kind'] === 'app') {
                    break;
                }
                $job['vi']++;
                $job['mi'] = 0;
                $job = self::save($job);
                if ($now() >= $deadline - 5 && $job['vi'] < count($job['volumes'])) {
                    return ['ok' => true, 'done' => false, 'text' => self::progress($job), 'job' => $job];
                }
            }
        } catch (synapse_store_error $e) {
            unset($job['app']);

            return ['ok' => false, 'done' => false, 'text' => 'Backblaze: ' . $e->getMessage() . ' Continue to try again.', 'job' => self::save($job)];
        } catch (synapse_restore_write_error $e) {
            // the mail server: what was written stays counted, the job goes on from there
            return ['ok' => false, 'done' => false, 'text' => $e->getMessage() . ' Continue to try again.', 'job' => self::save($job)];
        } catch (RuntimeException $e) {
            return $fail($e->getMessage());
        } finally {
            $target && $target->close();
        }

        if ($job['kind'] === 'app') {
            return self::finish_app($job);
        }
        $total = $job['written'] + $job['checked'] + $job['skipped'];
        if ($total !== $job['messages']) {
            return $fail('The backup lists ' . $job['messages'] . ' messages, but ' . $total . ' were found. The restore stopped.');
        }
        $job['state'] = 'done';
        self::drop_files($job);
        $job = self::save($job);

        return ['ok' => true, 'done' => true, 'text' => self::progress($job), 'job' => $job];
    }

    /** The app data: checked like a .smbk file, then restored (a test only checks it) */
    private static function finish_app(array $job)
    {
        $raw = isset($job['app']) ? @gzdecode((string) $job['app'], synapse_backup::MAX_PLAIN) : false;
        unset($job['app']);
        $backup = $raw === false ? null : json_decode((string) $raw, true);
        if (!is_array($backup) || ($backup['meta']['format'] ?? 0) !== 1 || !isset($backup['db'], $backup['config'])) {
            $job['state'] = 'failed';
            $job['error'] = 'The app data in this backup cannot be read.';
            self::save($job);

            return ['ok' => false, 'done' => true, 'text' => $job['error'], 'job' => $job];
        }
        $when = gmdate('Y-m-d H:i', (int) ($backup['meta']['created'] ?? 0)) . ' UTC';
        if ($job['test']) {
            $job['state'] = 'done';
            $job['checked'] = 1;
            $job['text'] = 'The app data from ' . $when . ' (SynapseMail ' . ($backup['meta']['version'] ?? '?') . ') opens with this key. Nothing was changed.';
            self::save($job);

            return ['ok' => true, 'done' => true, 'text' => $job['text'], 'job' => $job];
        }
        $files = synapse_backupengine::app_files();
        // the job is part of what is kept, so it reads "done" in the restored data too
        $job['state'] = 'done';
        $job['written'] = 1;
        $job['text'] = 'App data from ' . $when . ' restored. Everyone, including you, signs in again (the admin account is the one from the backup). This server keeps its backup connection, mail servers and mailbox list.';
        self::save($job);
        try {
            $before = self::app_restore($backup, $files['db'], $files['cfg']);
        } catch (RuntimeException $e) {
            $job['state'] = 'failed';
            $job['error'] = $e->getMessage();
            self::save($job);

            return ['ok' => false, 'done' => true, 'text' => $e->getMessage(), 'job' => $job];
        }
        $job['before'] = basename($before);

        return ['ok' => true, 'done' => true, 'text' => $job['text'] . ' The previous data was saved as db/' . basename($before) . '.', 'job' => $job, 'app_restored' => true];
    }

    /** One line about where the job is */
    public static function progress(array $job)
    {
        $n = count($job['volumes']);
        if ($job['state'] === 'failed') {
            return $job['error'];
        }
        if ($job['kind'] === 'app') {
            return $job['text'] ?? 'App data: checking.';
        }
        $did = $job['test'] ? $job['checked'] . ' of ' . $job['messages'] . ' messages checked' : $job['written'] . ' messages written';
        $did .= $job['skipped'] ? ', ' . $job['skipped'] . ' in other folders left out' : '';

        return ($job['state'] === 'done' ? ($job['test'] ? 'Test restore finished: ' : 'Restore finished: ') : 'File ' . min($n, $job['vi'] + 1) . ' of ' . $n . ': ') . $did . '.';
    }
}

/* ---------------- where restored mail goes ---------------- */

/** The mail server or the mail files refused a write: the restore pauses and can go on (not a problem of the backup) */
class synapse_restore_write_error extends RuntimeException
{
}

/** One message being restored: in memory, or in temp/ (owner-only) once it is larger than 32 MB; deleted after use */
class synapse_restorebuffer
{
    private $fp;
    private $file = null;
    private $size = 0;

    public function __construct()
    {
        $this->fp = fopen('php://memory', 'w+b');
    }

    public function write($data)
    {
        if ($this->file === null && $this->size + strlen($data) > synapse_backuprestore::BIG) {
            $this->file = synapse_backupengine::tmp_dir() . '/b2msg-' . bin2hex(random_bytes(6)) . '.tmp';
            $fp = fopen($this->file, 'x+b');
            @chmod($this->file, 0600);
            rewind($this->fp);
            stream_copy_to_stream($this->fp, $fp);
            fclose($this->fp);
            $this->fp = $fp;
        }
        fwrite($this->fp, $data);
        $this->size += strlen($data);
    }

    /** The stream, at its start (the IMAP client closes it after sending) */
    public function stream()
    {
        rewind($this->fp);

        return $this->fp;
    }

    public function size()
    {
        return $this->size;
    }

    public function drop()
    {
        is_resource($this->fp) && fclose($this->fp);
        $this->file !== null && @unlink($this->file);
        $this->file = null;
    }
}

/** Writes restored mail over IMAP (APPEND with the original flags and date) */
class synapse_restoretarget_imap
{
    private $conn;
    private $mode;
    private $day;
    private $prefix = '';
    private $delim = '/';
    private $made = [];

    public function __construct(rcube_imap_generic $conn, $mode, $day)
    {
        $this->conn = $conn;
        $this->mode = $mode;
        $this->day = $day;
        $ns = $conn->getNamespace();
        if (is_array($ns) && !empty($ns['personal'][0])) {
            $this->prefix = (string) $ns['personal'][0][0];
            $this->delim = (string) ($ns['personal'][0][1] ?: $this->delim);
        } else {
            $this->delim = (string) ($conn->getHierarchyDelimiter() ?: $this->delim);
        }
    }

    /** The folder on this server: the original name with this server's separator, under "Restored <day>" by default */
    private function folder($name, $src_delim)
    {
        $parts = $src_delim !== '' ? explode($src_delim, $name) : [$name];
        $mapped = implode($this->delim, $parts);
        if ($this->mode === 'original') {
            return $mapped;
        }
        $top = $this->prefix . 'Restored ' . $this->day;

        return $top . $this->delim . $mapped;
    }

    private function ensure($folder)
    {
        if (isset($this->made[$folder])) {
            return;
        }
        $path = '';
        foreach (explode($this->delim, $folder) as $part) {
            $path = $path === '' ? $part : $path . $this->delim . $part;
            if (!isset($this->made[$path])) {
                $this->conn->createFolder($path); // already there is fine
                $this->conn->subscribe($path);
                $this->made[$path] = true;
            }
        }
        [$code] = $this->conn->execute('STATUS', [$this->conn->escape($folder), '(MESSAGES)']);
        if ($code !== rcube_imap_generic::ERROR_OK) {
            throw new synapse_restore_write_error('The folder ' . $folder . ' could not be made on the mail server: ' . $this->conn->error);
        }
    }

    public function append($name, $src_delim, synapse_restorebuffer $buf, array $flags, $date)
    {
        $folder = $this->folder($name, $src_delim);
        $this->ensure($folder);
        $keep = [];
        foreach ($flags as $f) {
            $f = (string) $f;
            if (preg_match('/^\\\\?[A-Za-z0-9$_.-]{1,64}$/', $f) && strcasecmp($f, '\\Recent') !== 0) {
                $keep[] = $f;
                $this->conn->flags[strtoupper($f)] = $f; // sent as it was read, without Roundcube's own mapping
            }
        }
        $date = preg_match('/^\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [+-]\d{4}$/', trim($date)) ? trim($date) : null;
        if ($buf->size() === 0) {
            return; // an empty message cannot be appended; it is counted as written
        }
        $msg = [$buf->stream()];
        if ($this->conn->append($folder, $msg, $keep, $date) === false) {
            throw new synapse_restore_write_error('A message could not be written into ' . $folder . ': ' . $this->conn->error);
        }
    }

    public function close()
    {
        $this->conn->closeConnection();
    }
}

/** Writes restored mail into a Maildir of this hosting account (R1): tmp/ then cur/, and Dovecot recounts the quota */
class synapse_restoretarget_maildir
{
    private const LETTERS = ['\\Draft' => 'D', '\\Flagged' => 'F', '$Forwarded' => 'P', '\\Answered' => 'R', '\\Seen' => 'S', '\\Deleted' => 'T'];
    private $root;
    private $mode;
    private $day;
    private $made = [];
    private $quota = false;

    public function __construct($root, $mode, $day)
    {
        $this->root = rtrim($root, '/');
        $this->mode = $mode;
        $this->day = $day;
    }

    /** The Maildir++ folder: parts joined by ".", no part with "/" or "." (they become "_"), never ".." */
    private function dir($name, $src_delim)
    {
        $parts = $src_delim !== '' ? explode($src_delim, $name) : [$name];
        if ($this->mode === 'original' && count($parts) > 1 && strcasecmp($parts[0], 'INBOX') === 0) {
            array_shift($parts); // INBOX.Sent is .Sent in Maildir++
        }
        if ($this->mode !== 'original') {
            array_unshift($parts, 'Restored ' . $this->day);
        } elseif (count($parts) === 1 && strcasecmp($parts[0], 'INBOX') === 0) {
            return [$this->root, 'INBOX'];
        }
        $clean = [];
        foreach ($parts as $p) {
            $p = trim(preg_replace('/[\x00-\x1f\x7f\/.]+/', '_', (string) $p));
            $clean[] = $p === '' ? '_' : $p;
        }

        return [$this->root . '/.' . implode('.', $clean), implode('.', $clean)];
    }

    private function ensure($dir, $imap)
    {
        if (isset($this->made[$dir])) {
            return;
        }
        // the parents first, so the folder shows in its tree
        $parts = explode('.', $imap);
        for ($i = 1; $i <= count($parts); $i++) {
            $d = $dir === $this->root ? $this->root : $this->root . '/.' . implode('.', array_slice($parts, 0, $i));
            foreach (['', '/cur', '/new', '/tmp'] as $sub) {
                if (!is_dir($d . $sub) && !@mkdir($d . $sub, 0700) && !is_dir($d . $sub)) {
                    throw new synapse_restore_write_error('The folder ' . $imap . ' could not be made in the mail files.');
                }
            }
            if ($d !== $this->root) {
                // owner-only, as Dovecot makes them (the web server's umask may leave them readable by the group)
                if (!is_file($d . '/maildirfolder') && @touch($d . '/maildirfolder')) {
                    @chmod($d . '/maildirfolder', 0600);
                }
                $sub_file = $this->root . '/subscriptions';
                $name = implode('.', array_slice($parts, 0, $i));
                $had = is_file($sub_file);
                $subs = $had ? file($sub_file, FILE_IGNORE_NEW_LINES) : [];
                if (!in_array($name, $subs, true) && @file_put_contents($sub_file, $name . "\n", FILE_APPEND | LOCK_EX) !== false && !$had) {
                    @chmod($sub_file, 0600);
                }
            }
            if ($dir === $this->root) {
                break;
            }
        }
        $this->made[$dir] = true;
    }

    public function append($name, $src_delim, synapse_restorebuffer $buf, array $flags, $date)
    {
        [$dir, $imap] = $this->dir($name, $src_delim);
        $this->ensure($dir, $imap);
        if (!$this->quota) {
            @unlink($this->root . '/maildirsize'); // Dovecot counts the quota again
            $this->quota = true;
        }
        $letters = [];
        foreach ($flags as $f) {
            isset(self::LETTERS[$f]) && $letters[] = self::LETTERS[$f];
        }
        sort($letters);
        $base = time() . '.R' . bin2hex(random_bytes(8)) . '.' . preg_replace('/[^A-Za-z0-9.-]/', '_', (string) (gethostname() ?: 'synapsemail'));
        $tmp = $dir . '/tmp/' . $base;
        $fp = @fopen($tmp, 'xb');
        if (!$fp) {
            throw new synapse_restore_write_error('A message could not be written into ' . $imap . '.');
        }
        @chmod($tmp, 0600);
        stream_copy_to_stream($buf->stream(), $fp);
        fclose($fp);
        $ts = $date !== '' ? strtotime($date) : false;
        $ts && @touch($tmp, $ts);
        if (!@rename($tmp, $dir . '/cur/' . $base . ':2,' . implode('', $letters))) {
            @unlink($tmp);
            throw new synapse_restore_write_error('A message could not be moved into ' . $imap . '.');
        }
        $buf->drop();
    }

    public function close()
    {
    }
}
