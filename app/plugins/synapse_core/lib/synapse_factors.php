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
 * Sign-in factors in their own table (CORE-010, audit N9). Until 3.5 the authenticator record (secret, recovery code
 * hashes, last accepted time step) sat in the user's preferences, and an ordinary Settings save writes the whole
 * preferences row from the copy it read when the request started: a parallel save could bring back a used recovery
 * code or time step. Here every change is one compare-and-swap on the factor's own row.
 *
 * Row: user_id, kind ('otp'), data (JSON), updated_at.
 */
class synapse_factors
{
    /** @return array|null ['raw' => stored JSON, 'data' => decoded record], or null when the user has none */
    public static function get($db, $uid, $kind = 'otp')
    {
        $res = $db->query('SELECT `data` FROM ' . $db->table_name('synapse_factors', true) . ' WHERE `user_id` = ? AND `kind` = ?', (int) $uid, $kind);
        $row = $res ? $db->fetch_assoc($res) : false;
        $data = $row ? json_decode((string) $row['data'], true) : null;

        return is_array($data) ? ['raw' => (string) $row['data'], 'data' => $data] : null;
    }

    /** Stores a new factor only while the user has none of this kind: of two parallel enrolments exactly one wins */
    public static function create($db, $uid, array $data, $kind = 'otp')
    {
        $t = $db->table_name('synapse_factors', true);
        // the primary key (user_id, kind) decides; each database says "skip if present" its own way (CORE-018)
        $provider = $db->db_provider ?? 'sqlite';
        $sql = ($provider === 'mysql' ? 'INSERT IGNORE INTO ' : ($provider === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT INTO '))
            . "{$t} (`user_id`, `kind`, `data`, `updated_at`) VALUES (?, ?, ?, ?)" . (in_array($provider, ['postgres', 'pgsql'], true) ? ' ON CONFLICT DO NOTHING' : '');
        $res = $db->query($sql, (int) $uid, $kind, self::encode($data), time());

        return $res && $db->affected_rows($res) === 1;
    }

    /**
     * Changes a factor by compare-and-swap. $fn(record) returns the new record, false to remove the factor, or null
     * to refuse (nothing is written). A change made in parallel makes $fn run again on the new record.
     *
     * @return array|null ['data' => new record, or null when removed], or null when refused or absent
     */
    public static function change($db, $uid, callable $fn, $kind = 'otp')
    {
        $t = $db->table_name('synapse_factors', true);
        for ($try = 0; $try < 5; $try++) {
            $row = self::get($db, $uid, $kind);
            if (!$row) {
                return null;
            }
            $new = $fn($row['data']);
            if ($new === null) {
                return null;
            }
            $res = $new === false
                ? $db->query("DELETE FROM {$t} WHERE `user_id` = ? AND `kind` = ? AND `data` = ?", (int) $uid, $kind, $row['raw'])
                : $db->query("UPDATE {$t} SET `data` = ?, `updated_at` = ? WHERE `user_id` = ? AND `kind` = ? AND `data` = ?",
                    self::encode($new), time(), (int) $uid, $kind, $row['raw']);
            if ($res && $db->affected_rows($res) === 1) {
                return ['data' => $new === false ? null : $new];
            }
        }

        return null;
    }

    public static function remove($db, $uid, $kind = 'otp')
    {
        $res = $db->query('DELETE FROM ' . $db->table_name('synapse_factors', true) . ' WHERE `user_id` = ? AND `kind` = ?', (int) $uid, $kind);

        return $res ? (int) $db->affected_rows($res) : 0;
    }

    /** @return int[] users with a factor of this kind (for the admin's user list) */
    public static function users($db, $kind = 'otp')
    {
        $res = $db->query('SELECT `user_id` FROM ' . $db->table_name('synapse_factors', true) . ' WHERE `kind` = ?', $kind);
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $out[] = (int) $r['user_id'];
        }

        return $out;
    }

    /**
     * Schema migration 3: authenticator records move from the preferences into the table. Each user's record is
     * stored first, then taken out of the preferences by compare-and-swap (a parallel save is retried next run).
     */
    public static function migrate_from_prefs($db)
    {
        $t = $db->table_name('users', true);
        $res = $db->query("SELECT `user_id`, `preferences` FROM {$t} WHERE `preferences` LIKE ?", '%synapse_otp%');
        $rows = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $rows[] = $r;
        }
        foreach ($rows as $r) {
            $prefs = @unserialize((string) $r['preferences'], ['allowed_classes' => false]);
            if (!is_array($prefs) || !array_key_exists('synapse_otp', $prefs)) {
                continue;
            }
            // the preferences copy goes only once the row is there; otherwise the migration stops and is retried
            // with the record untouched (review P2)
            if (is_array($prefs['synapse_otp']) && !empty($prefs['synapse_otp']['secret'])
                && !self::create($db, $r['user_id'], $prefs['synapse_otp'] + ['recovery' => [], 'last_step' => 0])
                && !self::get($db, $r['user_id'])) {
                throw new RuntimeException('the authenticator record of user ' . (int) $r['user_id'] . ' could not be stored');
            }
            unset($prefs['synapse_otp']);
            $db->query("UPDATE {$t} SET `preferences` = ? WHERE `user_id` = ? AND `preferences` = ?", serialize($prefs), $r['user_id'], $r['preferences']);
        }
    }

    private static function encode(array $data)
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES);
    }
}
