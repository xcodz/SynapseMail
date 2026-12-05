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

require_once __DIR__ . '/synapse_store.php';

/**
 * Retention of the mailbox backups (CE-015 part d). Once per backup day, after the day's backups:
 *   - a day folder <path>/YYYY-MM-DD/ older than the retention is deleted, file version by file version;
 *   - but the newest good backup of each mailbox (and of the app data) is always kept, even when it is older: "good" is
 *     a folder with its manifest.smb, which the engine writes last;
 *   - a folder without a manifest (a backup that never finished) is deleted once its day is two days old, as nothing can
 *     restore it and no run continues it;
 *   - nothing else is ever touched: the backup set description, the README, and any name that is not a day folder;
 *   - the pass runs only when this server's date agrees with Backblaze's within a day, and a folder dated after
 *     Backblaze's date is ignored (review d-R1): a wrong clock can never make the real history look old.
 * The pass reads the bucket, not this server's database, so it works the same after a move to a new server. It is safe
 * to stop at any time: the next pass lists again and goes on.
 */
class synapse_backupretention
{
    private const DAY = '/^\d{4}-\d{2}-\d{2}$/';
    private const PAGE = 10000;

    /**
     * @param string $today the current backup day (YYYY-MM-DD)
     * @param callable $now the clock (seconds)
     * @return array ['ok', 'done' => the pass finished, 'deleted' => files removed, 'days' => day folders emptied,
     *               'kept' => [folder => day] older than the retention but kept as the newest good backup, 'text']
     */
    public static function prune(synapse_store $store, array $c, $today, $deadline, callable $now)
    {
        $root = $c['path'] . '/';
        $retention = max(1, (int) $c['retention']);
        $cutoff = date('Y-m-d', strtotime($today . ' -' . $retention . ' days'));
        $stale = date('Y-m-d', strtotime($today . ' -2 days'));
        $out = ['ok' => true, 'done' => false, 'deleted' => 0, 'days' => 0, 'kept' => [], 'text' => ''];

        // the day folders, newest first
        $days = [];
        $cursor = null;
        do {
            $page = $store->list($root, '/', $cursor, 1000);
            foreach ($page['files'] as $f) {
                $d = rtrim(substr($f['name'], strlen($root)), '/');
                if ($f['folder'] && preg_match(self::DAY, $d)) {
                    $days[] = $d;
                }
            }
            $cursor = $page['next'];
        } while ($cursor !== null);
        $days = array_values(array_unique($days));
        rsort($days, SORT_STRING);

        // review d-R1: "today" comes from this server's clock. A clock far ahead would make a future day the newest copy
        // of every mailbox and delete the real history, so the pass runs only when Backblaze's date agrees within a day.
        $bt = $store->server_time();
        if ($bt === null) {
            return ['ok' => false, 'text' => 'Backblaze\'s date could not be read, so no old backup was deleted this time.'] + $out;
        }
        $bday = date('Y-m-d', $bt);
        // whole calendar days, counted in UTC, so a DST change never makes two neighbouring days 25 hours apart
        $utc = new DateTimeZone('UTC');
        if ((new DateTimeImmutable($today, $utc))->diff(new DateTimeImmutable($bday, $utc))->days > 1) {
            return ['ok' => false, 'text' => 'This server\'s clock says ' . $today . ', but Backblaze says ' . $bday
                . '. No old backup is deleted until this server\'s date and time zone are right.'] + $out;
        }
        // a folder dated after Backblaze's date (plus a day for time zones) is not a real copy: it is left alone
        $limit = date('Y-m-d', $bt + 86400);
        $days = array_values(array_filter($days, static function ($d) use ($limit) { return $d <= $limit; }));
        if (!$days || (min($days) > $cutoff && min($days) > $stale)) {
            return ['done' => true, 'text' => 'nothing is old enough to delete'] + $out;
        }

        // which folders of which days go, newest day first (the first good copy of a folder is its newest)
        $newest = [];
        $plan = [];
        foreach ($days as $day) {
            // a day after $today (Run now before the daily start) still counts as a newer copy; it is never deleted
            $folders = [];
            $cursor = null;
            do {
                $page = $store->list($root . $day . '/', null, $cursor, self::PAGE);
                foreach ($page['files'] as $f) {
                    $rel = (string) substr($f['name'], strlen($root . $day . '/'));
                    $slash = strpos($rel, '/');
                    if ($slash === false) {
                        $folders[$rel] = $folders[$rel] ?? null; // a stray file in the day folder: not a backup
                        continue;
                    }
                    $folder = substr($rel, 0, $slash);
                    $folders[$folder] = ($folders[$folder] ?? false) || substr($rel, $slash + 1) === 'manifest.smb';
                }
                $cursor = $page['next'];
                if ($now() >= $deadline) {
                    return ['text' => 'stopped for time while reading the bucket; the next run goes on'] + $out;
                }
            } while ($cursor !== null);
            foreach ($folders as $folder => $good) {
                $folder = (string) $folder;
                if ($good === null) {
                    $day <= $cutoff && $plan[] = [$root . $day . '/' . $folder, false];
                    continue;
                }
                if ($good && !isset($newest[$folder])) {
                    $newest[$folder] = $day;
                    if ($day <= $cutoff) {
                        $out['kept'][$folder] = $day;
                    }
                    continue;
                }
                if ($day <= $today && ($day <= $cutoff || (!$good && $day <= $stale))) {
                    $plan[] = [$root . $day . '/' . $folder . '/', true];
                }
            }
        }

        // delete, every version of every file
        $emptied = [];
        foreach ($plan as [$prefix, $is_folder]) {
            do {
                $versions = $store->versions($prefix, 1000);
                $gone = 0;
                foreach ($versions as $v) {
                    if (!$is_folder && $v['name'] !== $prefix) {
                        continue; // a stray file: exactly that name
                    }
                    try {
                        $gone += $store->delete($v['name'], $v['id']) ? 1 : 0;
                    } catch (synapse_store_error $e) {
                        $text = $e->reason === 'access_denied'
                            ? 'Old backups cannot be deleted: Backblaze refused it (Object Lock on the bucket, or the key may not delete). Turn Object Lock off, or keep its period no longer than ' . $retention . ' days.'
                            : 'Deleting old backups stopped: ' . $e->getMessage();

                        return ['ok' => false, 'text' => $text] + $out;
                    }
                    if ($now() >= $deadline) {
                        $out['deleted'] += $gone;

                        return ['text' => 'stopped for time after ' . $out['deleted'] . ' files; the next run goes on'] + $out;
                    }
                }
                $out['deleted'] += $gone;
            } while ($versions && $gone > 0 && $is_folder);
            $emptied[substr($prefix, strlen($root), 10)] = true;
        }
        foreach (array_keys($emptied) as $day) {
            // a day counts as emptied when nothing of it is left
            if ($day <= $cutoff && !isset(array_flip($newest)[$day]) && !$store->list($root . $day . '/', null, null, 1)['files']) {
                $out['days']++;
            }
        }
        $out['done'] = true;
        $out['text'] = $out['deleted'] ? $out['deleted'] . ' old files deleted' . ($out['days'] ? ' (' . $out['days'] . ($out['days'] === 1 ? ' day' : ' days') . ')' : '') : 'nothing to delete';
        if ($out['kept']) {
            $out['text'] .= '; ' . count($out['kept']) . ' older ' . (count($out['kept']) === 1 ? 'backup is' : 'backups are') . ' kept as the newest good copy of ' . (count($out['kept']) === 1 ? 'its mailbox' : 'their mailboxes');
        }

        return $out;
    }
}
