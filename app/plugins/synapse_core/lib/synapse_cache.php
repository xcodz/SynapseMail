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
        $db->query("DELETE FROM {$t} WHERE `k` = ?", (string) $key);
        $db->query("INSERT INTO {$t} (`k`, `v`, `expires_at`) VALUES (?, ?, ?)", (string) $key, (string) $value, time() + (int) $ttl);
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
