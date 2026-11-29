<?php

/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io. All rights reserved.
 * Developed by Milad Ahmadipour (https://milad.io).
 *
 * Licensed under the Creative Commons Attribution-NonCommercial-NoDerivatives 4.0
 * International License (CC BY-NC-ND 4.0). You may use and share it free of charge
 * with attribution. You may not modify it, distribute modified versions, or sell it.
 * https://creativecommons.org/licenses/by-nc-nd/4.0/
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
 */
class synapse_keys
{
    /** Creates the key ring when the config has none and can be written (synapse_core re-encrypts afterwards) */
    public static function ensure()
    {
        $rc = rcube::get_instance();
        if ($rc->config->get('synapse_keys')) {
            return null;
        }
        $file = self::config_file();
        if (!is_file($file) || !is_writable(dirname($file))) {
            return null; // the 3.5 format stays in use; Admin > Overview says why
        }
        $lock = self::lock();
        try {
            // another request may have written the ring while this one waited
            $found = self::read_config($file);
            if (!empty($found['synapse_keys'])) {
                $rc->config->set('synapse_keys', $found['synapse_keys']);
                $rc->config->set('synapse_key_id', $found['synapse_key_id'] ?? '');

                return null;
            }
            $ring = ['k1' => synapse_secret::new_key()];
            if (!self::write_config($file, ['synapse_keys' => $ring, 'synapse_key_id' => 'k1'])) {
                return ['ok' => false, 'error' => 'config/synapse.inc.php could not be written'];
            }
            $rc->config->set('synapse_keys', $ring);
            $rc->config->set('synapse_key_id', 'k1');
        } finally {
            self::unlock($lock);
        }
        rcube::write_log('synapse_security', 'SynapseMail key ring created in config/synapse.inc.php (k1)');

        return ['ok' => true, 'kid' => 'k1'];
    }

    /**
     * New current key; stored secrets are re-encrypted with it. The previous key stays in the ring for values that
     * are still on their way (sessions); older ones are removed.
     */
    public static function rotate()
    {
        $rc = rcube::get_instance();
        $file = self::config_file();
        $lock = self::lock();
        try {
            $old = (array) $rc->config->get('synapse_keys');
            $cur = (string) $rc->config->get('synapse_key_id');
            if (!$old || !isset($old[$cur])) {
                return ['ok' => false, 'error' => 'this install has no key ring yet'];
            }
            $kid = synapse_secret::next_kid(array_keys($old));
            $ring = [$cur => $old[$cur], $kid => synapse_secret::new_key()];
            if (!self::write_config($file, ['synapse_keys' => $ring, 'synapse_key_id' => $kid])) {
                return ['ok' => false, 'error' => 'config/synapse.inc.php could not be written'];
            }
            $rc->config->set('synapse_keys', $ring);
            $rc->config->set('synapse_key_id', $kid);
            // values of keys that were dropped now can only be read with the old ring: re-encrypt with both
            $res = ['ok' => true, 'kid' => $kid] + self::rekey_all($rc->get_dbh(), synapse_secret::make_ring($old + $ring, $kid, (string) $rc->config->get('des_key')));
        } finally {
            self::unlock($lock);
        }
        rcube::write_log('synapse_security', "SynapseMail key rotated to {$kid}; stored secrets re-encrypted: {$res['done']}, unreadable: {$res['failed']}");

        return $res;
    }

    /**
     * Re-encrypts every stored secret that is not on the current key (sm1, or an older kid). Each row is changed by
     * compare-and-swap, so a value written in parallel is never overwritten. Unreadable values are left as they are.
     *
     * @return array done, kept (already current), failed (unreadable)
     */
    public static function rekey_all($db, ?array $ring = null)
    {
        $ring = $ring ?? synapse_secret::ring();
        $out = ['done' => 0, 'kept' => 0, 'failed' => 0];
        $count = static function ($r) use (&$out) {
            $out[$r]++;
        };
        foreach (['synapse_sendas' => 'sendas', 'synapse_inbox' => 'inbox'] as $table => $owner) {
            $t = $db->table_name($table, true);
            $res = $db->query("SELECT `identity_id`, `user_id`, `password` FROM {$t} WHERE `password` <> ''");
            $rows = [];
            while ($res && ($row = $db->fetch_assoc($res))) {
                $rows[] = $row;
            }
            foreach ($rows as $row) {
                $count(self::rekey_value($row['password'], $owner . ':' . $row['user_id'], $ring, static function ($new) use ($db, $t, $row) {
                    return $db->query("UPDATE {$t} SET `password` = ? WHERE `identity_id` = ? AND `password` = ?", $new, $row['identity_id'], $row['password']);
                }, $db));
            }
        }
        $t = $db->table_name('synapse_admins', true);
        $res = $db->query("SELECT `id`, `totp_secret` FROM {$t}");
        $rows = [];
        while ($res && ($row = $db->fetch_assoc($res))) {
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            $count(self::rekey_value($row['totp_secret'], 'admin:' . $row['id'], $ring, static function ($new) use ($db, $t, $row) {
                return $db->query("UPDATE {$t} SET `totp_secret` = ? WHERE `id` = ? AND `totp_secret` = ?", $new, $row['id'], $row['totp_secret']);
            }, $db));
        }
        // authenticator secrets: the factor table (schema 3), and preferences not migrated yet
        $t = $db->table_name('synapse_factors', true);
        $res = $db->query("SELECT `user_id`, `kind`, `data` FROM {$t} WHERE `kind` = 'otp'");
        $rows = [];
        while ($res && ($row = $db->fetch_assoc($res))) {
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            $data = json_decode((string) $row['data'], true);
            if (!is_array($data) || empty($data['secret'])) {
                continue;
            }
            $count(self::rekey_value((string) $data['secret'], 'otp:' . $row['user_id'], $ring, static function ($new) use ($db, $t, $row, $data) {
                $data['secret'] = $new;

                return $db->query("UPDATE {$t} SET `data` = ? WHERE `user_id` = ? AND `kind` = 'otp' AND `data` = ?", json_encode($data, JSON_UNESCAPED_SLASHES), $row['user_id'], $row['data']);
            }, $db));
        }
        $t = $db->table_name('users', true);
        $res = $db->query("SELECT `user_id`, `preferences` FROM {$t} WHERE `preferences` LIKE ?", '%synapse_otp%');
        $rows = [];
        while ($res && ($row = $db->fetch_assoc($res))) {
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            $prefs = @unserialize((string) $row['preferences'], ['allowed_classes' => false]);
            $secret = is_array($prefs) && is_array($prefs['synapse_otp'] ?? null) ? (string) ($prefs['synapse_otp']['secret'] ?? '') : '';
            if ($secret === '') {
                continue;
            }
            $count(self::rekey_value($secret, 'otp:' . $row['user_id'], $ring, static function ($new) use ($db, $t, $row, $prefs) {
                $prefs['synapse_otp']['secret'] = $new;

                return $db->query("UPDATE {$t} SET `preferences` = ? WHERE `user_id` = ? AND `preferences` = ?", serialize($prefs), $row['user_id'], $row['preferences']);
            }, $db));
        }

        return $out;
    }

    /** @return string done, kept or failed */
    private static function rekey_value($stored, $context, array $ring, callable $write, $db)
    {
        if (synapse_secret::is_current($stored, $ring)) {
            return 'kept';
        }
        $plain = synapse_secret::open($stored, $context, $ring);
        if ($plain === null) {
            return 'failed';
        }
        $res = $write(synapse_secret::seal($plain, $context, $ring));

        // 0 rows: changed in parallel, so the new value was written with the current key by that request
        return $res !== false && (!method_exists($db, 'is_error') || !$db->is_error($res)) ? 'done' : 'failed';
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

    private static function lock()
    {
        $dir = rcube::get_instance()->config->get('temp_dir') ?: INSTALL_PATH . 'temp';
        $lock = @fopen(rtrim($dir, '/') . '/synapse-keys.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }

        return $lock;
    }

    private static function unlock($lock)
    {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
