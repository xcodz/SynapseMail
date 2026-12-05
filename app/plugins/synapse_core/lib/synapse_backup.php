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

require_once __DIR__ . '/synapse_keys.php';

/**
 * Encrypted backup of the app data: a consistent SQLite snapshot (without caches, sessions and counters) plus
 * config/synapse.inc.php (des_key: needed to read stored 2FA secrets). AES-256-GCM under a random 256-bit key
 * that is shown to the admin once and never stored.
 *
 * File: "SMBK1" | iv (12) | tag (16) | gzip(JSON {meta, db, config}) encrypted.
 */
class synapse_backup
{
    // largest unpacked backup (database plus config) that open() accepts
    public const MAX_PLAIN = 256 * 1048576;
    public const KEEP_BEFORE_RESTORE = 3;
    // des_key line of a backup's config: 16 to 128 printable characters without quotes or backslashes
    private const DES_KEY_LINE = '/\$config\[\'des_key\'\]\s*=\s*(\'[\x21-\x26\x28-\x5b\x5d-\x7e]{16,128}\');/';

    private const MAGIC = 'SMBK1';
    // rebuilt by the app; leaving them out keeps backups small and free of live session data
    public const SKIP_TABLES = ['session', 'cache', 'cache_shared', 'cache_index', 'cache_thread', 'cache_messages', 'uploads', 'synapse_ratelimit'];

    /** @return array [encrypted file contents, key for humans] */
    public static function create($db_file, $cfg_file, $version)
    {
        $payload = self::payload($db_file, $cfg_file, $version);
        $key = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($payload, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::MAGIC);

        return [self::MAGIC . $iv . $tag . $ct, self::key_to_text($key)];
    }

    /**
     * The app data as one gzip of JSON {meta, db, config}: a consistent SQLite snapshot without caches and sessions,
     * and config/synapse.inc.php. Used by create() (the .smbk file) and by the daily copy in the mailbox backups.
     */
    public static function payload($db_file, $cfg_file, $version)
    {
        $snap = self::snapshot($db_file, dirname($db_file) . '/backup-' . bin2hex(random_bytes(6)) . '.tmp');
        try {
            $pdo = new PDO('sqlite:' . $snap, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            foreach (self::tables($pdo) as $t) {
                if (in_array($t, self::SKIP_TABLES, true)) {
                    $pdo->exec('DELETE FROM "' . $t . '"');
                }
            }
            $pdo->exec('VACUUM');
            $pdo = null;
            // shortcut: whole snapshot in memory, fine for app data (mail stays on the mail server); stream if DBs grow past ~100 MB
            $payload = gzencode(json_encode([
                'meta' => ['format' => 1, 'created' => time(), 'version' => $version, 'host' => $_SERVER['HTTP_HOST'] ?? gethostname()],
                'db' => base64_encode(file_get_contents($snap)),
                'config' => base64_encode((string) @file_get_contents($cfg_file)),
            ]), 6);
        } finally {
            @unlink($snap);
        }

        return $payload;
    }

    /** Decrypt and validate a backup; throws RuntimeException with a message for the admin */
    public static function open($data, $key_text, $max_plain = self::MAX_PLAIN)
    {
        $key = self::key_from_text($key_text);
        if ($key === null) {
            throw new RuntimeException('The key is not valid: it has 52 letters and digits (spaces and dashes do not matter).');
        }
        if (strncmp((string) $data, self::MAGIC, 5) !== 0 || strlen($data) < 34) {
            throw new RuntimeException('This is not a SynapseMail backup file.');
        }
        $plain = openssl_decrypt(substr($data, 33), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($data, 5, 12), substr($data, 17, 16), self::MAGIC);
        // the authenticated content is unpacked with a size limit: a small file cannot unpack into all memory (N7)
        $raw = $plain === false ? false : @gzdecode($plain, $max_plain);
        if ($plain !== false && $raw === false) {
            throw new RuntimeException('This backup unpacks to more than ' . max(1, $max_plain >> 20) . ' MB, more than a SynapseMail backup holds.');
        }
        $json = $raw === false ? null : json_decode((string) $raw, true);
        if (!is_array($json) || ($json['meta']['format'] ?? 0) !== 1) {
            throw new RuntimeException('Wrong key, or the file is damaged.');
        }

        return $json;
    }

    /**
     * Replace the app data with the backup inside one transaction on the live database (WAL-safe, no file swap).
     * Tables of the backup are copied column by column (columns both sides know), so a newer Roundcube schema
     * still restores. Returns the path of the automatic snapshot taken before restoring.
     */
    public static function restore(array $backup, $db_file, $cfg_file)
    {
        // a backup whose encryption key is malformed is refused before anything changes (R14)
        $cfg_text = (string) base64_decode((string) ($backup['config'] ?? ''));
        if (preg_match('/\$config\[\'des_key\'\]/', $cfg_text) && !preg_match(self::DES_KEY_LINE, $cfg_text)) {
            throw new RuntimeException('The encryption key in this backup is not valid. Nothing was changed.');
        }
        $dir = dirname($db_file);
        $before = self::snapshot($db_file, $dir . '/before-restore-' . gmdate('Ymd-His') . '.db');
        $src = $dir . '/restore-' . bin2hex(random_bytes(6)) . '.tmp';
        // owner-only before the data goes in, whatever the server's umask (A10)
        if (!@touch($src) || !@chmod($src, 0600) || file_put_contents($src, base64_decode($backup['db'])) === false) {
            @unlink($src);
            throw new RuntimeException('The backup could not be unpacked in db/. Nothing was changed.');
        }
        try {
            $check = new PDO('sqlite:' . $src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            if ($check->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || !in_array('users', self::tables($check), true)) {
                throw new RuntimeException('The database inside the backup is damaged.');
            }
            $check = null;

            $pdo = new PDO('sqlite:' . $db_file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $seen_before = null;
            try {
                $q = $pdo->prepare('SELECT "v" FROM main."synapse_settings" WHERE "k" = ?');
                $q->execute(['update_seen']);
                $seen_before = ($v = $q->fetchColumn()) !== false && $v !== '' ? (string) $v : null;
            } catch (PDOException $e) {
                $seen_before = null;
            }
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec("ATTACH DATABASE " . $pdo->quote($src) . " AS r");
            $live = self::tables($pdo);
            $pdo->beginTransaction();
            foreach ($live as $t) {
                if (!in_array($t, ['synapse_ratelimit', 'session'], true)) {
                    $pdo->exec('DELETE FROM main."' . $t . '"');
                }
            }
            // never run SQL from the backup: only tables and columns this server already has, with plain names, are copied
            foreach (array_intersect(self::tables($pdo, 'r'), $live) as $t) {
                if (in_array($t, self::SKIP_TABLES, true) || !preg_match('/^[a-z_]+$/', $t)) {
                    continue;
                }
                $cols = array_values(array_intersect(self::columns($pdo, 'main', $t), self::columns($pdo, 'r', $t)));
                $cols = array_values(array_filter($cols, static function ($c) { return (bool) preg_match('/^[a-z_]+$/', $c); }));
                if ($cols) {
                    $list = '"' . implode('", "', $cols) . '"';
                    $pdo->exec("INSERT INTO main.\"{$t}\" ({$list}) SELECT {$list} FROM r.\"{$t}\"");
                }
            }
            // core unserialize()s these columns with classes allowed: a backup must not smuggle PHP objects in
            foreach (['users' => 'preferences', 'searches' => 'data'] as $t => $c) {
                if (!in_array($t, $live, true) || !in_array($c, self::columns($pdo, 'main', $t), true)) {
                    continue;
                }
                foreach ($pdo->query("SELECT \"{$c}\" FROM main.\"{$t}\"")->fetchAll(PDO::FETCH_COLUMN) as $v) {
                    if (!self::plain_serialized($v)) {
                        throw new RuntimeException('The backup contains settings this server does not accept. Nothing was changed.');
                    }
                }
            }
            $pdo->exec('DELETE FROM main."session"'); // everyone signs in again under the restored data
            // state of the backed-up install that must not come back (CORE-006): a pending update finish, an old
            // schema error, the key the stored secrets were last re-encrypted to (they are re-encrypted with the
            // restored keys on the next request), and the cached update check. The schema version comes back with
            // the data, so the next request runs the migrations the backup is missing.
            if (in_array('synapse_settings', $live, true)) {
                $pdo->exec("DELETE FROM main.\"synapse_settings\" WHERE \"k\" IN ('update_finish', 'update_interrupted', 'schema_error', 'keys_kid', 'update')");
                // the newest release this server has seen stays (an older backup must not lower it)
                if ($seen_before !== null) {
                    $st = $pdo->prepare('SELECT "v" FROM main."synapse_settings" WHERE "k" = ?');
                    $st->execute(['update_seen']);
                    $restored_seen = (string) $st->fetchColumn();
                    if ($restored_seen === '' || version_compare($seen_before, $restored_seen, '>')) {
                        $pdo->prepare('DELETE FROM main."synapse_settings" WHERE "k" = ?')->execute(['update_seen']);
                        $pdo->prepare('INSERT INTO main."synapse_settings" ("k", "v") VALUES (?, ?)')->execute(['update_seen', $seen_before]);
                    }
                }
            }
            $pdo->commit();
            $pdo->exec('DETACH DATABASE r');
            $pdo = null;
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e instanceof RuntimeException ? $e : new RuntimeException('The backup could not be restored. Nothing was changed.');
        } finally {
            $pdo = null;
            @unlink($src);
        }

        // des_key decides whether stored 2FA secrets can be read: take the backup's; keep this server's mail settings.
        // Only a key of 16 to 128 printable characters without quotes or backslashes is taken (R14).
        if (preg_match(self::DES_KEY_LINE, $cfg_text, $m)) {
            $cfg = (string) file_get_contents($cfg_file);
            $new = preg_replace_callback('/\$config\[\'des_key\'\]\s*=\s*\'[^\']*\';/', static function () use ($m) { return '$config[\'des_key\'] = ' . $m[1] . ';'; }, $cfg, 1, $n);
            $tmp = $cfg_file . '.tmp';
            if ($n !== 1 || file_put_contents($tmp, $new, LOCK_EX) === false || !@chmod($tmp, 0640) || !rename($tmp, $cfg_file)) {
                @unlink($tmp);
                throw new RuntimeException('Data restored, but the encryption key could not be written to config/synapse.inc.php.');
            }
        }
        // the key ring of a 3.6 or later backup: its keys open the restored secrets (a 3.5 backup has none: the
        // restored values are sm1 under the restored des_key, and this server's ring stays)
        $keys = self::backup_keys((string) base64_decode($backup['config']));
        if ($keys && !synapse_keys::write_config($cfg_file, $keys)) {
            throw new RuntimeException('Data restored, but the encryption keys could not be written to config/synapse.inc.php.');
        }

        // the newest three copies from before a restore are kept, and the oldest one too (the data before the first
        // restore, which repeated restores must not push out)
        $old = glob($dir . '/before-restore-*.db') ?: [];
        rsort($old);
        foreach (array_slice($old, self::KEEP_BEFORE_RESTORE, -1) as $f) {
            @unlink($f);
        }

        return $before;
    }

    /**
     * synapse_keys, synapse_key_id and (3.6.2) synapse_hmac_key from a backup's config text, read by pattern (the
     * text is never run). Only well-formed ids and 32-byte keys are taken; null when there is no complete ring.
     */
    public static function backup_keys($text)
    {
        if (!preg_match("/^\\\$config\\['synapse_keys'\\]\\s*=\\s*\\[([^\\]\\n]*)\\];\\s*$/m", $text, $km)
            || !preg_match("/^\\\$config\\['synapse_key_id'\\]\\s*=\\s*'(k[0-9]{1,6})';\\s*$/m", $text, $idm)) {
            return null;
        }
        preg_match_all("~'(k[0-9]{1,6})' => '([A-Za-z0-9+/]{43}=)'~", $km[1], $pairs, PREG_SET_ORDER);
        $keys = [];
        foreach ($pairs as [, $kid, $b64]) {
            $keys[$kid] = $b64;
        }

        if (!isset($keys[$idm[1]]) || strlen(base64_decode($keys[$idm[1]], true)) !== 32) {
            return null;
        }
        $out = ['synapse_keys' => $keys, 'synapse_key_id' => $idm[1]];
        // 3.6.2: the HMAC key of trusted-device hashes, so restored devices stay trusted
        if (preg_match("~^\\\$config\\['synapse_hmac_key'\\]\\s*=\\s*'([A-Za-z0-9+/]{43}=)';\\s*$~m", $text, $hm)) {
            $out['synapse_hmac_key'] = $hm[1];
        }

        return $out;
    }

    /** Consistent copy of a live (WAL) database */
    public static function snapshot($db_file, $to)
    {
        $pdo = new PDO('sqlite:' . $db_file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->exec('VACUUM INTO ' . $pdo->quote($to));
        @chmod($to, 0640);

        return $to;
    }

    public static function key_to_text($key)
    {
        return trim(chunk_split(synapse_totp::base32_encode($key), 4, ' '));
    }

    public static function key_from_text($text)
    {
        $b32 = strtoupper(preg_replace('/[\s-]+/', '', (string) $text));
        if (!preg_match('/^[A-Z2-7]{52}$/', $b32)) {
            return null;
        }
        $key = synapse_totp::base32_decode($b32);

        return strlen($key) === 32 ? $key : null;
    }

    /** true for null/empty or a serialize() string holding only scalars and arrays */
    public static function plain_serialized($s)
    {
        if ($s === null || $s === '') {
            return true;
        }
        $v = @unserialize((string) $s, ['allowed_classes' => false]);
        if ($v === false && $s !== 'b:0;') {
            return false;
        }
        $ok = true;
        if (is_array($v)) {
            array_walk_recursive($v, static function ($x) use (&$ok) { $ok = $ok && !is_object($x); });
        }

        return $ok && !is_object($v);
    }

    private static function tables(PDO $pdo, $schema = 'main')
    {
        return $pdo->query("SELECT name FROM {$schema}.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function columns(PDO $pdo, $schema, $table)
    {
        return array_column($pdo->query("PRAGMA {$schema}.table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }
}
