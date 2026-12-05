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

require_once __DIR__ . '/synapse_b2.php';
require_once __DIR__ . '/synapse_backupkey.php';

/**
 * Mailbox backups to Backblaze B2 (CE-015): the connection, the recovery key and the backup set in the bucket.
 *
 * Settings (synapse_settings):
 *   b2           JSON: connection, options and state (no secret)
 *   b2_app_key   the application key, sealed for "b2:admin"
 *   b2_auth      the authentication key made from the recovery key, sealed for "b2:auth"
 *   b2_names     the name key made from the recovery key, sealed for "b2:names"
 *   install_id   a random id of this install: the backup set records which install writes it
 * The recovery key itself is never stored: it is shown once, and typed again for adopting, checking and restoring.
 *
 * States ("mode"): "" not connected, "connected" (no backup set at the path yet), "found" (a backup set is there and
 * waits for its recovery key), "writer" (this install writes the backups), "reader" (this install may restore; another
 * install writes, or the key is an older one). A new or replacement key waits as pending_* until it is confirmed.
 */
class synapse_mailbackup
{
    public const DEFAULTS = [
        'bucket_name' => '', 'bucket_id' => '', 'key_id' => '', 'path' => 'synapsemail',
        'timeout' => 180, 'retention' => 30, 'schedule' => '02:00', 'names' => 'address', 'budget' => 4, 'enabled' => false,
        'mode' => '', 'fingerprint' => '', 'public' => '', 'old_key' => false, 'pending_fingerprint' => '', 'pending_public' => '',
        'found' => null, 'connected' => 0, 'confirmed' => 0, 'tested' => 0,
        // part b: users may store their own mailbox password for backups (R3), off until the admin allows it
        'user_optin' => false,
    ];
    public const LIMITS = ['timeout' => [30, 600], 'retention' => [1, 3650], 'budget' => [1, 14]];
    /** an admin page waits at most this long for Backblaze (each request too), then says to try again */
    public const ADMIN_SECONDS = 30;
    private const SET_MAX = 65536;

    /** @var float|null the admin request's deadline, see interactive() */
    private static $deadline = null;

    /** tests: settings array (by reference), key ring, Guzzle client and store options */
    public static $test_settings = null;
    public static $test_ring = null;
    public static $test_http = null;
    public static $test_opt = [];

    /* ---------------- settings ---------------- */

    public static function config()
    {
        $c = json_decode((string) self::get('b2'), true);

        return (is_array($c) ? array_intersect_key($c, self::DEFAULTS) : []) + self::DEFAULTS;
    }

    public static function save_config(array $c)
    {
        self::put('b2', json_encode(array_intersect_key($c, self::DEFAULTS) + self::DEFAULTS, JSON_UNESCAPED_SLASHES));
    }

    public static function mode()
    {
        return self::config()['mode'];
    }

    /** This install's id (made on first use): the backup set names the install that writes it */
    public static function install_id()
    {
        $id = (string) self::get('install_id');
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            $id = bin2hex(random_bytes(8));
            self::put('install_id', $id);
        }

        return $id;
    }

    private static function get($k)
    {
        if (is_array(self::$test_settings)) {
            return self::$test_settings[$k] ?? null;
        }

        return synapse_core::setting($k);
    }

    private static function put($k, $v)
    {
        if (is_array(self::$test_settings)) {
            self::$test_settings[$k] = (string) $v;

            return;
        }
        synapse_core::set_setting($k, $v);
    }

    private static function seal_put($k, $context, $plain)
    {
        self::put($k, $plain === '' ? '' : synapse_secret::seal($plain, $context, self::$test_ring));
    }

    private static function open_get($k, $context)
    {
        $v = (string) self::get($k);

        return $v === '' ? null : synapse_secret::open($v, $context, self::$test_ring);
    }

    public static function app_key()
    {
        return self::open_get('b2_app_key', 'b2:admin');
    }

    /** A settings row of the backups (status, measured upload speed), through the same test hook */
    public static function setting($k)
    {
        return self::get($k);
    }

    public static function set_setting($k, $v)
    {
        self::put($k, $v);
    }

    /**
     * What writing backups needs: the current public key and its fingerprint, the authentication key (manifest tags)
     * and the name key (hashed folder names). Null when this install does not write the backups or a key cannot be read.
     */
    public static function writer_keys()
    {
        $c = self::config();
        $public = base64_decode((string) $c['public'], true);
        $auth = self::open_get('b2_auth', 'b2:auth');
        $names = self::open_get('b2_names', 'b2:names');
        if ($c['mode'] !== 'writer' || $public === false || strlen($public) !== 32 || $auth === null || $names === null) {
            return null;
        }

        return ['public' => $public, 'fingerprint' => $c['fingerprint'], 'auth' => $auth, 'names' => $names];
    }

    /* ---------------- checks of what the admin entered ---------------- */

    /**
     * The connection fields, cleaned; errors by field. An empty application key keeps the stored one (when the bucket
     * and key ID are unchanged).
     *
     * @return array [config fields, application key or null, errors]
     */
    public static function clean_connection(array $in)
    {
        $c = [];
        $err = [];
        $c['bucket_name'] = trim((string) ($in['bucket_name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9-]{6,63}$/', $c['bucket_name']) || stripos($c['bucket_name'], 'b2-') === 0) {
            $err['bucket_name'] = 'A bucket name has 6 to 63 letters, digits and dashes.';
        }
        $c['bucket_id'] = trim((string) ($in['bucket_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $c['bucket_id'])) {
            $err['bucket_id'] = 'The bucket ID has only letters and digits (Backblaze shows it on the bucket).';
        }
        $c['key_id'] = trim((string) ($in['key_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $c['key_id'])) {
            $err['key_id'] = 'The application key ID has only letters and digits.';
        }
        $c['path'] = self::clean_path((string) ($in['path'] ?? ''));
        if ($c['path'] === null) {
            $err['path'] = 'The path has 1 to 200 letters, digits, dots, dashes and underscores, with "/" between folders, and no "/" at the start or end.';
        }
        $key = trim((string) ($in['app_key'] ?? ''));
        if ($key !== '' && !preg_match('~^[A-Za-z0-9+/=_-]{16,128}$~', $key)) {
            $err['app_key'] = 'The application key has 16 to 128 letters, digits and + / = _ -.';
        }

        return [$c, $key === '' ? null : $key, $err];
    }

    public static function clean_path($p)
    {
        $p = trim($p);
        if ($p === '' || strlen($p) > 200 || !preg_match('~^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$~', $p)) {
            return null;
        }
        foreach (explode('/', $p) as $seg) {
            if ($seg === '.' || $seg === '..') {
                return null;
            }
        }

        return $p;
    }

    /** The backup options, cleaned; errors by field */
    public static function clean_options(array $in)
    {
        $o = ['enabled' => !empty($in['enabled'])];
        $err = [];
        foreach (self::LIMITS as $k => [$min, $max]) {
            $v = trim((string) ($in[$k] ?? ''));
            if (!ctype_digit($v) || (int) $v < $min || (int) $v > $max) {
                $err[$k] = "Enter a whole number from $min to $max.";
            }
            $o[$k] = (int) $v;
        }
        $o['schedule'] = trim((string) ($in['schedule'] ?? ''));
        if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $o['schedule'])) {
            $err['schedule'] = 'Enter a time as HH:MM, for example 02:00.';
        }
        $o['names'] = (string) ($in['names'] ?? '') === 'hashed' ? 'hashed' : 'address';

        return [$o, $err];
    }

    /* ---------------- the store ---------------- */

    /**
     * From now on this request is an admin page: every store it makes stops waiting for Backblaze after
     * ADMIN_SECONDS in all (retries and each request), so the page answers before PHP or the web server gives up.
     * The scheduled runs keep the saved request timeout and their own deadline.
     */
    public static function interactive($now = null, $seconds = self::ADMIN_SECONDS)
    {
        self::$deadline = ($now ?? microtime(true)) + $seconds;
    }

    /** Back to the scheduled-run behaviour (tests) */
    public static function not_interactive()
    {
        self::$deadline = null;
    }

    public static function store(?array $c = null, $app_key = null, array $opt = [])
    {
        $c = $c ?? self::config();
        $key = $app_key ?? self::app_key();
        if ($key === null || $key === '') {
            throw new synapse_store_error('The application key cannot be read on this server. Enter it again.', 0, 'no_key');
        }
        $version = class_exists('synapse_core', false) ? synapse_core::VERSION : 'test';
        $timeout = (int) $c['timeout'];
        if (self::$deadline !== null) {
            $opt += ['deadline' => self::$deadline, 'hard' => true, 'later' => 'Try again in a few minutes.'];
            $timeout = min($timeout, self::ADMIN_SECONDS);
        }

        return new synapse_b2(['key_id' => $c['key_id'], 'app_key' => $key, 'bucket_id' => $c['bucket_id'], 'bucket_name' => $c['bucket_name'],
            'timeout' => $timeout], self::$test_http, $opt + self::$test_opt + ['agent' => 'SynapseMail/' . $version]);
    }

    private static function set_name(array $c)
    {
        return $c['path'] . '/' . synapse_backupkey::SET_FILE;
    }

    /** The backup set description at the path: null when there is none; throws when one is there but unusable */
    public static function read_set(synapse_store $store, array $c)
    {
        $json = $store->get_data(self::set_name($c), self::SET_MAX);
        if ($json === null) {
            return null;
        }
        $set = synapse_backupkey::set_read($json);
        if ($set === null) {
            throw new synapse_store_error('The path holds a ' . synapse_backupkey::SET_FILE . ' that SynapseMail cannot read. Use another path.', 200, 'bad_set');
        }

        return $set;
    }

    /* ---------------- connect ---------------- */

    /**
     * Tests the connection and saves it only when every step passed. When the path already holds a backup set, a
     * given recovery key adopts it at once; without one the set waits for its key ("found").
     *
     * @return array ['ok' => bool, 'error' => text, 'mode' => new mode, 'test' => test result]
     */
    public static function connect(array $in, $recovery_text = '')
    {
        [$c, $key, $err] = self::clean_connection($in);
        if ($err) {
            return ['ok' => false, 'error' => reset($err), 'fields' => $err];
        }
        $old = self::config();
        if ($key === null) {
            if ($old['key_id'] !== $c['key_id'] || $old['bucket_id'] !== $c['bucket_id'] || ($key = self::app_key()) === null) {
                return ['ok' => false, 'error' => 'Enter the application key.', 'fields' => ['app_key' => 'Enter the application key.']];
            }
        }
        if (in_array($old['mode'], ['writer', 'reader'], true) && ($old['bucket_id'] !== $c['bucket_id'] || $old['path'] !== $c['path'])) {
            return ['ok' => false, 'error' => 'This install already uses a backup set. Disconnect it first to use another bucket or path.'];
        }
        $store = self::store($c + $old, $key);
        $t = $store->test($c['path']);
        if (!$t['ok']) {
            return ['ok' => false, 'error' => $t['error'], 'test' => $t];
        }
        try {
            $set = self::read_set($store, $c);
        } catch (synapse_store_error $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'test' => $t];
        }
        $recovery_text = trim((string) $recovery_text);
        $new = array_merge($old, $c, ['connected' => time()]);
        if (in_array($old['mode'], ['writer', 'reader'], true)) {
            // same set, new application key: the state stays
            if ($set === null || synapse_backupkey::set_key($set, $old['fingerprint']) === null) {
                return ['ok' => false, 'error' => 'The backup set at this path is no longer the one this install uses. Nothing was changed.', 'test' => $t];
            }
            self::save_config($new);
            self::seal_put('b2_app_key', 'b2:admin', $key);

            return ['ok' => true, 'error' => '', 'mode' => $old['mode'], 'test' => $t];
        }
        if ($set === null) {
            if ($recovery_text !== '') {
                return ['ok' => false, 'error' => 'No SynapseMail backups were found at the path "' . $c['path'] . '". Check the path in your recovery kit. To start new backups there, leave the recovery key empty.', 'test' => $t];
            }
            $new = array_merge($new, ['mode' => 'connected', 'found' => null, 'fingerprint' => '', 'public' => '', 'old_key' => false]);
            if ($old['bucket_id'] !== $c['bucket_id'] || $old['path'] !== $c['path']) {
                // a key made for another place is not offered here
                $new = array_merge($new, ['pending_fingerprint' => '', 'pending_public' => '']);
            }
            self::save_config($new);
            self::seal_put('b2_app_key', 'b2:admin', $key);

            return ['ok' => true, 'error' => '', 'mode' => 'connected', 'test' => $t];
        }
        $found = ['current' => (string) $set['current'], 'created' => (string) ($set['created'] ?? ''), 'keys' => count($set['keys']),
            'writer_since' => (string) ($set['writer']['since'] ?? '')];
        if ($recovery_text !== '') {
            $a = self::adopt_with($store, $c, $set, $recovery_text);
            if (!$a['ok']) {
                return $a + ['test' => $t];
            }
            self::save_config(array_merge($new, $a['config'], ['found' => $found]));
            self::seal_put('b2_app_key', 'b2:admin', $key);
            self::seal_put('b2_auth', 'b2:auth', $a['auth']);
            self::seal_put('b2_names', 'b2:names', $a['names']);

            return ['ok' => true, 'error' => '', 'mode' => 'reader', 'old_key' => $a['config']['old_key'], 'test' => $t];
        }
        self::save_config(array_merge($new, ['mode' => 'found', 'found' => $found, 'fingerprint' => '', 'public' => '', 'old_key' => false,
            'pending_fingerprint' => '', 'pending_public' => '']));
        self::seal_put('b2_app_key', 'b2:admin', $key);

        return ['ok' => true, 'error' => '', 'mode' => 'found', 'test' => $t];
    }

    /** "found": the admin enters the recovery key of the backup set at the path */
    public static function adopt($recovery_text)
    {
        $c = self::config();
        if ($c['mode'] !== 'found') {
            return ['ok' => false, 'error' => 'There is no backup set waiting for its key.'];
        }
        try {
            $store = self::store($c);
            $set = self::read_set($store, $c);
        } catch (synapse_store_error $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if ($set === null) {
            return ['ok' => false, 'error' => 'The backup set is no longer at this path.'];
        }
        $a = self::adopt_with($store, $c, $set, $recovery_text);
        if (!$a['ok']) {
            return $a;
        }
        self::save_config(array_merge($c, $a['config']));
        self::seal_put('b2_auth', 'b2:auth', $a['auth']);
        self::seal_put('b2_names', 'b2:names', $a['names']);

        return ['ok' => true, 'error' => '', 'mode' => 'reader', 'old_key' => $a['config']['old_key']];
    }

    /**
     * The key must fit the set: the current key (its public key matches the fingerprint, and the set's tag verifies
     * with it), or an older key listed in the set (restore only, for the backups made with it). The public key is
     * never taken from the bucket on trust: it is always made from the key the admin entered.
     */
    private static function adopt_with(synapse_store $store, array $c, array $set, $recovery_text)
    {
        $secret = synapse_backupkey::from_text($recovery_text, $why);
        if ($secret === null) {
            return ['ok' => false, 'error' => synapse_backupkey::why_text($why)];
        }
        $d = synapse_backupkey::derive($secret);
        $secret = null;
        if ($d['fingerprint'] === $set['current']) {
            if (!synapse_backupkey::set_ok($set, $d['auth'])) {
                return ['ok' => false, 'error' => 'The backup set description in the bucket was changed by someone without this key. SynapseMail does not use it. Nothing was changed.'];
            }
            $old = false;
        } elseif (synapse_backupkey::set_key($set, $d['fingerprint']) !== null) {
            $old = true;
        } else {
            return ['ok' => false, 'error' => 'This recovery key (fingerprint ' . $d['fingerprint'] . ') does not belong to these backups, which use ' . $set['current'] . '.'];
        }

        return ['ok' => true, 'auth' => $d['auth'], 'names' => $d['names'], 'config' => [
            'mode' => 'reader', 'fingerprint' => $d['fingerprint'], 'public' => base64_encode($d['public']), 'old_key' => $old,
            'confirmed' => time(), 'tested' => time(), 'pending_fingerprint' => '', 'pending_public' => '',
        ]];
    }

    /* ---------------- the recovery key ---------------- */

    /**
     * A new recovery key (the first one, or a replacement). It waits as "pending" until the admin confirms it; the
     * key and the kit are returned once and not stored.
     *
     * @return array ['ok', 'error', 'key' => text, 'kit' => text, 'fingerprint']
     */
    public static function key_create()
    {
        $c = self::config();
        if (!in_array($c['mode'], ['connected', 'writer'], true)) {
            return ['ok' => false, 'error' => $c['mode'] === 'reader'
                ? 'Only the install that writes the backups can make a new recovery key. Take over the backups first.'
                : 'Connect to a bucket first.'];
        }
        $secret = synapse_backupkey::create();
        $d = synapse_backupkey::derive($secret);
        $kit = synapse_backupkey::kit($secret, $c + ['version' => class_exists('synapse_core', false) ? synapse_core::VERSION : 'test', 'created' => time()]);
        $text = synapse_backupkey::to_text($secret);
        $secret = null;
        self::save_config(array_merge($c, ['pending_fingerprint' => $d['fingerprint'], 'pending_public' => base64_encode($d['public'])]));

        return ['ok' => true, 'error' => '', 'key' => $text, 'kit' => $kit, 'fingerprint' => $d['fingerprint']];
    }

    /**
     * The admin types the new key back (or loads the kit): it must be the pending one. Then the backup set
     * description is written (a new set, or the old one with the new key added) and the key takes effect.
     */
    public static function key_confirm($recovery_text)
    {
        $c = self::config();
        if ($c['pending_fingerprint'] === '') {
            return ['ok' => false, 'error' => 'There is no new recovery key waiting to be confirmed.'];
        }
        $secret = synapse_backupkey::from_text($recovery_text, $why);
        if ($secret === null) {
            return ['ok' => false, 'error' => synapse_backupkey::why_text($why)];
        }
        $d = synapse_backupkey::derive($secret);
        $secret = null;
        if ($d['fingerprint'] !== $c['pending_fingerprint']) {
            return ['ok' => false, 'error' => 'That is a different key (fingerprint ' . $d['fingerprint'] . '). The new key has the fingerprint ' . $c['pending_fingerprint'] . '.'];
        }
        $today = gmdate('Y-m-d');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $entry = ['fingerprint' => $d['fingerprint'], 'public' => base64_encode($d['public']), 'since' => $today];
        try {
            $store = self::store($c);
            $set = self::read_set($store, $c);
            if ($c['mode'] === 'connected') {
                if ($set !== null) {
                    return ['ok' => false, 'error' => 'Another install has just started a backup set at this path. Connect again to see it.'];
                }
                $store->put_data($c['path'] . '/' . synapse_backupkey::README_FILE, synapse_backupkey::readme());
                $new = ['created' => $now, 'keys' => [$entry], 'current' => $d['fingerprint'], 'writer' => ['install' => self::install_id(), 'since' => $now]];
            } else {
                $auth = self::open_get('b2_auth', 'b2:auth');
                if ($set === null || $auth === null || !synapse_backupkey::set_ok($set, $auth) || $set['current'] !== $c['fingerprint']) {
                    return ['ok' => false, 'error' => 'The backup set description in the bucket does not match this install\'s key. Nothing was changed.'];
                }
                if (($set['writer']['install'] ?? '') !== self::install_id()) {
                    return ['ok' => false, 'error' => 'Another install writes these backups now. Nothing was changed.'];
                }
                $new = ['created' => $set['created'], 'keys' => array_merge($set['keys'], [$entry]), 'current' => $d['fingerprint'], 'writer' => $set['writer']];
            }
            $store->put_data(self::set_name($c), synapse_backupkey::set_json($new, $d['auth']));
        } catch (synapse_store_error $e) {
            return ['ok' => false, 'error' => 'The backup set description could not be written: ' . $e->getMessage()];
        }
        $replaced = $c['mode'] === 'writer' ? $c['fingerprint'] : '';
        self::save_config(array_merge($c, ['mode' => 'writer', 'fingerprint' => $d['fingerprint'], 'public' => base64_encode($d['public']), 'old_key' => false,
            'pending_fingerprint' => '', 'pending_public' => '', 'confirmed' => time(), 'tested' => time(), 'found' => null]));
        self::seal_put('b2_auth', 'b2:auth', $d['auth']);
        self::seal_put('b2_names', 'b2:names', $d['names']);
        if ($replaced !== '') {
            require_once __DIR__ . '/synapse_backupengine.php';
            synapse_backupengine::set_changed('The recovery key was replaced. This day is backed up again with the new key.');
        }

        return ['ok' => true, 'error' => '', 'fingerprint' => $d['fingerprint'], 'replaced' => $replaced];
    }

    /** Drops a key that was created but not confirmed */
    public static function key_cancel()
    {
        self::save_config(array_merge(self::config(), ['pending_fingerprint' => '', 'pending_public' => '']));
    }

    /**
     * "Check a recovery key": 'current' (the key backups use now), 'older' (listed in the set, opens older backups),
     * or 'other'. Reads the set only for an older key.
     */
    public static function key_check($recovery_text)
    {
        $c = self::config();
        $secret = synapse_backupkey::from_text($recovery_text, $why);
        if ($secret === null) {
            return ['ok' => false, 'error' => synapse_backupkey::why_text($why)];
        }
        $d = synapse_backupkey::derive($secret);
        $secret = null;
        if ($c['fingerprint'] !== '' && $d['fingerprint'] === $c['fingerprint']) {
            self::save_config(array_merge($c, ['tested' => time()]));

            return ['ok' => true, 'result' => 'current', 'fingerprint' => $d['fingerprint']];
        }
        try {
            $set = $c['mode'] !== '' ? self::read_set(self::store($c), $c) : null;
        } catch (synapse_store_error $e) {
            $set = null;
        }
        $result = $set !== null && synapse_backupkey::set_key($set, $d['fingerprint']) !== null ? 'older' : 'other';

        return ['ok' => true, 'result' => $result, 'fingerprint' => $d['fingerprint']];
    }

    /* ---------------- which install writes ---------------- */

    /** "reader" with the current key: this install writes the backups from now on; the other one stops at its next run */
    public static function take_over()
    {
        $c = self::config();
        if ($c['mode'] !== 'reader' || $c['old_key']) {
            return ['ok' => false, 'error' => $c['old_key'] ? 'This install has an older recovery key. Connect again with the current one to take over.' : 'This install already writes the backups.'];
        }
        $auth = self::open_get('b2_auth', 'b2:auth');
        try {
            $store = self::store($c);
            $set = self::read_set($store, $c);
            if ($set === null || $auth === null || !synapse_backupkey::set_ok($set, $auth) || $set['current'] !== $c['fingerprint']) {
                return ['ok' => false, 'error' => 'The recovery key of these backups was replaced on the install that writes them. Disconnect, then connect again with the new recovery kit.'];
            }
            $previous = (string) ($set['writer']['install'] ?? '');
            $set['writer'] = ['install' => self::install_id(), 'since' => gmdate('Y-m-d\TH:i:s\Z')];
            $store->put_data(self::set_name($c), synapse_backupkey::set_json($set, $auth));
        } catch (synapse_store_error $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        self::save_config(array_merge($c, ['mode' => 'writer', 'found' => null]));

        return ['ok' => true, 'error' => '', 'previous' => $previous];
    }

    /**
     * Before writing backups: the set must still carry this install's key and name this install as the writer. A run
     * that finds another writer stops (and the state becomes "reader"), so two installs never write into one set.
     */
    public static function check_writer(?synapse_store $store = null)
    {
        $c = self::config();
        if ($c['mode'] !== 'writer') {
            return ['ok' => false, 'error' => 'This install does not write these backups.'];
        }
        $auth = self::open_get('b2_auth', 'b2:auth');
        try {
            $set = self::read_set($store ?? self::store($c), $c);
        } catch (synapse_store_error $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'retry' => true];
        }
        if ($set === null || $auth === null || !synapse_backupkey::set_ok($set, $auth) || $set['current'] !== $c['fingerprint']) {
            return ['ok' => false, 'error' => 'The backup set description in the bucket is missing or does not match this install\'s recovery key. Backups are paused.'];
        }
        if (($set['writer']['install'] ?? '') !== self::install_id()) {
            self::save_config(array_merge($c, ['mode' => 'reader']));

            return ['ok' => false, 'error' => 'Another SynapseMail install took over these backups on ' . substr((string) ($set['writer']['since'] ?? ''), 0, 10) . '. This install no longer writes them.', 'taken' => true];
        }

        return ['ok' => true, 'error' => ''];
    }

    /** Saves the backup options (the connection and the key stay) */
    public static function save_options(array $o)
    {
        self::save_config(array_merge(self::config(), $o));
    }

    /** Forgets the connection and the keys on this server; the bucket is not touched */
    public static function disconnect()
    {
        // before the settings go: the backup day follows the schedule in them (review W-R1)
        require_once __DIR__ . '/synapse_backupengine.php';
        synapse_backupengine::set_changed('Mailbox backup was disconnected. This day is backed up again after a new connection.');
        foreach (['b2', 'b2_app_key', 'b2_auth', 'b2_names'] as $k) {
            self::put($k, '');
        }
    }

    /** The sealed settings rows, for key rotation (synapse_keys::locations) */
    public static function sealed_rows()
    {
        return ['b2_app_key' => 'b2:admin', 'b2_auth' => 'b2:auth', 'b2_names' => 'b2:names'];
    }
}
