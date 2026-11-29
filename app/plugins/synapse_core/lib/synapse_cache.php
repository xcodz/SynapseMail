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
 * Cached lookups (CORE-013, audit L12): mail server detection (mc:) and deliverability checks (deliv:) used to be rows
 * of synapse_settings that never expired, and every request loads that whole table. They live here now, each row
 * with an expiry; expired rows are removed now and then while new ones are written.
 */
class synapse_cache
{
    /** Roughly one write in this many also removes the expired rows */
    public const PURGE_EVERY = 50;

    /** @return string|null the cached value, or null when missing or expired */
    public static function get($db, $key)
    {
        $res = $db->query('SELECT `v` FROM ' . $db->table_name('synapse_cache', true) . ' WHERE `k` = ? AND `expires_at` > ?', (string) $key, time());
        $row = $res ? $db->fetch_assoc($res) : false;

        return $row ? (string) $row['v'] : null;
    }

    public static function set($db, $key, $value, $ttl)
    {
        $t = $db->table_name('synapse_cache', true);
        // one statement that writes or replaces, so two first writes in parallel do not collide on the key
        switch ($db->db_provider ?? 'sqlite') {
            case 'mysql':
                $db->query("INSERT INTO {$t} (`k`, `v`, `expires_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `v` = VALUES(`v`), `expires_at` = VALUES(`expires_at`)",
                    (string) $key, (string) $value, time() + (int) $ttl);
                break;
            case 'postgres':
                $db->query("INSERT INTO {$t} (`k`, `v`, `expires_at`) VALUES (?, ?, ?) ON CONFLICT (`k`) DO UPDATE SET `v` = EXCLUDED.`v`, `expires_at` = EXCLUDED.`expires_at`",
                    (string) $key, (string) $value, time() + (int) $ttl);
                break;
            default:
                $db->query("INSERT OR REPLACE INTO {$t} (`k`, `v`, `expires_at`) VALUES (?, ?, ?)", (string) $key, (string) $value, time() + (int) $ttl);
        }
        if (random_int(1, self::PURGE_EVERY) === 1) {
            self::purge($db);
        }
    }

    /** Removes expired rows; returns how many */
    public static function purge($db)
    {
        $res = $db->query('DELETE FROM ' . $db->table_name('synapse_cache', true) . ' WHERE `expires_at` <= ?', time());

        return $res ? (int) $db->affected_rows($res) : 0;
    }

    /** Schema migration 4: the cache rows leave synapse_settings (mail server lookups 1 day, deliverability 30 days) */
    public static function migrate_from_settings($db)
    {
        $s = $db->table_name('synapse_settings', true);
        $res = $db->query("SELECT `k`, `v` FROM {$s} WHERE `k` LIKE 'mc:%' OR `k` LIKE 'deliv:%'");
        $rows = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $rows[] = $r;
        }
        foreach ($rows as $r) {
            self::set($db, $r['k'], $r['v'], strpos($r['k'], 'mc:') === 0 ? 86400 : 30 * 86400);
            $db->query("DELETE FROM {$s} WHERE `k` = ?", $r['k']);
        }
    }
}
