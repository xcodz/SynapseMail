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

/**
 * Database schema of the SynapseMail tables: ordered, forward-only, additive migrations.
 *
 * - The version is the `schema_version` row in synapse_settings (0 = never migrated).
 * - Each migration only adds (tables, columns, indexes) and can run twice without harm, so an install that was
 *   stopped half way converges, and the previous release still starts on a migrated database.
 * - A failed step stops the run: the version stays at the last migration that finished, the error is kept in
 *   `schema_error` for the admin panel, and nothing reports success.
 * - Before a migration changes an existing install, a copy of the SQLite database is written to db/.
 * - Runs: lazily on the first request after an update (synapse_core), from the admin panel and its update path,
 *   and from the command line (bin/schema.php, used by the Docker start).
 */
require_once __DIR__ . '/synapse_factors.php';
require_once __DIR__ . '/synapse_cache.php';
require_once __DIR__ . '/synapse_events.php';
require_once __DIR__ . '/synapse_capabilities.php';

class synapse_schema
{
    public const LATEST = 7;
    public const KEEP_SNAPSHOTS = 3;

    /** CREATE TABLE statements (%s = quoted table name); a migration may add a table here, never change one */
    public const TABLES = [
        'synapse_settings' => 'CREATE TABLE IF NOT EXISTS %s (`k` varchar(64) NOT NULL PRIMARY KEY, `v` text NOT NULL)',
        'synapse_ratelimit' => 'CREATE TABLE IF NOT EXISTS %s (`k` varchar(64) NOT NULL PRIMARY KEY, `fails` integer NOT NULL DEFAULT 0,'
            . ' `since` integer NOT NULL DEFAULT 0, `blocked_until` integer NOT NULL DEFAULT 0)',
        'synapse_inbox' => 'CREATE TABLE IF NOT EXISTS %s (`identity_id` integer NOT NULL PRIMARY KEY,'
            . ' `user_id` integer NOT NULL REFERENCES `users` (`user_id`) ON DELETE CASCADE,'
            . ' `host` varchar(255) NOT NULL DEFAULT \'\', `username` varchar(255) NOT NULL DEFAULT \'\', `password` text NOT NULL DEFAULT \'\','
            . ' `created_at` integer NOT NULL DEFAULT 0, `last_ok_at` integer NOT NULL DEFAULT 0)',
        'synapse_sendas' => 'CREATE TABLE IF NOT EXISTS %s (`identity_id` integer NOT NULL PRIMARY KEY,'
            . ' `user_id` integer NOT NULL REFERENCES `users` (`user_id`) ON DELETE CASCADE,'
            . ' `first_name` varchar(64) NOT NULL DEFAULT \'\', `last_name` varchar(64) NOT NULL DEFAULT \'\','
            . ' `mode` varchar(8) NOT NULL DEFAULT \'smtp\', `host` varchar(255) NOT NULL DEFAULT \'\', `port` integer NOT NULL DEFAULT 0,'
            . ' `security` varchar(8) NOT NULL DEFAULT \'\', `username` varchar(255) NOT NULL DEFAULT \'\', `password` text NOT NULL DEFAULT \'\','
            . ' `verified_at` integer NOT NULL DEFAULT 0, `last_ok_at` integer NOT NULL DEFAULT 0, `created_at` integer NOT NULL DEFAULT 0)',
        'synapse_admins' => 'CREATE TABLE IF NOT EXISTS %s (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `username` VARCHAR(64) NOT NULL UNIQUE,'
            . ' `password_hash` VARCHAR(255) NOT NULL, `totp_secret` TEXT NOT NULL, `totp_last_step` INTEGER NOT NULL DEFAULT 0,'
            . ' `recovery_codes` TEXT NOT NULL, `created_at` INTEGER NOT NULL, `last_login` INTEGER)',
        // 2: trusted devices (CORE-010); id = keyed hash of the cookie token
        'synapse_devices' => 'CREATE TABLE IF NOT EXISTS %s (`id` varchar(64) NOT NULL PRIMARY KEY,'
            . ' `user_id` integer NOT NULL REFERENCES `users` (`user_id`) ON DELETE CASCADE, `label` varchar(128) NOT NULL DEFAULT \'\','
            . ' `created_at` integer NOT NULL DEFAULT 0, `verified_at` integer NOT NULL DEFAULT 0, `last_seen` integer NOT NULL DEFAULT 0,'
            . ' `expires_at` integer NOT NULL DEFAULT 0)',
        // 3: sign-in factors out of the preferences (CORE-010, N9); data is JSON
        'synapse_factors' => 'CREATE TABLE IF NOT EXISTS %s (`user_id` integer NOT NULL REFERENCES `users` (`user_id`) ON DELETE CASCADE,'
            . ' `kind` varchar(16) NOT NULL, `data` text NOT NULL, `updated_at` integer NOT NULL DEFAULT 0, PRIMARY KEY (`user_id`, `kind`))',
        // 4: cached lookups with an expiry, out of synapse_settings (CORE-013)
        'synapse_cache' => 'CREATE TABLE IF NOT EXISTS %s (`k` varchar(128) NOT NULL PRIMARY KEY, `v` text NOT NULL, `expires_at` integer NOT NULL DEFAULT 0)',
        // 5: bounded security events (CORE-012)
        'synapse_events' => 'CREATE TABLE IF NOT EXISTS %s (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `time` integer NOT NULL DEFAULT 0,'
            . ' `user_id` integer NOT NULL DEFAULT 0, `kind` varchar(32) NOT NULL DEFAULT \'general\', `detail` text NOT NULL, `ip` varchar(64) NOT NULL DEFAULT \'\')',
        // 6: VIP senders per user (CE-006); the address is stored lower case with an ASCII domain
        'synapse_vip' => 'CREATE TABLE IF NOT EXISTS %s (`user_id` integer NOT NULL REFERENCES `users` (`user_id`) ON DELETE CASCADE,'
            . ' `email` varchar(255) NOT NULL, `created_at` integer NOT NULL DEFAULT 0, PRIMARY KEY (`user_id`, `email`))',
        // 7: mailbox backups (CE-015): the mail servers the admin defines (master_password sealed for "b2:server:<id>"),
        // the mailbox list (password sealed for "b2:mbox:<id>"), and one row per backup of a mailbox on a day
        'synapse_b2_servers' => 'CREATE TABLE IF NOT EXISTS %s (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `name` varchar(64) NOT NULL DEFAULT \'\','
            . ' `host` varchar(255) NOT NULL DEFAULT \'\', `port` integer NOT NULL DEFAULT 993, `security` varchar(8) NOT NULL DEFAULT \'ssl\','
            . ' `domains` text NOT NULL DEFAULT \'\', `private_ok` integer NOT NULL DEFAULT 0, `master_mode` varchar(8) NOT NULL DEFAULT \'\','
            . ' `master_user` varchar(255) NOT NULL DEFAULT \'\', `master_password` text NOT NULL DEFAULT \'\','
            . ' `created_at` integer NOT NULL DEFAULT 0, `tested_at` integer NOT NULL DEFAULT 0)',
        'synapse_b2_mailboxes' => 'CREATE TABLE IF NOT EXISTS %s (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `address` varchar(191) NOT NULL UNIQUE,'
            . ' `login` varchar(255) NOT NULL DEFAULT \'\', `user_id` integer NOT NULL DEFAULT 0, `source` varchar(8) NOT NULL DEFAULT \'user\','
            . ' `included` integer NOT NULL DEFAULT 1, `password` text NOT NULL DEFAULT \'\', `password_by` varchar(8) NOT NULL DEFAULT \'\','
            . ' `route` varchar(4) NOT NULL DEFAULT \'\', `tested_at` integer NOT NULL DEFAULT 0, `test_result` text NOT NULL DEFAULT \'\','
            . ' `last_run` integer NOT NULL DEFAULT 0, `last_result` text NOT NULL DEFAULT \'\', `created_at` integer NOT NULL DEFAULT 0)',
        'synapse_b2_runs' => 'CREATE TABLE IF NOT EXISTS %s (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `day` varchar(10) NOT NULL DEFAULT \'\','
            . ' `mailbox_id` integer NOT NULL DEFAULT 0, `state` varchar(12) NOT NULL DEFAULT \'\', `started_at` integer NOT NULL DEFAULT 0,'
            . ' `finished_at` integer NOT NULL DEFAULT 0, `progress` text NOT NULL DEFAULT \'\', `volumes` integer NOT NULL DEFAULT 0,'
            . ' `messages` integer NOT NULL DEFAULT 0, `bytes` bigint NOT NULL DEFAULT 0, `error` text NOT NULL DEFAULT \'\')',
    ];

    /**
     * version => steps. A step is a table name from TABLES (created if missing), or a callable($db) that throws
     * on failure. Steps must be safe to repeat.
     */
    private static function migrations()
    {
        return [
            // 1: the tables every 3.5 install already has (made lazily until 3.5.7), now under a version
            1 => ['synapse_settings', 'synapse_ratelimit', 'synapse_inbox', 'synapse_sendas', 'synapse_admins'],
            2 => ['synapse_devices', static function ($db) {
                self::index($db, 'synapse_devices_user', 'synapse_devices', '`user_id`');
            }],
            3 => ['synapse_factors', static function ($db) {
                synapse_factors::migrate_from_prefs($db);
            }],
            4 => ['synapse_cache', static function ($db) {
                synapse_cache::migrate_from_settings($db);
            }],
            5 => ['synapse_events', static function ($db) {
                self::index($db, 'synapse_events_user', 'synapse_events', '`user_id`, `id`');
            }],
            6 => ['synapse_vip'],
            7 => ['synapse_b2_servers', 'synapse_b2_mailboxes', 'synapse_b2_runs', static function ($db) {
                self::index($db, 'synapse_b2_mailboxes_user', 'synapse_b2_mailboxes', '`user_id`');
                self::index($db, 'synapse_b2_runs_mailbox', 'synapse_b2_runs', '`mailbox_id`, `day`');
            }],
        ];
    }

    /** Creates one table if it is missing: the lazy path of the code that uses it, which reports errors as before */
    public static function table($db, $name)
    {
        $db->query(self::ddl($db, $name));
    }

    private static function create($db, $name)
    {
        self::exec($db, self::ddl($db, $name));
    }

    /**
     * CREATE TABLE for this database (CORE-018). TABLES is written for SQLite; MySQL and PostgreSQL get their own
     * auto-increment syntax, and MySQL no default on text columns. Roundcube's rcube_db turns the backtick quotes into
     * the database's own.
     */
    public static function ddl($db, $name)
    {
        $sql = sprintf(self::TABLES[$name], $db->table_name($name, true));
        // Roundcube's users table, with the install's table prefix
        $sql = str_replace('REFERENCES `users`', 'REFERENCES ' . $db->table_name('users', true), $sql);
        switch ($db->db_provider ?? 'sqlite') {
            case 'mysql':
                $sql = str_replace('INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY', $sql);
                $sql = preg_replace("/\btext NOT NULL DEFAULT ''/i", 'text NOT NULL', $sql);
                // MySQL ignores a REFERENCES on the column itself: a table-level FOREIGN KEY, on the same unsigned type
                // as Roundcube's users.user_id, so deleting a user deletes its rows here too (review DB1)
                if (preg_match('/`user_id` integer NOT NULL (REFERENCES [^,)]+\(`user_id`\) ON DELETE CASCADE)/', $sql, $fk)) {
                    $sql = str_replace($fk[0], '`user_id` int UNSIGNED NOT NULL', $sql);
                    $sql = preg_replace('/\)$/', ', FOREIGN KEY (`user_id`) ' . $fk[1] . ')', $sql);
                }
                // text holds 64 KB on MySQL; mediumtext as on the other databases' text
                $sql = preg_replace('/`(\w+)` text NOT NULL/i', '`$1` mediumtext NOT NULL', $sql);

                // DYNAMIC rows, as Roundcube's own tables: a key over varchar(255) utf8mb4 (synapse_vip) is over the 767
                // bytes COMPACT rows allow on servers that still default to them (review M-R5)
                return $sql . ' ROW_FORMAT=DYNAMIC ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
            case 'postgres':
            case 'pgsql':
                return str_replace('INTEGER PRIMARY KEY AUTOINCREMENT', 'SERIAL PRIMARY KEY', $sql);
            default:
                return $sql;
        }
    }

    /** CREATE INDEX unless it exists (MySQL has no IF NOT EXISTS for indexes) */
    private static function index($db, $index, $table, $cols)
    {
        if (($db->db_provider ?? 'sqlite') === 'mysql') {
            $res = self::exec($db, 'SELECT COUNT(*) AS n FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                $db->table_name($table), $db->table_name($index));
            $row = $db->fetch_assoc($res);
            if ((int) ($row['n'] ?? 0) > 0) {
                return;
            }
            self::exec($db, 'CREATE INDEX ' . $db->table_name($index, true) . ' ON ' . $db->table_name($table, true) . " ({$cols})");

            return;
        }
        self::exec($db, 'CREATE INDEX IF NOT EXISTS ' . $db->table_name($index, true) . ' ON ' . $db->table_name($table, true) . " ({$cols})");
    }

    /** @return int the version recorded in the database (0 when never migrated) */
    public static function version($db)
    {
        self::create($db, 'synapse_settings');
        $res = $db->query('SELECT `v` FROM ' . $db->table_name('synapse_settings', true) . ' WHERE `k` = ?', 'schema_version');
        $row = $res ? $db->fetch_assoc($res) : false;

        return $row ? (int) $row['v'] : 0;
    }

    /**
     * Brings the database to LATEST. Only one request migrates at a time; the others wait for it and then see the
     * new version.
     *
     * @param string|null $db_file SQLite file for the snapshot (null: no snapshot, e.g. another database type)
     * @param string|null $lock_dir folder for the lock file (null: no lock, for the self test)
     * @param int $retry_after seconds a recorded failure is left alone (0: try now, as the command line does). It is
     *            checked again under the lock, so requests that waited for a failed run do not repeat it at once.
     * @return array ok, from, to, error (null or text), snapshot (null or file name)
     */
    public static function migrate($db, $db_file = null, $lock_dir = null, $retry_after = 0)
    {
        $lock = null;
        if ($lock_dir !== null && ($lock = @fopen(rtrim($lock_dir, '/') . '/synapse-schema.lock', 'c'))) {
            if (!flock($lock, LOCK_EX)) {
                self::log('SynapseMail database schema: no lock available, migrating without one');
            }
        } elseif ($lock_dir !== null) {
            self::log('SynapseMail database schema: the lock file cannot be opened, migrating without a lock');
        }
        try {
            if ($retry_after > 0 && ($recent = self::recent_error($db, $retry_after))) {
                $v = self::version($db);

                return ['ok' => false, 'from' => $v, 'to' => $v, 'error' => $recent, 'snapshot' => null];
            }

            return self::run($db, $db_file);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private static function log($line)
    {
        if (class_exists('rcube', false)) {
            rcube::write_log('errors', $line);
        }
    }

    /** The error text of a failure recorded less than $seconds ago, or null */
    private static function recent_error($db, $seconds)
    {
        self::create($db, 'synapse_settings');
        $res = $db->query('SELECT `v` FROM ' . $db->table_name('synapse_settings', true) . ' WHERE `k` = ?', 'schema_error');
        $row = $res ? $db->fetch_assoc($res) : false;
        $err = $row ? json_decode((string) $row['v'], true) : null;

        return is_array($err) && (int) ($err['time'] ?? 0) > time() - $seconds ? (string) ($err['error'] ?? 'failed') : null;
    }

    private static function run($db, $db_file)
    {
        $out = ['ok' => true, 'from' => 0, 'to' => 0, 'error' => null, 'snapshot' => null];
        try {
            $out['from'] = $out['to'] = $from = self::version($db);
            if ($from >= self::LATEST) {
                self::put($db, 'schema_error', ''); // stale: from a migration this version does not have (A11)

                return $out;
            }
            // an existing install gets a copy before anything changes: one already migrated, or one from before 3.6
            // (version 0 but with users); a brand-new database needs none
            if ($db_file !== null && ($from > 0 || self::has_users($db))) {
                $out['snapshot'] = self::snapshot($db, $db_file, $from);
            }
            foreach (self::migrations() as $version => $steps) {
                if ($version <= $from) {
                    continue;
                }
                foreach ($steps as $step) {
                    is_string($step) ? self::create($db, $step) : $step($db);
                }
                self::put($db, 'schema_version', (string) $version);
                $out['to'] = $version;
            }
            self::put($db, 'schema_error', '');
        } catch (\Throwable $e) {
            $out['ok'] = false;
            $out['error'] = 'migration to version ' . ($out['to'] + 1) . ' failed: ' . preg_replace('/[\r\n]+/', ' ', $e->getMessage());
            try {
                self::put($db, 'schema_error', json_encode(['time' => time(), 'version' => $out['to'], 'error' => $out['error']]));
            } catch (\Throwable $ignored) {
                // the database itself is the problem; the caller logs the error
            }
        }

        return $out;
    }

    /**
     * VACUUM INTO writes a consistent copy while other requests read (SQLite 3.27 and later); the newest
     * KEEP_SNAPSHOTS and the oldest are kept
     */
    private static function snapshot($db, $db_file, $from)
    {
        $dir = dirname($db_file);
        $base = 'before-migrate-v' . $from . '-' . gmdate('Ymd-His');
        for ($name = $base . '.db', $n = 2; is_file("$dir/$name") && $n < 100; $n++) {
            $name = "{$base}-{$n}.db"; // two runs in the same second (VACUUM INTO refuses an existing file)
        }
        if (!is_file($db_file) || !is_writable($dir)) {
            throw new RuntimeException('cannot write a database copy to ' . basename($dir) . '/ before migrating');
        }
        $row = $db->fetch_assoc(self::exec($db, 'SELECT sqlite_version() AS v'));
        if (version_compare((string) ($row['v'] ?? '0'), '3.27.0', '>=')) {
            self::exec($db, 'VACUUM INTO ?', "$dir/$name");
        } else {
            // older SQLite (for example CentOS 7): fold the write-ahead log into the file, then copy it
            self::exec($db, 'PRAGMA wal_checkpoint(TRUNCATE)');
            if (!@copy($db_file, "$dir/$name")) {
                throw new RuntimeException('cannot write a database copy to ' . basename($dir) . '/ before migrating');
            }
        }
        @chmod("$dir/$name", 0640);
        // the newest KEEP_SNAPSHOTS by the time in their names, and always the oldest: the copy from before the
        // first migration is the way back to the previous release (review P3)
        $old = [];
        foreach (glob("$dir/before-migrate-v*.db") ?: [] as $f) {
            if (preg_match('/-(\d{8}-\d{6})(?:-(\d+))?\.db$/', $f, $m)) {
                $old[$f] = $m[1] . sprintf('-%03d', (int) ($m[2] ?? 1));
            }
        }
        arsort($old, SORT_STRING);
        $files = array_keys($old);
        foreach (array_slice($files, self::KEEP_SNAPSHOTS, -1) as $f) {
            @unlink($f);
        }

        return $name;
    }

    private static function has_users($db)
    {
        try {
            $res = $db->query('SELECT 1 AS one FROM ' . $db->table_name('users', true) . ' LIMIT 1');

            return $res && $db->fetch_assoc($res) ? true : false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function put($db, $k, $v)
    {
        $table = $db->table_name('synapse_settings', true);
        self::exec($db, "DELETE FROM {$table} WHERE `k` = ?", $k);
        self::exec($db, "INSERT INTO {$table} (`k`, `v`) VALUES (?, ?)", $k, $v);
    }

    /** rcube_db reports errors by its return value, PDO by exceptions: both end as an exception here */
    private static function exec($db, $sql, ...$args)
    {
        $res = $db->query($sql, ...$args);
        if ($res === false || (method_exists($db, 'is_error') && $db->is_error($res))) {
            throw new RuntimeException((method_exists($db, 'is_error') ? (string) $db->is_error($res) : '') ?: 'database error');
        }

        return $res;
    }

    /** SQLite database file of a Roundcube DSN, or null for another database type */
    public static function sqlite_file($dsn)
    {
        $p = class_exists('rcube_db') ? rcube_db::parse_dsn((string) $dsn) : null;

        return $p && ($p['phptype'] ?? '') === 'sqlite' && !empty($p['database']) ? $p['database'] : null;
    }
}
