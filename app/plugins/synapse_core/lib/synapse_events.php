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
 * Security events in a bounded table (CORE-012): sign-ins, factor and device changes, Send As and inbox changes,
 * admin actions. Rows older than MAX_AGE days, and all but the newest MAX_ROWS, are removed now and then while new
 * ones are written, so the table never grows without limit. Each event also runs the plugin hook
 * synapse_security_event (kind, detail, user_id, ip, time), for plugins that forward events elsewhere.
 */
class synapse_events
{
    public const MAX_AGE = 90;      // days
    public const MAX_ROWS = 20000;
    public const PRUNE_EVERY = 100; // roughly one insert in this many prunes
    // failed sign-ins come from anyone: their own, smaller cap, so they never push other events out (review E1)
    public const MAX_FAILED_SIGNINS = 2000;

    /** Kinds of events; anything else is stored as 'general' */
    public const KINDS = ['signin', 'signin_failed', 'password', 'passcode', 'otp', 'device', 'stepup', 'sendas', 'inbox', 'keys', 'admin', 'general'];

    public static function record($db, $kind, $detail, $user_id = 0, $ip = '')
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'general';
        $t = $db->table_name('synapse_events', true);
        $db->query("INSERT INTO {$t} (`time`, `user_id`, `kind`, `detail`, `ip`) VALUES (?, ?, ?, ?, ?)",
            time(), (int) $user_id, $kind, mb_substr((string) $detail, 0, 500), substr((string) $ip, 0, 64));
        // failed sign-ins are pruned more often, as they are what an outsider can produce in bulk
        if (random_int(1, $kind === 'signin_failed' ? 10 : self::PRUNE_EVERY) === 1) {
            self::prune($db);
        }

        return $kind;
    }

    /** Removes events older than MAX_AGE days and all but the newest MAX_ROWS; returns how many */
    public static function prune($db, $max_age = self::MAX_AGE, $max_rows = self::MAX_ROWS, $max_failed = self::MAX_FAILED_SIGNINS)
    {
        $t = $db->table_name('synapse_events', true);
        $n = 0;
        $res = $db->query("SELECT `id` FROM {$t} WHERE `kind` = 'signin_failed' ORDER BY `id` DESC LIMIT 1 OFFSET " . (int) $max_failed);
        if ($res && ($row = $db->fetch_assoc($res))) {
            $res = $db->query("DELETE FROM {$t} WHERE `kind` = 'signin_failed' AND `id` <= ?", (int) $row['id']);
            $n += $res ? (int) $db->affected_rows($res) : 0;
        }
        $res = $db->query("DELETE FROM {$t} WHERE `time` < ?", time() - (int) $max_age * 86400);
        $n += $res ? (int) $db->affected_rows($res) : 0;
        $res = $db->query("SELECT `id` FROM {$t} ORDER BY `id` DESC LIMIT 1 OFFSET " . (int) $max_rows);
        if ($res && ($row = $db->fetch_assoc($res))) {
            $res = $db->query("DELETE FROM {$t} WHERE `id` <= ?", (int) $row['id']);
            $n += $res ? (int) $db->affected_rows($res) : 0;
        }

        return $n;
    }

    /** @return array the newest events, of one user (or all when $user_id is null) */
    public static function latest($db, $user_id = null, $limit = 50)
    {
        $t = $db->table_name('synapse_events', true);
        $res = $user_id === null
            ? $db->query("SELECT * FROM {$t} ORDER BY `id` DESC LIMIT " . (int) $limit)
            : $db->query("SELECT * FROM {$t} WHERE `user_id` = ? ORDER BY `id` DESC LIMIT " . (int) $limit, (int) $user_id);
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $out[] = $r;
        }

        return $out;
    }

    /** Kind of an existing free-text security log line, from its first words */
    public static function kind_of($message)
    {
        $m = strtolower((string) $message);
        foreach (['sendas:' => 'sendas', 'inbox:' => 'inbox', 'devices:' => 'device', 'password' => 'password', 'passcode' => 'passcode',
            'security change' => 'stepup'] as $prefix => $kind) {
            if (strpos($m, $prefix) === 0) {
                return $kind;
            }
        }

        return preg_match('/^user .* (opened|turned (on|off)) .*inbox/', $m) ? 'inbox' : 'general';
    }
}
