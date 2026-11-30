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
 * Trusted devices (CORE-010) and the user's sessions.
 *
 * A device that passed the passcode keeps a random token in its cookie; the table synapse_devices holds only a keyed
 * hash of it, the user, a short browser label and the times. So devices can be listed and removed, and a passcode or
 * password change removes them. Sessions are Roundcube's (table session); the user id is read from their data.
 */
class synapse_devices
{
    public const COOKIE = 'synapse_pin_dev';

    /** Row id of a cookie token: keyed hash, so the table alone does not give working cookies */
    public static function id($token)
    {
        return hash_hmac('sha256', (string) $token, synapse_secret::purpose_key('device'));
    }

    /** The token of this browser's device cookie for the user, or null (3.5 cookies have another form) */
    public static function cookie_token($uid)
    {
        $parts = explode('.', (string) ($_COOKIE[self::COOKIE] ?? ''));

        return count($parts) === 2 && (string) $parts[0] === (string) $uid && preg_match('/^[A-Za-z0-9_-]{43}$/', $parts[1]) ? $parts[1] : null;
    }

    /** This browser passed the passcode now: its row is created or renewed, and the cookie set for $ttl seconds */
    public static function trust($db, $uid, $ttl, $label)
    {
        $now = time();
        $token = self::cookie_token($uid);
        if ($token === null || !self::find($db, $uid, $token)) {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        }
        $t = $db->table_name('synapse_devices', true);
        $db->query("DELETE FROM {$t} WHERE `user_id` = ? AND `expires_at` < ?", $uid, $now);
        $db->query("DELETE FROM {$t} WHERE `id` = ?", self::id($token));
        $db->query("INSERT INTO {$t} (`id`, `user_id`, `label`, `created_at`, `verified_at`, `last_seen`, `expires_at`) VALUES (?, ?, ?, ?, ?, ?, ?)",
            self::id($token), $uid, mb_substr((string) $label, 0, 120), $now, $now, $now, $now + $ttl);
        rcube_utils::setcookie(self::COOKIE, $uid . '.' . $token, $now + $ttl);

        return self::id($token);
    }

    /** True when this browser is a trusted device of the user that passed the passcode within $seconds */
    public static function verified_within($db, $uid, $seconds)
    {
        $token = self::cookie_token($uid);
        $row = $token !== null ? self::find($db, $uid, $token) : null;
        if (!$row || (int) $row['expires_at'] < time() || (int) $row['verified_at'] < time() - $seconds) {
            return false;
        }
        $db->query('UPDATE ' . $db->table_name('synapse_devices', true) . ' SET `last_seen` = ? WHERE `id` = ?', time(), $row['id']);

        return true;
    }

    /** Id of this browser's device row, or null */
    public static function current($db, $uid)
    {
        $token = self::cookie_token($uid);

        return $token !== null && self::find($db, $uid, $token) ? self::id($token) : null;
    }

    /** @return array devices of the user, newest use first: id (first 12 characters), label, created_at, last_seen, current */
    public static function rows($db, $uid)
    {
        $cur = self::current($db, $uid);
        $res = $db->query('SELECT * FROM ' . $db->table_name('synapse_devices', true) . ' WHERE `user_id` = ? AND `expires_at` >= ? ORDER BY `last_seen` DESC', $uid, time());
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $out[] = ['id' => substr($r['id'], 0, 12), 'label' => $r['label'], 'created_at' => (int) $r['created_at'], 'last_seen' => (int) $r['last_seen'],
                'current' => $r['id'] === $cur];
        }

        return $out;
    }

    /** Removes one device (by the 12-character id the list shows) or, with $short = null, all except $keep */
    public static function remove($db, $uid, $short = null, $keep = null)
    {
        $t = $db->table_name('synapse_devices', true);
        if ($short !== null) {
            if (!preg_match('/^[0-9a-f]{12}$/', (string) $short)) {
                return 0;
            }
            $res = $db->query("DELETE FROM {$t} WHERE `user_id` = ? AND `id` LIKE ?", $uid, $short . '%');
        } else {
            $res = $keep ? $db->query("DELETE FROM {$t} WHERE `user_id` = ? AND `id` <> ?", $uid, $keep) : $db->query("DELETE FROM {$t} WHERE `user_id` = ?", $uid);
        }

        return $res ? (int) $db->affected_rows($res) : 0;
    }

    /**
     * The user's row for a cookie token. A row made with an older key (before 3.6.2 the hash key changed with every
     * key rotation) is found too and moved to the current id, so a rotation does not ask for the passcode again (A1).
     */
    private static function find($db, $uid, $token)
    {
        $keys = synapse_secret::purpose_keys('device');
        foreach ($keys as $i => $key) {
            $id = hash_hmac('sha256', (string) $token, $key);
            if (!($row = self::row($db, $uid, $id))) {
                continue;
            }
            if ($i > 0) {
                $new = hash_hmac('sha256', (string) $token, $keys[0]);
                $t = $db->table_name('synapse_devices', true);
                $db->query("DELETE FROM {$t} WHERE `id` = ? AND `user_id` = ?", $new, $uid);
                $db->query("UPDATE {$t} SET `id` = ? WHERE `id` = ? AND `user_id` = ?", $new, $id, $uid);
                $row['id'] = $new;
            }

            return $row;
        }

        return null;
    }

    private static function row($db, $uid, $id)
    {
        $res = $db->query('SELECT * FROM ' . $db->table_name('synapse_devices', true) . ' WHERE `id` = ? AND `user_id` = ?', $id, $uid);

        return ($res && ($r = $db->fetch_assoc($res))) ? $r : null;
    }

    /* ---------------- sessions ---------------- */

    /** @return array session id => user id of every live webmail session */
    public static function sessions($db)
    {
        $res = $db->query('SELECT `sess_id`, `vars` FROM ' . $db->table_name('session', true) . ' WHERE `expires_at` > ' . $db->now());
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            if (preg_match('/(?:^|;|\})user_id\|i:(\d+);/', (string) base64_decode($r['vars']), $m)) {
                $out[$r['sess_id']] = (int) $m[1];
            }
        }

        return $out;
    }

    /** Ends the user's sessions, except $keep (this browser's session id); returns how many ended */
    public static function end_sessions($db, $uid, $keep = null)
    {
        if (rcube::get_instance()->config->get('session_storage', 'db') !== 'db') {
            // Redis or Memcache sessions are not in the table: say so instead of reporting 0 (review D1)
            rcube::write_log('errors', 'SynapseMail: sessions are not kept in the database (session_storage), so other sessions of user ' . (int) $uid . ' could not be ended');

            return 0;
        }
        $n = 0;
        foreach (self::sessions($db) as $sid => $owner) {
            if ($owner === (int) $uid && (string) $sid !== (string) $keep) {
                $db->query('DELETE FROM ' . $db->table_name('session', true) . ' WHERE `sess_id` = ?', $sid);
                $n++;
            }
        }

        return $n;
    }

    /**
     * The user's live sessions for Settings (CORE-011): short id (keyed hash, never the session id), browser label,
     * address, last activity, and whether it is this browser's session
     */
    public static function user_sessions($db, $uid, $current_sid)
    {
        $res = $db->query('SELECT `sess_id`, `ip`, `vars` FROM ' . $db->table_name('session', true) . ' WHERE `expires_at` > ' . $db->now());
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $vars = (string) base64_decode($r['vars']);
            if (!preg_match('/(?:^|;|\})user_id\|i:(\d+);/', $vars, $m) || (int) $m[1] !== (int) $uid) {
                continue;
            }
            $label = preg_match('/synapse_label\|s:\d+:"([^"]{0,120})";/', $vars, $l) ? $l[1] : '';
            $seen = preg_match('/synapse_seen\|i:(\d+);/', $vars, $s) ? (int) $s[1] : 0;
            $out[] = ['id' => self::session_ref($r['sess_id']), 'label' => $label, 'ip' => (string) $r['ip'], 'seen' => $seen,
                'current' => (string) $r['sess_id'] === (string) $current_sid];
        }
        usort($out, static function ($a, $b) { return [$b['current'], $b['seen']] <=> [$a['current'], $a['seen']]; });

        return $out;
    }

    /** Ends one of the user's other sessions by its short id; never this browser's own session */
    public static function end_session($db, $uid, $ref, $current_sid)
    {
        if (!preg_match('/^[0-9a-f]{12}$/', (string) $ref)) {
            return 0;
        }
        foreach (self::sessions($db) as $sid => $owner) {
            if ($owner === (int) $uid && (string) $sid !== (string) $current_sid && hash_equals(self::session_ref($sid), (string) $ref)) {
                $db->query('DELETE FROM ' . $db->table_name('session', true) . ' WHERE `sess_id` = ?', $sid);

                return 1;
            }
        }

        return 0;
    }

    private static function session_ref($sid)
    {
        return substr(hash_hmac('sha256', (string) $sid, synapse_secret::purpose_key('session-ref')), 0, 12);
    }

    /** "Firefox on Windows": enough to tell one's own devices apart, nothing more */
    public static function label($ua)
    {
        $ua = (string) $ua;
        $browser = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\//', $ua) ? 'Opera' : (preg_match('/Firefox\//', $ua) ? 'Firefox'
            : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'Browser'))));
        $os = preg_match('/iPhone|iPad/', $ua) ? 'iOS' : (preg_match('/Android/', $ua) ? 'Android' : (preg_match('/Mac OS X/', $ua) ? 'macOS'
            : (preg_match('/Windows/', $ua) ? 'Windows' : (preg_match('/Linux/', $ua) ? 'Linux' : ''))));

        return $browser . ($os !== '' ? ' · ' . $os : '');
    }
}
