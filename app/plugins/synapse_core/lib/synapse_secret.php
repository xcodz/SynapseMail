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
 * Authenticated encryption (AES-256-GCM) for small secrets stored in the database, such as 2FA keys and mailbox
 * passwords, so a database copy alone does not reveal them.
 *
 * - sm2:<kid>:<data> (3.6): a key from the install's key ring ($config['synapse_keys'], one id is current), and the
 *   owner of the value (for example "inbox:<user id>") as associated data, so a value moved to another user or
 *   another kind of secret does not open. The binding is per user and kind, not per row: a value moved between two
 *   rows of the same user and kind (two inbox passwords) still opens. seal() and open().
 * - sm1:<data> (3.5): a key derived from des_key, which Roundcube also uses. Still read by open(), written only
 *   while an install has no key ring (config not writable). encrypt() and decrypt().
 * - purpose_key(): separate keys for device cookies, Send As codes and session ids. They come from the install's
 *   HMAC key ($config['synapse_hmac_key'], 3.6.2), which a key rotation does not change, so trusted devices stay
 *   trusted after a rotation. purpose_keys() also lists the keys older versions used, for lookups.
 */
class synapse_secret
{
    private const PREFIX = 'sm1:';
    private const PREFIX2 = 'sm2:';
    private const KID = '/^k[0-9]{1,6}$/';

    public static function encrypt($plain, $install_key)
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt((string) $plain, 'aes-256-gcm', self::key($install_key), OPENSSL_RAW_DATA, $iv, $tag);

        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /** @return string|null null when the value was tampered with or the key is wrong */
    public static function decrypt($stored, $install_key)
    {
        if (strpos((string) $stored, self::PREFIX) !== 0 || ($raw = base64_decode(substr($stored, strlen(self::PREFIX)), true)) === false || strlen($raw) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($install_key), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? null : $plain;
    }

    /** Secret part of the admin panel address, e.g. "k7f2-9xq4-m3pz-8w1d" (about 79 bits; no 0/o/1/l/i) */
    public static function admin_key()
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $key = '';
        for ($i = 0; $i < 16; $i++) {
            $key .= ($i && $i % 4 === 0 ? '-' : '') . $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $key;
    }

    /** config/ADMIN-URL.txt: where the admin finds the panel address in the file manager */
    public static function write_admin_note($root, $url)
    {
        $fallback = preg_replace('#/admin/([^/]+)$#', '/admin.php?k=$1', $url);
        $text = "SynapseMail admin panel\n=======================\n\n" . $url . "\n\n"
            . "If your server ignores .htaccess (e.g. nginx), use:\n" . $fallback . "\n\n"
            . "Keep this address private: without it the admin panel answers \"404 Not Found\".\n"
            . "A new address can be generated in Admin > Security. Written " . gmdate('Y-m-d H:i') . " UTC.\n";
        $file = $root . 'config/ADMIN-URL.txt';
        $ok = file_put_contents($file, $text, LOCK_EX) !== false;
        @chmod($file, 0640);

        return $ok;
    }

    private static function key($install_key)
    {
        return hash_hkdf('sha256', (string) $install_key, 32, 'synapsemail-secret-v1');
    }

    /* ---------------- key ring (3.6) ---------------- */

    /**
     * The install's key ring from the config: current key id (null when there is none), keys by id (32 raw bytes)
     * and the 3.5 key (des_key) for sm1 values.
     */
    public static function ring()
    {
        $config = rcube::get_instance()->config;

        return self::make_ring((array) $config->get('synapse_keys'), (string) $config->get('synapse_key_id'), (string) $config->get('des_key'),
            (string) $config->get('synapse_hmac_key'));
    }

    /**
     * Reads the key ring from config/synapse.inc.php again, once per request; true when it brought new keys.
     */
    public static function reload()
    {
        static $done = false;
        if ($done || !class_exists('synapse_keys') || !defined('INSTALL_PATH')) {
            return false;
        }
        $done = true;
        $found = synapse_keys::read_config(synapse_keys::config_file());
        $config = rcube::get_instance()->config;
        if (empty($found['synapse_keys']) || $found['synapse_keys'] == $config->get('synapse_keys')) {
            return false;
        }
        $config->set('synapse_keys', $found['synapse_keys']);
        $config->set('synapse_key_id', $found['synapse_key_id'] ?? '');

        return true;
    }

    /**
     * @param array $keys key id => base64 of 32 bytes (as in the config); invalid entries are left out
     * @param string $hmac base64 of the 32-byte HMAC key (3.6.2), or '' when the install has none yet
     */
    public static function make_ring(array $keys, $current, $legacy = '', $hmac = '')
    {
        $raw = base64_decode((string) $hmac, true);
        $ring = ['current' => null, 'keys' => [], 'legacy' => (string) $legacy, 'hmac' => $raw !== false && strlen($raw) === 32 ? $raw : null];
        foreach ($keys as $kid => $b64) {
            $raw = base64_decode((string) $b64, true);
            if (preg_match(self::KID, (string) $kid) && $raw !== false && strlen($raw) === 32) {
                $ring['keys'][(string) $kid] = $raw;
            }
        }
        $ring['current'] = isset($ring['keys'][(string) $current]) ? (string) $current : null;

        return $ring;
    }

    /** A new key for the ring: base64 of 32 random bytes */
    public static function new_key()
    {
        return base64_encode(random_bytes(32));
    }

    /** The id after the highest one in use: k1, k2, ... */
    public static function next_kid(array $kids)
    {
        $n = 0;
        foreach ($kids as $kid) {
            if (preg_match(self::KID, (string) $kid)) {
                $n = max($n, (int) substr((string) $kid, 1));
            }
        }

        return 'k' . ($n + 1);
    }

    /** Encrypts a value for its owner ($context, e.g. "otp:<user id>") with the current key; sm1 while there is no ring */
    public static function seal($plain, $context, ?array $ring = null)
    {
        $ring = $ring ?? self::ring();
        if ($ring['current'] === null) {
            return self::encrypt($plain, $ring['legacy']);
        }
        $kid = $ring['current'];
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt((string) $plain, 'aes-256-gcm', self::subkey($ring['keys'][$kid], 'secret'), OPENSSL_RAW_DATA, $iv, $tag, self::aad($kid, $context));

        return self::PREFIX2 . $kid . ':' . base64_encode($iv . $tag . $ct);
    }

    /** @return string|null the value, or null when it was changed, belongs to another owner or its key is gone */
    public static function open($stored, $context, ?array $ring = null)
    {
        // a value sealed by a rotation that finished after this request loaded its config: the ring is read again
        // from the file, once per request (A2)
        if ($ring === null && preg_match('~^sm2:(k[0-9]{1,6}):~', (string) $stored, $m) && !isset(($ring = self::ring())['keys'][$m[1]])
            && self::reload()) {
            $ring = self::ring();
        }
        $ring = $ring ?? self::ring();
        $stored = (string) $stored;
        if (strpos($stored, self::PREFIX) === 0) {
            return $ring['legacy'] !== '' ? self::decrypt($stored, $ring['legacy']) : null;
        }
        if (!preg_match('~^sm2:(k[0-9]{1,6}):([A-Za-z0-9+/]+={0,2})$~', $stored, $m) || !isset($ring['keys'][$m[1]])
            || ($raw = base64_decode($m[2], true)) === false || strlen($raw) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::subkey($ring['keys'][$m[1]], 'secret'), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), self::aad($m[1], $context));

        return $plain === false ? null : $plain;
    }

    /** True when the value is sealed with the ring's current key (nothing to re-encrypt) */
    public static function is_current($stored, ?array $ring = null)
    {
        $ring = $ring ?? self::ring();

        return $ring['current'] !== null && strpos((string) $stored, self::PREFIX2 . $ring['current'] . ':') === 0;
    }

    /**
     * A key for one job ('device' cookies, 'sendas-code' hashes, 'session-ref' ids): from the HMAC key, which a
     * rotation does not change; from the current ring key on an install that has no HMAC key yet (3.6.0, 3.6.1); from
     * the 3.5 key while there is no ring. Never the key that encrypts stored secrets.
     */
    public static function purpose_key($purpose, ?array $ring = null)
    {
        return self::purpose_keys($purpose, $ring)[0];
    }

    /**
     * Every key a value of this job may have been made with, the one purpose_key() gives first: the HMAC key, then
     * each ring key (current first; 3.6.0 and 3.6.1 used the current one), then the 3.5 key. A lookup that matches
     * a later one renews the value with the first (A1).
     */
    public static function purpose_keys($purpose, ?array $ring = null)
    {
        $ring = $ring ?? self::ring();
        $out = [];
        if (!empty($ring['hmac'])) {
            $out[] = hash_hkdf('sha256', $ring['hmac'], 32, 'synapsemail-' . $purpose . '-v3');
        }
        $kids = array_keys($ring['keys']);
        if ($ring['current'] !== null) {
            $kids = array_merge([$ring['current']], array_diff($kids, [$ring['current']]));
        }
        foreach ($kids as $kid) {
            $out[] = self::subkey($ring['keys'][$kid], $purpose);
        }
        if ($ring['legacy'] !== '' || !$out) {
            $out[] = hash_hkdf('sha256', $ring['legacy'], 32, 'synapsemail-' . $purpose . '-v1');
        }

        return $out;
    }

    private static function subkey($key, $purpose)
    {
        return hash_hkdf('sha256', $key, 32, 'synapsemail-' . $purpose . '-v2');
    }

    private static function aad($kid, $context)
    {
        return 'synapsemail|' . $kid . '|' . $context;
    }
}
