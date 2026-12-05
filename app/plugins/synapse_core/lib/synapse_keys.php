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
 * The install's key ring (CORE-002..004): created in config/synapse.inc.php on the first request after the update to
 * 3.6, then every stored secret is re-encrypted with it (sm1 to sm2). The admin panel can rotate it.
 *
 * Stored secrets and their owners (the associated data of sm2):
 *   synapse_factors (otp) data.secret      otp:<user id>
 *   users.preferences synapse_otp.secret   otp:<user id>   (before schema 3)
 *   synapse_sendas.password                sendas:<user id>
 *   synapse_inbox.password                 inbox:<user id>
 *   synapse_admins.totp_secret             admin:<admin id>
 *   synapse_settings b2_app_key            b2:admin   (mailbox backups: the B2 application key)
 *   synapse_settings b2_auth, b2_names     b2:auth, b2:names   (keys made from the backup recovery key)
 *   synapse_b2_servers master_password     b2:server:<id>      (mailbox backups: a mail server's master login)
 *   synapse_b2_mailboxes password          b2:mbox:<id>        (mailbox backups: a stored mailbox password)
 */
class synapse_keys
{
    /**
     * Creates the key ring, and the HMAC key for device and code hashes (3.6.2), when the config has none and can be
     * written (synapse_core re-encrypts afterwards). An install that has a ring only gets the HMAC key added; a
     * request that finds the key lock busy leaves that to the next one.
     */
    public static function ensure()
    {
        $rc = rcube::get_instance();
        $has_ring = (bool) $rc->config->get('synapse_keys');
        if ($has_ring && $rc->config->get('synapse_hmac_key')) {
            return null;
        }
        $file = self::config_file();
        if (!is_file($file) || !is_writable(dirname($file))) {
            return null; // the 3.5 format stays in use; Admin > Overview says why
        }
        $lock = self::lock(!$has_ring, $opened);
        if (!$lock) {
            if (!$opened) {
                rcube::write_log('errors', 'SynapseMail: temp/synapse-keys.lock could not be opened, so the missing keys were not created; check that temp/ is writable');
            }

            return null;
        }
        $made = null;
        try {
            // another request may have written them while this one waited
            $found = self::read_config($file);
            $add = [];
            if (empty($found['synapse_keys'])) {
                $add = ['synapse_keys' => ['k1' => synapse_secret::new_key()], 'synapse_key_id' => 'k1'];
            }
            if (empty($found['synapse_hmac_key'])) {
                $add['synapse_hmac_key'] = synapse_secret::new_key();
            }
            if ($add && !self::write_config($file, $add)) {
                return ['ok' => false, 'error' => 'config/synapse.inc.php could not be written'];
            }
            $found = $add + $found;
            $rc->config->set('synapse_keys', $found['synapse_keys']);
            $rc->config->set('synapse_key_id', $found['synapse_key_id'] ?? '');
            $rc->config->set('synapse_hmac_key', $found['synapse_hmac_key']);
            $made = $add;
        } finally {
            self::unlock($lock);
        }
        if (isset($made['synapse_keys'])) {
            rcube::write_log('synapse_security', 'SynapseMail key ring created in config/synapse.inc.php (k1)');

            return ['ok' => true, 'kid' => 'k1'];
        }
        if ($made) {
            rcube::write_log('synapse_security', 'SynapseMail HMAC key for device and code hashes added to config/synapse.inc.php');
        }

        return null;
    }

    /**
     * New current key; stored secrets are re-encrypted with it. Every older key stays in the ring until a scan shows
     * that no stored value uses it any more (then only the previous key is kept, for values still on their way in
     * sessions), so a value missed by a parallel write, a time limit or a crash can always still be read.
     */
    public static function rotate()
    {
        $rc = rcube::get_instance();
        $file = self::config_file();
        $lock = self::lock();
        if (!$lock) {
            return ['ok' => false, 'error' => 'the key lock in temp/ could not be taken'];
        }
        try {
            // the ring as it is in the file now: a rotation that finished while this one waited is built on (review P4)
            $found = self::read_config($file);
            $old = (array) ($found['synapse_keys'] ?? []);
            $cur = (string) ($found['synapse_key_id'] ?? '');
            if (!$old || !isset($old[$cur])) {
                return ['ok' => false, 'error' => 'this install has no key ring yet'];
            }
            $kid = synapse_secret::next_kid(array_keys($old));
            $all = $old + [$kid => synapse_secret::new_key()];
            // 1. the new key joins the ring; nothing is dropped yet
            if (!self::write_config($file, ['synapse_keys' => $all, 'synapse_key_id' => $kid])) {
                return ['ok' => false, 'error' => 'config/synapse.inc.php could not be written'];
            }
            $rc->config->set('synapse_keys', $all);
            $rc->config->set('synapse_key_id', $kid);
            $ring = synapse_secret::make_ring($all, $kid, (string) $rc->config->get('des_key'));
            $res = ['ok' => true, 'kid' => $kid] + self::rekey_all($rc->get_dbh(), $ring);
            // 2. keys that no stored value uses any more leave the ring (the previous one stays for sessions)
            $used = self::used_kids($rc->get_dbh());
            $keep = array_intersect_key($all, array_flip(array_unique(array_merge([$cur, $kid], $used))));
            if (count($keep) < count($all) && self::write_config($file, ['synapse_keys' => $keep, 'synapse_key_id' => $kid])) {
                $rc->config->set('synapse_keys', $keep);
            }
            $res['keys'] = array_keys((array) $rc->config->get('synapse_keys'));
            // recorded while the lock is held, so no request repeats the re-encryption after it (review P4)
            if (class_exists('synapse_core', false)) {
                synapse_core::set_setting('keys_kid', $kid);
            }
        } finally {
            self::unlock($lock);
        }
        rcube::write_log('synapse_security', "SynapseMail key rotated to {$kid}; stored secrets re-encrypted: {$res['done']}, unreadable: {$res['failed']}; keys kept: " . implode(', ', $res['keys']));

        return $res;
    }

    /**
     * Where stored secrets live: for each place a list of row ids, a read (current stored text, the secret, its owner)
     * and a compare-and-swap write that changes the row only if it still holds what was read.
     */
    private static function locations($db)
    {
        $rows = static function ($sql, ...$args) use ($db) {
            $res = $db->query($sql, ...$args);
            $out = [];
            while ($res && ($r = $db->fetch_assoc($res))) {
                $out[] = $r;
            }

            return $out;
        };
        $one = static function ($sql, ...$args) use ($rows) {
            return $rows($sql, ...$args)[0] ?? null;
        };
        $L = [];
        foreach (['synapse_sendas' => 'sendas', 'synapse_inbox' => 'inbox'] as $table => $owner) {
            $t = $db->table_name($table, true);
            $L[] = [
                'ids' => static function () use ($rows, $t) { return array_column($rows("SELECT `identity_id` FROM {$t} WHERE `password` <> ''"), 'identity_id'); },
                'read' => static function ($id) use ($one, $t, $owner) {
                    $r = $one("SELECT `user_id`, `password` FROM {$t} WHERE `identity_id` = ?", $id);

                    return $r && $r['password'] !== '' ? ['raw' => $r['password'], 'secret' => $r['password'], 'owner' => $owner . ':' . $r['user_id']] : null;
                },
                'write' => static function ($id, array $cur, $new) use ($db, $t) {
                    return $db->query("UPDATE {$t} SET `password` = ? WHERE `identity_id` = ? AND `password` = ?", $new, $id, $cur['raw']);
                },
            ];
        }
        $t = $db->table_name('synapse_admins', true);
        $L[] = [
            'ids' => static function () use ($rows, $t) { return array_column($rows("SELECT `id` FROM {$t}"), 'id'); },
            'read' => static function ($id) use ($one, $t) {
                $r = $one("SELECT `totp_secret` FROM {$t} WHERE `id` = ?", $id);

                return $r && $r['totp_secret'] !== '' ? ['raw' => $r['totp_secret'], 'secret' => $r['totp_secret'], 'owner' => 'admin:' . $id] : null;
            },
            'write' => static function ($id, array $cur, $new) use ($db, $t) {
                return $db->query("UPDATE {$t} SET `totp_secret` = ? WHERE `id` = ? AND `totp_secret` = ?", $new, $id, $cur['raw']);
            },
        ];
        $t = $db->table_name('synapse_factors', true);
        $L[] = [
            'ids' => static function () use ($rows, $t) { return array_column($rows("SELECT `user_id` FROM {$t} WHERE `kind` = 'otp'"), 'user_id'); },
            'read' => static function ($id) use ($one, $t) {
                $r = $one("SELECT `data` FROM {$t} WHERE `user_id` = ? AND `kind` = 'otp'", $id);
                $d = $r ? json_decode((string) $r['data'], true) : null;

                return is_array($d) && !empty($d['secret']) ? ['raw' => $r['data'], 'secret' => (string) $d['secret'], 'owner' => 'otp:' . $id, 'data' => $d] : null;
            },
            'write' => static function ($id, array $cur, $new) use ($db, $t) {
                $d = $cur['data'];
                $d['secret'] = $new;

                return $db->query("UPDATE {$t} SET `data` = ? WHERE `user_id` = ? AND `kind` = 'otp' AND `data` = ?", json_encode($d, JSON_UNESCAPED_SLASHES), $id, $cur['raw']);
            },
        ];
        $t = $db->table_name('users', true);
        $L[] = [
            'ids' => static function () use ($rows, $t) { return array_column($rows("SELECT `user_id` FROM {$t} WHERE `preferences` LIKE ?", '%synapse_otp%'), 'user_id'); },
            'read' => static function ($id) use ($one, $t) {
                $r = $one("SELECT `preferences` FROM {$t} WHERE `user_id` = ?", $id);
                $p = $r ? @unserialize((string) $r['preferences'], ['allowed_classes' => false]) : null;
                $secret = is_array($p) && is_array($p['synapse_otp'] ?? null) ? (string) ($p['synapse_otp']['secret'] ?? '') : '';

                return $secret !== '' ? ['raw' => $r['preferences'], 'secret' => $secret, 'owner' => 'otp:' . $id, 'prefs' => $p] : null;
            },
            'write' => static function ($id, array $cur, $new) use ($db, $t) {
                $p = $cur['prefs'];
                $p['synapse_otp']['secret'] = $new;

                return $db->query("UPDATE {$t} SET `preferences` = ? WHERE `user_id` = ? AND `preferences` = ?", serialize($p), $id, $cur['raw']);
            },
        ];
        // mailbox backups (CE-015): the B2 application key and the keys made from the recovery key
        $t = $db->table_name('synapse_settings', true);
        $sealed = ['b2_app_key' => 'b2:admin', 'b2_auth' => 'b2:auth', 'b2_names' => 'b2:names'];
        $L[] = [
            'ids' => static function () use ($rows, $t, $sealed) {
                $keys = array_keys($sealed);

                return array_column($rows("SELECT `k` FROM {$t} WHERE `v` <> '' AND `k` IN (" . implode(', ', array_fill(0, count($keys), '?')) . ')', ...$keys), 'k');
            },
            'read' => static function ($id) use ($one, $t, $sealed) {
                $r = isset($sealed[$id]) ? $one("SELECT `v` FROM {$t} WHERE `k` = ?", $id) : null;

                return $r && $r['v'] !== '' ? ['raw' => $r['v'], 'secret' => $r['v'], 'owner' => $sealed[$id]] : null;
            },
            'write' => static function ($id, array $cur, $new) use ($db, $t) {
                return $db->query("UPDATE {$t} SET `v` = ? WHERE `k` = ? AND `v` = ?", $new, $id, $cur['raw']);
            },
        ];
        // mailbox backups, part b: master logins of the mail servers and mailbox passwords (R2, R3)
        foreach (['synapse_b2_servers' => ['master_password', 'b2:server:'], 'synapse_b2_mailboxes' => ['password', 'b2:mbox:']] as $table => [$col, $ctx]) {
            $t = $db->table_name($table, true);
            $L[] = [
                'ids' => static function () use ($rows, $t, $col) {
                    try {
                        return array_column($rows("SELECT `id` FROM {$t} WHERE `{$col}` <> ''"), 'id');
                    } catch (Throwable $e) {
                        return []; // a database before schema 7 has no such table yet
                    }
                },
                'read' => static function ($id) use ($one, $t, $col, $ctx) {
                    $r = $one("SELECT `{$col}` AS v FROM {$t} WHERE `id` = ?", $id);

                    return $r && $r['v'] !== '' ? ['raw' => $r['v'], 'secret' => $r['v'], 'owner' => $ctx . $id] : null;
                },
                'write' => static function ($id, array $cur, $new) use ($db, $t, $col) {
                    return $db->query("UPDATE {$t} SET `{$col}` = ? WHERE `id` = ? AND `{$col}` = ?", $new, $id, $cur['raw']);
                },
            ];
        }

        return $L;
    }

    /**
     * Re-encrypts every stored secret that is not on the current key (sm1, or an older kid). Each row is changed by
     * compare-and-swap; a row changed in parallel is read again and tried again, so it is never counted as done while
     * it still holds the old value. Unreadable values are left as they are.
     *
     * @return array done, kept (already current or gone), failed (unreadable, or still changing after five tries)
     */
    public static function rekey_all($db, ?array $ring = null)
    {
        $ring = $ring ?? synapse_secret::ring();
        $out = ['done' => 0, 'kept' => 0, 'failed' => 0];
        foreach (self::locations($db) as $loc) {
            foreach ($loc['ids']() as $id) {
                $out[self::rekey_one($loc, $id, $ring, $db)]++;
            }
        }

        return $out;
    }

    /** @return string done, kept or failed */
    private static function rekey_one(array $loc, $id, array $ring, $db)
    {
        for ($try = 0; $try < 5; $try++) {
            $cur = $loc['read']($id);
            if ($cur === null || synapse_secret::is_current($cur['secret'], $ring)) {
                return 'kept';
            }
            $plain = synapse_secret::open($cur['secret'], $cur['owner'], $ring);
            if ($plain === null) {
                return 'failed';
            }
            $res = $loc['write']($id, $cur, synapse_secret::seal($plain, $cur['owner'], $ring));
            if ($res !== false && (!method_exists($db, 'is_error') || !$db->is_error($res)) && (int) $db->affected_rows($res) === 1) {
                return 'done';
            }
            // 0 rows: the row changed in parallel; read it again
        }

        return 'failed';
    }

    /** Key ids that stored values use now ('sm1' for values in the 3.5 format) */
    public static function used_kids($db)
    {
        $used = [];
        foreach (self::locations($db) as $loc) {
            foreach ($loc['ids']() as $id) {
                $cur = $loc['read']($id);
                if ($cur !== null && preg_match('/^sm2:(k[0-9]{1,6}):/', $cur['secret'], $m)) {
                    $used[$m[1]] = true;
                } elseif ($cur !== null && strpos($cur['secret'], 'sm1:') === 0) {
                    $used['sm1'] = true;
                }
            }
        }

        return array_keys($used);
    }

    /**
     * Runs $fn while holding the key lock (one re-encryption at a time). With $wait false nothing runs while
     * another request holds it (null is returned): webmail requests do not queue behind a long re-encryption.
     */
    public static function locked(callable $fn, $wait = true)
    {
        $lock = self::lock($wait);
        if (!$wait && !$lock) {
            return null;
        }
        try {
            return $fn();
        } finally {
            self::unlock($lock);
        }
    }

    /** For the admin panel: key ring state and how many stored secrets are on the current key */
    public static function status($db)
    {
        $ring = synapse_secret::ring();
        $file = self::config_file();
        $total = $current = 0;
        foreach (['synapse_sendas' => 'password', 'synapse_inbox' => 'password', 'synapse_admins' => 'totp_secret'] as $table => $col) {
            $t = $db->table_name($table, true);
            $res = $db->query("SELECT `{$col}` AS v FROM {$t} WHERE `{$col}` <> ''");
            while ($res && ($row = $db->fetch_assoc($res))) {
                $total++;
                $current += synapse_secret::is_current($row['v'], $ring) ? 1 : 0;
            }
        }

        $t = $db->table_name('synapse_factors', true);
        $res = $db->query("SELECT `data` FROM {$t} WHERE `kind` = 'otp'");
        while ($res && ($row = $db->fetch_assoc($res))) {
            $data = json_decode((string) $row['data'], true);
            if (is_array($data) && !empty($data['secret'])) {
                $total++;
                $current += synapse_secret::is_current($data['secret'], $ring) ? 1 : 0;
            }
        }
        $t = $db->table_name('users', true);
        $res = $db->query("SELECT `preferences` FROM {$t} WHERE `preferences` LIKE ?", '%synapse_otp%');
        while ($res && ($row = $db->fetch_assoc($res))) {
            $prefs = @unserialize((string) $row['preferences'], ['allowed_classes' => false]);
            if (is_array($prefs) && !empty($prefs['synapse_otp']['secret'])) {
                $total++;
                $current += synapse_secret::is_current($prefs['synapse_otp']['secret'], $ring) ? 1 : 0;
            }
        }

        return ['kid' => $ring['current'], 'keys' => array_keys($ring['keys']), 'total' => $total, 'current' => $current,
            'writable' => is_file($file) && is_writable(dirname($file))];
    }

    /* ---------------- config/synapse.inc.php ---------------- */

    public static function config_file()
    {
        return INSTALL_PATH . 'config/synapse.inc.php';
    }

    /** The $config values a config file sets (read in its own scope, nothing else runs) */
    public static function read_config($file)
    {
        $read = static function ($__file) {
            $config = [];
            include $__file;

            return $config;
        };

        return is_file($file) ? (array) $read($file) : [];
    }

    /**
     * Sets top-level values in the config file (a line each, replaced in place or appended), atomically. Values are
     * strings or flat arrays of strings.
     */
    public static function write_config($file, array $values)
    {
        $cfg = (string) @file_get_contents($file);
        if ($cfg === '') {
            return false;
        }
        foreach ($values as $name => $value) {
            $line = '$config[' . var_export((string) $name, true) . '] = ' . self::export($value) . ';';
            $re = '/^\$config\[\'' . preg_quote((string) $name, '/') . '\'\].*$/m';
            $cfg = preg_match($re, $cfg) ? preg_replace_callback($re, static function () use ($line) { return $line; }, $cfg, 1)
                : rtrim($cfg) . "\n" . $line . "\n";
        }
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, $cfg, LOCK_EX) === false || !@chmod($tmp, 0640) || !rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return true;
    }

    /** One line of PHP for a string or a flat array of strings */
    private static function export($value)
    {
        if (!is_array($value)) {
            return var_export((string) $value, true);
        }
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = var_export((string) $k, true) . ' => ' . var_export((string) $v, true);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /** The key lock, or null when it cannot be opened, cannot be taken, or (with $wait false) is busy */
    private static function lock($wait = true, &$opened = null)
    {
        $dir = rcube::get_instance()->config->get('temp_dir') ?: INSTALL_PATH . 'temp';
        $lock = @fopen(rtrim($dir, '/') . '/synapse-keys.lock', 'c');
        $opened = (bool) $lock;
        if ($lock && !flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $lock = null;
        }

        return $lock ?: null;
    }

    private static function unlock($lock)
    {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
