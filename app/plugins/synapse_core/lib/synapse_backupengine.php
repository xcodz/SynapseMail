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

require_once __DIR__ . '/synapse_mailroutes.php';
require_once __DIR__ . '/synapse_backupvolume.php';
require_once __DIR__ . '/synapse_backup.php';
require_once __DIR__ . '/synapse_backupretention.php';

/**
 * The backup engine (CE-015 part c). Each day, every included mailbox and the app data are copied in full to
 *   <path>/<day>/<mailbox or m-hash>/000001.smb, 000002.smb, ..., manifest.smb
 *   <path>/<day>/_app/000001.smb, manifest.smb
 * One row per mailbox and day in synapse_b2_runs holds the cursor (folder, UIDVALIDITY, last message done, volumes so
 * far). A volume is built in temp/ (encrypted as it is written, so no plain mail lands on disk), uploaded, and only then
 * the cursor moves: a run that stops for any reason continues next time from the last uploaded volume. The manifest is
 * written last; a backup without one is never "good".
 *
 * Who runs it: the scheduled tasks (bin/tasks.php, a time budget of 1 to 14 minutes), "Run now" on the admin page (steps
 * of 20 s while the page is open), and for R4 mailboxes the user's own session (short steps on the webmail's refresh).
 * One lock file keeps them from running at the same time.
 */
class synapse_backupengine
{
    /** plain bytes per volume */
    public const TARGET = 33554432;
    /** upload speed assumed until one is measured (bytes per second) */
    public const RATE = 1048576;
    /** seconds a run needs left to start the next mailbox */
    public const MIN_STEP = 12;
    /** messages whose flags, date and size are read with one command */
    public const BATCH = 100;
    /** failed tries of one mailbox on one day; then it waits for the next day */
    public const TRIES = 3;
    public const APP_ID = 0;

    /** tests: plain bytes per volume, a clock, the app data files, the temp folder, the backup day */
    public static $test_target = null;
    public static $test_today = null;
    public static $test_clock = null;
    public static $test_app = null;
    public static $test_tmp = null;
    /** tests: called before each mailbox after the first ('item') and before each manifest ('manifest'), with the item id */
    public static $test_hook = null;

    private static function now()
    {
        return self::$test_clock ? (float) (self::$test_clock)() : microtime(true);
    }

    private static function db()
    {
        return synapse_mailroutes::$test_db ?? rcube::get_instance()->get_dbh();
    }

    private static function t()
    {
        return self::db()->table_name('synapse_b2_runs', true);
    }

    public static function tmp_dir()
    {
        if (self::$test_tmp !== null) {
            return self::$test_tmp;
        }
        $dir = (string) rcube::get_instance()->config->get('temp_dir');

        return rtrim($dir !== '' ? $dir : INSTALL_PATH . 'temp', '/');
    }

    /**
     * Temp files a killed request can leave (review W-R7): kept restore volumes (b2rst-), the plain text of a big message
     * being restored (b2msg-) and a backup volume being written (b2vol-). Those older than a day go; a run or restore
     * busy now uses only newer ones.
     */
    public static function sweep_tmp($older_than = 86400)
    {
        $n = 0;
        foreach (['b2rst-*', 'b2msg-*.tmp', 'b2vol-*.tmp'] as $pattern) {
            foreach (glob(self::tmp_dir() . '/' . $pattern) ?: [] as $f) {
                if (@filemtime($f) < time() - $older_than && @unlink($f)) {
                    $n++;
                }
            }
        }

        return $n;
    }

    /** The backup day the schedule points at: today after the daily start, else yesterday (server time) */
    public static function day(array $c, $now = null)
    {
        if ($now === null && self::$test_today !== null) {
            return self::$test_today;
        }
        $now = (int) ($now ?? time());
        [$h, $m] = array_map('intval', explode(':', $c['schedule'] . ':0'));
        $start = mktime($h, $m, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));

        return date('Y-m-d', $now >= $start ? $now : $start - 86400);
    }

    /* ---------------- runs table ---------------- */

    public static function run_row($day, $mailbox_id)
    {
        $db = self::db();
        $res = $db->query('SELECT * FROM ' . self::t() . ' WHERE `day` = ? AND `mailbox_id` = ? ORDER BY `id` DESC', $day, (int) $mailbox_id);
        $r = $res ? $db->fetch_assoc($res) : false;

        return $r ?: null;
    }

    /** Every run of a day, newest first per mailbox */
    public static function runs($day)
    {
        $db = self::db();
        $res = $db->query('SELECT * FROM ' . self::t() . ' WHERE `day` = ? ORDER BY `mailbox_id`', $day);
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $out[(int) $r['mailbox_id']] = $r;
        }

        return $out;
    }

    private static function save_run($id, array $f)
    {
        $set = implode(', ', array_map(static function ($k) { return "`{$k}` = ?"; }, array_keys($f)));
        self::db()->query('UPDATE ' . self::t() . " SET {$set} WHERE `id` = ?", ...array_merge(array_values($f), [(int) $id]));
    }

    /**
     * The backup set changed: disconnected, or a new recovery key (review W-R1). Nothing running, and nothing finished or
     * failed for the current backup day, is trusted by the new set: those rows are stopped, so the next run does the
     * day again (the place check in step() would also notice; this keeps the admin page from showing them as done).
     */
    public static function set_changed($why)
    {
        if (synapse_mailroutes::$test_db === null && synapse_mailbackup::$test_settings !== null) {
            return; // self tests of the backup set alone have no database (the place check in step() still applies)
        }
        self::db()->query('UPDATE ' . self::t() . " SET `state` = 'stopped', `error` = ? WHERE `state` = 'running' OR (`state` IN ('good', 'failed') AND `day` = ?)",
            (string) $why, self::day(synapse_mailbackup::config()));
    }

    /** The folder of an item's backups in a day: _app, or the mailbox's folder name */
    private static function folder_of(array $c, array $keys, array $it)
    {
        return $it['kind'] === 'app' ? '_app' : self::folder_name($c, $keys, $it['mb']['address']);
    }

    /**
     * A mailbox's folder name in a day: its address, or its keyed hash in names mode "hashed". An address with other
     * characters than letters, digits and @ . _ + - (an apostrophe, a slash, ...) always gets the hash: the restore list,
     * the restore and retention take folder names as plain names, and a slash would make a folder inside the day
     * (review W-R2). The restore list still shows the address of a hashed name.
     */
    public static function folder_name(array $c, array $keys, $address)
    {
        $a = (string) $address;

        return $c['names'] !== 'hashed' && preg_match('/^[A-Za-z0-9@._+-]{1,191}$/', $a) && strpos($a, '..') === false
            ? $a : synapse_backupkey::hashed_name($keys['names'], $a);
    }

    /**
     * Where an item's backup of a day is written (review W-R1): the bucket, the path, the folder and the recovery key.
     * Progress or a finished row made for another place or key is not this day's backup here.
     */
    private static function place(array $c, array $keys, array $it)
    {
        return substr(hash('sha256', json_encode([(string) $c['bucket_id'], (string) $c['path'], self::folder_of($c, $keys, $it), (string) $keys['fingerprint']])), 0, 32);
    }

    /** Whether a run row was made for this place and key */
    private static function same_place(array $run, array $c, array $keys, array $it)
    {
        $p = json_decode((string) $run['progress'], true);

        return is_array($p) && ($p['where'] ?? null) === self::place($c, $keys, $it);
    }

    private static function start_run($day, $mailbox_id)
    {
        $db = self::db();
        $db->query('INSERT INTO ' . self::t() . ' (`day`, `mailbox_id`, `state`, `started_at`, `finished_at`, `progress`, `volumes`, `messages`, `bytes`, `error`)'
            . " VALUES (?, ?, 'running', ?, 0, '', 0, 0, 0, '')", $day, (int) $mailbox_id, time());

        return self::run_row($day, $mailbox_id);
    }

    /* ---------------- the lock ---------------- */

    /** @return resource|null */
    private static function lock()
    {
        $fp = @fopen(self::tmp_dir() . '/synapse-b2.lock', 'c');
        if ($fp && flock($fp, LOCK_EX | LOCK_NB)) {
            return $fp;
        }
        $fp && fclose($fp);

        return null;
    }

    /* ---------------- one run ---------------- */

    /**
     * Works on today's backups until $deadline.
     *
     * @param string $who cron, admin (Run now) or session (R4, with $opt['user_id'] and $opt['conn'])
     * @return array ['ok', 'text', 'done' => finished now, 'left' => still to do today, 'waiting' => R4 mailboxes waiting for
     *               their users, 'busy' => another run holds the lock]
     */
    public static function run($deadline, $who = 'cron', array $opt = [])
    {
        $c = synapse_mailbackup::config();
        if ($c['mode'] !== 'writer') {
            return ['ok' => false, 'text' => 'This install does not write the backups.', 'done' => 0, 'left' => 0];
        }
        if ($who === 'cron' && !$c['enabled']) {
            return ['ok' => true, 'text' => 'off', 'done' => 0, 'left' => 0];
        }
        $keys = synapse_mailbackup::writer_keys();
        if ($keys === null) {
            return self::finish($who, ['ok' => false, 'text' => 'The keys of the backups cannot be read on this server. Create or confirm the recovery key again.', 'done' => 0, 'left' => 0]);
        }
        $lock = self::lock();
        if (!$lock) {
            return ['ok' => true, 'busy' => true, 'text' => 'Another backup run is busy. It goes on by itself.', 'done' => 0, 'left' => 0];
        }
        try {
            self::sweep_tmp();
            // Backblaze may still answer a little after the last step: no new retry starts past this point
            $store = synapse_mailbackup::store(null, null, ['deadline' => $deadline + 10]);
            $w = synapse_mailbackup::check_writer($store);
            if (!$w['ok']) {
                return self::finish($who, ['ok' => false, 'text' => $w['error'], 'done' => 0, 'left' => 0]);
            }
            if ($who !== 'session') {
                synapse_mailroutes::sync_users();
            }
            $day = $opt['day'] ?? self::day($c);
            self::db()->query('UPDATE ' . self::t() . " SET `state` = 'stopped', `error` = ? WHERE `state` = 'running' AND `day` < ?",
                'It did not finish before the next day\'s backup started.', $day);
            $items = self::items($who, $opt);
            $done = 0;
            $left = 0;
            $waiting = 0;
            $error = '';
            $first = true;
            foreach ($items as $it) {
                $run = self::run_row($day, $it['id']);
                // done (or given up) for today, unless it was made for another bucket, path, folder name or key (W-R1)
                if ($run && in_array($run['state'], ['good', 'failed'], true) && self::same_place($run, $c, $keys, $it)) {
                    continue;
                }
                if (!$it['runnable']) {
                    $waiting++;
                    continue;
                }
                if ($error !== '' || $deadline - self::now() < (float) ($opt['min_step'] ?? self::MIN_STEP)) {
                    $left++;
                    continue;
                }
                // review W-R3: another install may take over during a run; it is checked again before each mailbox
                if (!$first) {
                    self::$test_hook && (self::$test_hook)('item', $it['id']);
                    $w = synapse_mailbackup::check_writer($store);
                    if (!$w['ok']) {
                        $error = $w['error'];
                        $left++;
                        continue;
                    }
                }
                $first = false;
                $r = self::step($store, $c, $keys, $day, $it, $deadline);
                if ($r['state'] === 'good') {
                    $done++;
                } elseif ($r['state'] !== 'failed') {
                    $left++;
                }
                if (!empty($r['stop'])) {
                    $error = $r['error'];
                }
            }
            $text = $error !== '' ? $error : ($left ? "$done finished now, $left still to do" : ($done ? "$done finished, all done for $day" : "all done for $day"));
            $text .= $waiting ? ' (' . $waiting . ($waiting === 1 ? ' mailbox waits' : ' mailboxes wait') . ' for its user to sign in)' : '';
            // part d: once a day, after the day's backups, the copies older than the retention go
            if ($who !== 'session' && $error === '' && $left === 0 && $deadline - self::now() >= 10) {
                $pr = self::prune_if_due($store, $c, $deadline);
                if ($pr !== null && ($pr['deleted'] || !$pr['ok'])) {
                    $text .= '; old backups: ' . $pr['text'];
                }
            }

            return self::finish($who, ['ok' => $error === '', 'text' => $text, 'done' => $done, 'left' => $left, 'waiting' => $waiting, 'day' => $day]);
        } catch (synapse_store_error $e) {
            return self::finish($who, ['ok' => false, 'text' => $e->getMessage(), 'done' => 0, 'left' => 0]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Records the run's result for the admin page */
    private static function finish($who, array $r)
    {
        if ($who !== 'session') {
            synapse_mailbackup::set_setting('b2_status', json_encode(['time' => time(), 'who' => $who] + array_intersect_key($r, array_flip(['ok', 'text', 'done', 'left', 'waiting', 'day']))));
        }

        return $r;
    }

    /**
     * What a run works on: the app data (SQLite installs), then the included mailboxes. R4 mailboxes run only in their
     * own user's session; the scheduled run counts them as waiting.
     */
    private static function items($who, array $opt)
    {
        $out = [];
        if ($who !== 'session' && self::app_files() !== null) {
            $out[] = ['id' => self::APP_ID, 'kind' => 'app', 'runnable' => true];
        }
        foreach (synapse_mailroutes::mailboxes($who === 'session' ? (int) ($opt['user_id'] ?? -1) : null) as $mb) {
            if (!$mb['included'] || $mb['effective'] === '') {
                continue;
            }
            if ($who === 'session') {
                if ($mb['effective'] === 'R4' && $mb['user_id'] === (int) ($opt['user_id'] ?? -1)) {
                    $out[] = ['id' => $mb['id'], 'kind' => 'mailbox', 'mb' => $mb, 'runnable' => true, 'conn' => $opt['conn'] ?? null];
                }
                continue;
            }
            $out[] = ['id' => $mb['id'], 'kind' => 'mailbox', 'mb' => $mb, 'runnable' => $mb['effective'] !== 'R4'];
        }

        return $out;
    }

    /** The SQLite database and config file for the app data copy, or null (other databases) */
    public static function app_files()
    {
        if (self::$test_app !== null) {
            return self::$test_app;
        }
        $db = synapse_schema::sqlite_file((string) rcube::get_instance()->config->get('db_dsnw'));

        return $db && is_file($db) ? ['db' => $db, 'cfg' => INSTALL_PATH . 'config/synapse.inc.php'] : null;
    }

    /* ---------------- one mailbox (or the app data) ---------------- */

    /**
     * Continues one backup until it is done, the time is used, or something fails.
     *
     * @return array ['state' => good|running|failed, 'stop' => true when the run should end (Backblaze), 'error']
     */
    private static function step(synapse_store $store, array $c, array $keys, $day, array $it, $deadline)
    {
        $run = self::run_row($day, $it['id']) ?? self::start_run($day, $it['id']);
        if (!$run) {
            return ['state' => 'running', 'stop' => true, 'error' => 'The backup state could not be saved (database error).'];
        }
        $fresh = ['vol' => 1, 'vols' => [], 'fi' => 0, 'last' => null, 'uv' => null, 'folders' => null, 'stats' => [], 'messages' => 0, 'bytes' => 0, 'tries' => 0,
            'restarts' => 0, 'where' => null];
        $p = (json_decode((string) $run['progress'], true) ?: []) + $fresh;
        $folder = self::folder_of($c, $keys, $it);
        $base = $c['path'] . '/' . $day . '/' . $folder . '/';
        // review W-R1: the volumes written so far must be in this bucket, path and folder and sealed to this key, or the
        // manifest would list volumes no key opens; else this item's day starts again at volume 1
        $where = self::place($c, $keys, $it);
        if ($p['where'] !== $where) {
            if ($p['where'] !== null || $p['vols'] || $run['state'] !== 'running') {
                $p = ['restarts' => $p['restarts']] + $fresh;
            }
            $p['where'] = $where;
            self::save_run($run['id'], ['state' => 'running', 'error' => '', 'finished_at' => 0, 'progress' => json_encode($p, JSON_UNESCAPED_SLASHES),
                'volumes' => count($p['vols']), 'messages' => $p['messages'], 'bytes' => $p['bytes']]);
        }
        $fail = static function ($text, $stop = false) use ($run, &$p, $it) {
            $p['tries']++;
            $state = $stop || $p['tries'] < self::TRIES ? 'running' : 'failed';
            self::save_run($run['id'], ['state' => $state, 'error' => $text, 'progress' => json_encode($p, JSON_UNESCAPED_SLASHES)]);
            if ($it['kind'] === 'mailbox') {
                self::mailbox_result($it['id'], ['ok' => false, 'text' => $text]);
            }

            return ['state' => $state, 'stop' => $stop, 'error' => $text];
        };

        try {
            $src = $it['kind'] === 'app' ? new synapse_backupsource_app(self::app_files()) : self::source($it, $c);
        } catch (RuntimeException $e) {
            return $fail($e->getMessage());
        }
        $vol = null;
        $tmp = null;
        $work = $p;
        $upload = static function () use (&$vol, &$tmp, &$work, &$p, $store, $base, $run) {
            $name = $base . sprintf('%06d.smb', $work['vol']);
            $info = $vol->close(true);
            $t0 = self::now();
            try {
                $store->put($name, $tmp);
            } finally {
                @unlink($tmp);
                $vol = $tmp = null;
            }
            self::measure($info['size'], self::now() - $t0);
            $work['vols'][] = ['name' => basename($name), 'size' => $info['size'], 'sha256' => $info['sha256'], 'messages' => $info['messages']];
            $work['vol']++;
            $p = $work;
            self::save_run($run['id'], ['progress' => json_encode($p, JSON_UNESCAPED_SLASHES), 'volumes' => count($p['vols']), 'messages' => $p['messages'],
                'bytes' => $p['bytes'], 'error' => '']);
        };
        $open = static function () use (&$vol, &$tmp, &$work, $keys, $base) {
            $tmp = self::tmp_dir() . '/b2vol-' . bin2hex(random_bytes(6)) . '.tmp';
            $fp = @fopen($tmp, 'x+b');
            if (!$fp) {
                throw new RuntimeException('A backup file cannot be made in temp/ (check that it is writable).');
            }
            @chmod($tmp, 0600);
            $vol = new synapse_backupvolume($fp, $keys['public'], $base . sprintf('%06d.smb', $work['vol']));
        };
        $drop = static function () use (&$vol, &$tmp) {
            if ($vol) {
                $vol->abort();
                @unlink($tmp);
            }
            $vol = $tmp = null;
        };

        try {
            if ($work['folders'] === null) {
                $work['folders'] = $src->folders();
                $p = $work;
                self::save_run($run['id'], ['progress' => json_encode($p, JSON_UNESCAPED_SLASHES)]);
            }
            $target = self::$test_target ?? self::TARGET;
            while ($work['fi'] < count($work['folders'])) {
                $f = $work['folders'][$work['fi']];
                $o = $src->open_folder($f['name']);
                if ($work['uv'] !== null && $o['uidvalidity'] !== $work['uv']) {
                    // the server renumbered this folder since the last run: start this mailbox's day again
                    $drop();
                    $work = ['vol' => 1, 'vols' => [], 'fi' => 0, 'last' => null, 'uv' => null, 'folders' => $src->folders(), 'stats' => [], 'messages' => 0, 'bytes' => 0,
                        'tries' => $work['tries'], 'restarts' => $work['restarts'] + 1, 'where' => $work['where']];
                    $p = $work;
                    self::save_run($run['id'], ['progress' => json_encode($p, JSON_UNESCAPED_SLASHES), 'volumes' => 0, 'messages' => 0, 'bytes' => 0]);
                    if ($work['restarts'] > 3) {
                        throw new RuntimeException('The mail server keeps renumbering the folder ' . $f['name'] . '.');
                    }
                    continue;
                }
                $work['uv'] = $o['uidvalidity'];
                $ids = $src->after($o['ids'], $work['last']);
                foreach (array_chunk($ids, self::BATCH) as $batch) {
                    $meta = $src->meta($f['name'], $batch);
                    foreach ($batch as $id) {
                        if (!isset($meta[$id])) {
                            continue; // deleted since the list was read
                        }
                        if ($vol && $vol->messages() > 0 && self::must_close($vol, $deadline)) {
                            $upload();

                            return ['state' => 'running', 'stop' => false, 'error' => ''];
                        }
                        if (!$vol) {
                            if ($deadline - self::now() < 3) {
                                $p = $work;
                                self::save_run($run['id'], ['progress' => json_encode($p, JSON_UNESCAPED_SLASHES)]);

                                return ['state' => 'running', 'stop' => false, 'error' => ''];
                            }
                            $open();
                        }
                        $vol->begin(['f' => $f['name'], 'u' => $id] + $meta[$id], $it['kind'] === 'app' ? 'A' : 'M');
                        $before = $vol->data_bytes();
                        if ($src->body($f['name'], $id, $vol)) {
                            $vol->end();
                            $n = $vol->data_bytes() - $before;
                            $work['messages']++;
                            $work['bytes'] += $n;
                            $work['stats'][$f['name']]['m'] = ($work['stats'][$f['name']]['m'] ?? 0) + 1;
                            $work['stats'][$f['name']]['b'] = ($work['stats'][$f['name']]['b'] ?? 0) + $n;
                        } else {
                            $vol->cancel();
                        }
                        $work['last'] = $id;
                        if ($vol->plain_bytes() >= $target) {
                            $upload();
                        }
                    }
                }
                $work['stats'][$f['name']]['uv'] = $o['uidvalidity'];
                $work['fi']++;
                $work['last'] = null;
                $work['uv'] = null;
                if (!$vol) {
                    $p = $work;
                    self::save_run($run['id'], ['progress' => json_encode($p, JSON_UNESCAPED_SLASHES)]);
                }
            }
            if ($vol) {
                $upload();
            }
            $src->close();
            $manifest = [
                'kind' => $it['kind'], 'address' => $it['kind'] === 'app' ? '' : $it['mb']['address'], 'folder' => $folder, 'day' => $day,
                'fingerprint' => $keys['fingerprint'], 'install' => synapse_mailbackup::install_id(), 'route' => $it['kind'] === 'app' ? '' : $it['mb']['effective'],
                'started' => (int) $run['started_at'], 'finished' => time(),
                'folders' => array_map(static function ($f) use ($p) {
                    $s = $p['stats'][$f['name']] ?? [];

                    return $f + ['uidvalidity' => $s['uv'] ?? null, 'messages' => $s['m'] ?? 0, 'bytes' => $s['b'] ?? 0];
                }, $p['folders']),
                'volumes' => $p['vols'], 'messages' => $p['messages'], 'bytes' => $p['bytes'],
            ];
            // review W-R3: no manifest when another install took over meanwhile (its volumes stay unfinished, retention removes them)
            self::$test_hook && (self::$test_hook)('manifest', $it['id']);
            $w = synapse_mailbackup::check_writer($store);
            if (!$w['ok']) {
                return $fail($w['error'], true);
            }
            $store->put_data($base . 'manifest.smb', synapse_backupvolume::manifest_bytes($manifest, $keys['public'], $keys['auth'], $base . 'manifest.smb'));
            self::save_run($run['id'], ['state' => 'good', 'finished_at' => time(), 'error' => '', 'progress' => json_encode($p, JSON_UNESCAPED_SLASHES)]);
            if ($it['kind'] === 'mailbox') {
                self::mailbox_result($it['id'], ['ok' => true, 'day' => $day, 'messages' => $p['messages'], 'bytes' => $p['bytes']], time());
            }

            return ['state' => 'good', 'stop' => false, 'error' => ''];
        } catch (synapse_store_error $e) {
            $drop();

            return $fail($e->getMessage(), true);
        } catch (RuntimeException $e) {
            $drop();

            return $fail($e->getMessage());
        } finally {
            $src->close();
        }
    }

    /**
     * Retention, once per backup day (the pass resumes when it ran out of time). The result is kept for the admin page.
     *
     * @return array|null the pass's result, or null when it already finished today
     */
    public static function prune_if_due(synapse_store $store, array $c, $deadline)
    {
        $day = self::day($c);
        if (synapse_mailbackup::setting('b2_pruned') === $day) {
            return null;
        }
        $r = synapse_backupretention::prune($store, $c, $day, $deadline, static function () { return self::now(); });
        $last = json_decode((string) synapse_mailbackup::setting('b2_retention'), true);
        // a pass that runs over several runs adds up its deletions
        $before = is_array($last) && ($last['day'] ?? '') === $day && empty($last['done']) ? (int) $last['deleted'] : 0;
        $r['deleted'] += $before;
        synapse_mailbackup::set_setting('b2_retention', json_encode(['time' => time(), 'day' => $day, 'ok' => $r['ok'], 'done' => $r['done'],
            'deleted' => $r['deleted'], 'kept' => count($r['kept']), 'text' => $r['text']], JSON_UNESCAPED_SLASHES));
        if ($r['done']) {
            synapse_mailbackup::set_setting('b2_pruned', $day);
        }

        return $r;
    }

    /** Close the volume now when uploading it would not fit in the time left */
    private static function must_close(synapse_backupvolume $vol, $deadline)
    {
        $rate = max(65536, (int) (synapse_mailbackup::setting('b2_rate') ?: self::RATE));

        return $deadline - self::now() <= $vol->size_estimate() / $rate + 5;
    }

    /** The measured upload speed (bytes per second), smoothed; small uploads say little and are skipped */
    private static function measure($bytes, $seconds)
    {
        if ($bytes < 262144 || $seconds <= 0) {
            return;
        }
        $old = (int) (synapse_mailbackup::setting('b2_rate') ?: 0);
        $now = (int) ($bytes / $seconds);
        synapse_mailbackup::set_setting('b2_rate', (string) ($old ? (int) ($old * 0.6 + $now * 0.4) : $now));
    }

    private static function mailbox_result($id, array $r, $time = null)
    {
        $set = $time ? ', `last_run` = ' . (int) $time : '';
        self::db()->query('UPDATE ' . self::db()->table_name('synapse_b2_mailboxes', true) . " SET `last_result` = ?{$set} WHERE `id` = ?", json_encode($r, JSON_UNESCAPED_SLASHES), (int) $id);
    }

    /** The source that reads a mailbox by its route */
    private static function source(array $it, array $c)
    {
        $mb = $it['mb'];
        $login = $mb['login'] !== '' ? $mb['login'] : $mb['address'];
        switch ($mb['effective']) {
            case 'R1':
                $dir = synapse_mailroutes::maildir($mb['address']);
                if ($dir === null) {
                    throw new RuntimeException('The mail files of ' . $mb['address'] . ' are no longer readable.');
                }

                return new synapse_backupsource_maildir($dir);
            case 'R2':
                $pw = synapse_mailroutes::master_password($mb['server']);
                if ($pw === null) {
                    throw new RuntimeException('The master password of ' . $mb['server']['name'] . ' cannot be read on this server. Enter it again.');
                }
                [$conn, $err] = synapse_mailroutes::imap_open($mb['server'], $login, ['master' => $pw]);
                break;
            case 'R3':
                $pw = synapse_mailroutes::mailbox_password(['id' => $mb['id']]);
                if ($pw === null) {
                    throw new RuntimeException('The stored password of ' . $mb['address'] . ' cannot be read on this server. Enter it again.');
                }
                [$conn, $err] = synapse_mailroutes::imap_open($mb['server'], $login, ['password' => $pw]);
                break;
            case 'R4':
                $conn = $it['conn'] ?? null;
                $err = $conn ? '' : 'This mailbox is backed up while its user is signed in.';
                break;
            default:
                throw new RuntimeException('No route reads ' . $mb['address'] . '.');
        }
        if (!$conn) {
            throw new RuntimeException($err);
        }

        return new synapse_backupsource_imap($conn, $mb['effective'] !== 'R4');
    }

    /**
     * R4: a short step in the user's own session, with the session's IMAP connection (the webmail's refresh calls it).
     *
     * @return array|null the run's result, or null when there is nothing to do
     */
    public static function session_step($user_id, rcube_imap_generic $conn, $seconds = 8)
    {
        $c = synapse_mailbackup::config();
        if ($c['mode'] !== 'writer' || !$c['enabled']) {
            return null;
        }
        $mine = array_filter(synapse_mailroutes::mailboxes((int) $user_id), static function ($mb) use ($user_id) {
            return $mb['included'] && $mb['effective'] === 'R4' && $mb['user_id'] === (int) $user_id;
        });
        $day = self::day($c);
        $open = array_filter($mine, static function ($mb) use ($day) {
            $r = self::run_row($day, $mb['id']);

            return !$r || $r['state'] === 'running';
        });
        if (!$open) {
            return null;
        }
        synapse_mailbackup::interactive(self::now(), $seconds + 4);
        try {
            // a short step: it may start with little time left, and stops at the first volume that would not fit
            return self::run(self::now() + $seconds, 'session', ['user_id' => (int) $user_id, 'conn' => $conn, 'day' => $day, 'min_step' => 2]);
        } finally {
            synapse_mailbackup::not_interactive();
        }
    }

    /** Bytes of the newest day whose backups all finished as good (for the cost hint), or null before the first one */
    public static function day_bytes()
    {
        $db = self::db();
        $res = $db->query('SELECT `day`, SUM(`bytes`) AS b, SUM(CASE WHEN `state` = \'good\' THEN 0 ELSE 1 END) AS open FROM ' . self::t() . ' GROUP BY `day` ORDER BY `day` DESC');
        while ($res && ($r = $db->fetch_assoc($res))) {
            if ((int) $r['open'] === 0 && (int) $r['b'] > 0) {
                return ['day' => $r['day'], 'bytes' => (int) $r['b']];
            }
        }

        return null;
    }

    /** For the admin page: the day's runs and the last run's result */
    public static function status($day = null)
    {
        $c = synapse_mailbackup::config();
        $day = $day ?? self::day($c);
        $last = json_decode((string) synapse_mailbackup::setting('b2_status'), true);

        return ['day' => $day, 'runs' => self::runs($day), 'last' => is_array($last) ? $last : null];
    }
}

/* ---------------- sources ---------------- */

/** Reads a mailbox over IMAP (R2, R3, and R4 with the session's connection), read-only (EXAMINE, BODY.PEEK) */
class synapse_backupsource_imap
{
    private $conn;
    private $own;

    public function __construct(rcube_imap_generic $conn, $own = true)
    {
        $this->conn = $conn;
        $this->own = $own;
    }

    /** Selectable folders, INBOX first: [['name', 'delimiter', 'special']] */
    public function folders()
    {
        $list = $this->conn->listMailboxes('', '*');
        if (!is_array($list)) {
            throw new RuntimeException('The folder list could not be read: ' . $this->conn->error);
        }
        $delim = (string) $this->conn->getHierarchyDelimiter();
        $out = [];
        foreach ($list as $name) {
            $attrs = array_map('strtolower', (array) ($this->conn->data['LIST'][$name] ?? []));
            if (in_array('\\noselect', $attrs, true) || in_array('\\nonexistent', $attrs, true)) {
                continue;
            }
            $special = array_values(array_intersect($attrs, ['\\sent', '\\drafts', '\\trash', '\\junk', '\\archive', '\\flagged', '\\all']));
            $out[] = ['name' => (string) $name, 'delimiter' => $delim, 'special' => $special];
        }
        usort($out, static function ($a, $b) {
            return [strcasecmp($a['name'], 'INBOX') !== 0, $a['name']] <=> [strcasecmp($b['name'], 'INBOX') !== 0, $b['name']];
        });

        return $out;
    }

    /** EXAMINE (read-only), then every UID: ['uidvalidity', 'ids'] */
    public function open_folder($name)
    {
        [$code, $resp] = $this->conn->execute('EXAMINE', [$this->conn->escape($name)]);
        if ($code !== rcube_imap_generic::ERROR_OK) {
            throw new RuntimeException('The folder ' . $name . ' could not be opened: ' . $this->conn->error);
        }
        $uv = preg_match('/\[UIDVALIDITY (\d+)\]/i', (string) $resp, $m) ? (int) $m[1] : 0;
        $exists = preg_match('/^\* (\d+) EXISTS/mi', (string) $resp, $m) ? (int) $m[1] : 0;
        $this->conn->selected = $name;
        $this->conn->data['EXISTS'] = $exists;
        if (!$exists) {
            return ['uidvalidity' => $uv, 'ids' => []];
        }
        [$code, $resp] = $this->conn->execute('UID SEARCH', ['ALL']);
        if ($code !== rcube_imap_generic::ERROR_OK) {
            throw new RuntimeException('The messages of ' . $name . ' could not be listed: ' . $this->conn->error);
        }
        $ids = [];
        foreach (preg_split('/\r?\n/', (string) $resp) as $line) {
            if (preg_match('/^\* SEARCH ?([\d ]*)$/i', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $u) {
                    $u !== '' && $ids[] = (int) $u;
                }
            }
        }
        sort($ids, SORT_NUMERIC);

        return ['uidvalidity' => $uv, 'ids' => $ids];
    }

    public function after(array $ids, $last)
    {
        return $last === null ? $ids : array_values(array_filter($ids, static function ($u) use ($last) { return $u > (int) $last; }));
    }

    /** Flags, internal date and size of some UIDs: uid => ['fl', 'd', 'n'] */
    public function meta($name, array $uids)
    {
        [$code, $resp] = $this->conn->execute('UID FETCH', [rcube_imap_generic::compressMessageSet($uids), '(UID FLAGS INTERNALDATE RFC822.SIZE)']);
        if ($code !== rcube_imap_generic::ERROR_OK) {
            throw new RuntimeException('The messages of ' . $name . ' could not be read: ' . $this->conn->error);
        }
        $out = [];
        foreach (preg_split('/\r?\n/', (string) $resp) as $line) {
            if (!preg_match('/^\* \d+ FETCH \((.*)\)$/i', trim($line), $m) || !preg_match('/\bUID (\d+)/i', $m[1], $u)) {
                continue;
            }
            preg_match('/\bFLAGS \(([^)]*)\)/i', $m[1], $fl);
            preg_match('/\bINTERNALDATE "([^"]+)"/i', $m[1], $d);
            preg_match('/\bRFC822\.SIZE (\d+)/i', $m[1], $n);
            $out[(int) $u[1]] = ['fl' => array_values(array_filter(preg_split('/\s+/', trim($fl[1] ?? '')), 'strlen')), 'd' => $d[1] ?? '', 'n' => (int) ($n[1] ?? 0)];
        }

        return $out;
    }

    /** Streams the whole message (BODY.PEEK[], nothing changes on the server) into the volume */
    public function body($name, $uid, synapse_backupvolume $vol)
    {
        $sink = $vol->sink();
        $ok = $this->conn->handlePartBody($name, $uid, true, '', null, null, $sink);
        fclose($sink);
        if ($ok === false && !$this->conn->connected()) {
            throw new RuntimeException('The connection to the mail server was lost.');
        }

        return $ok !== false;
    }

    public function close()
    {
        if ($this->conn) {
            // the session's connection goes on serving webmail: make it select its folder again
            $this->conn->selected = null;
            if ($this->own) {
                $this->conn->closeConnection();
            }
            $this->conn = null;
        }
    }
}

/** Reads a Maildir in this hosting account (R1): INBOX and its Maildir++ folders, read-only */
class synapse_backupsource_maildir
{
    private const FLAGS = ['D' => '\\Draft', 'F' => '\\Flagged', 'P' => '$Forwarded', 'R' => '\\Answered', 'S' => '\\Seen', 'T' => '\\Deleted'];
    private $root;
    private $files = [];

    public function __construct($root)
    {
        $this->root = rtrim($root, '/');
    }

    public function folders()
    {
        $out = [['name' => 'INBOX', 'delimiter' => '.', 'special' => []]];
        $names = [];
        foreach ((array) @scandir($this->root) as $e) {
            if (is_string($e) && strlen($e) > 1 && $e[0] === '.' && $e !== '..' && strpos($e, '/') === false && @is_dir($this->root . '/' . $e . '/cur')) {
                $names[] = substr($e, 1);
            }
        }
        sort($names, SORT_STRING);
        foreach ($names as $n) {
            $out[] = ['name' => $n, 'delimiter' => '.', 'special' => []];
        }

        return $out;
    }

    private function dir($name)
    {
        return $name === 'INBOX' ? $this->root : $this->root . '/.' . $name;
    }

    /** Message ids are the file names without the ":2," flags part, sorted */
    public function open_folder($name)
    {
        $this->files = [];
        foreach (['new', 'cur'] as $sub) {
            $h = @opendir($this->dir($name) . '/' . $sub);
            if (!$h) {
                throw new RuntimeException('The mail files of the folder ' . $name . ' cannot be read.');
            }
            while (($e = readdir($h)) !== false) {
                if ($e[0] !== '.') {
                    $this->files[strtok($e, ':')] = $sub . '/' . $e;
                }
            }
            closedir($h);
        }
        $ids = array_map('strval', array_keys($this->files));
        sort($ids, SORT_STRING);

        return ['uidvalidity' => 0, 'ids' => $ids];
    }

    public function after(array $ids, $last)
    {
        return $last === null ? $ids : array_values(array_filter($ids, static function ($i) use ($last) { return strcmp($i, (string) $last) > 0; }));
    }

    public function meta($name, array $ids)
    {
        $out = [];
        foreach ($ids as $id) {
            $file = $this->dir($name) . '/' . $this->files[$id];
            $st = @stat($file);
            if (!$st) {
                continue;
            }
            $fl = [];
            $suffix = (string) substr((string) strrchr($this->files[$id], ':'), 1);
            if (strncmp($suffix, '2,', 2) === 0) {
                foreach (str_split(substr($suffix, 2) ?: '') as $ch) {
                    isset(self::FLAGS[$ch]) && $fl[] = self::FLAGS[$ch];
                }
            }
            $out[$id] = ['fl' => $fl, 'd' => date('d-M-Y H:i:s O', $st['mtime']), 'n' => (int) $st['size']];
        }

        return $out;
    }

    public function body($name, $id, synapse_backupvolume $vol)
    {
        $fp = @fopen($this->dir($name) . '/' . $this->files[$id], 'rb');
        if (!$fp) {
            return false; // moved or deleted since the list was read
        }
        while (!feof($fp)) {
            $part = fread($fp, synapse_backupvolume::CHUNK);
            if ($part === false) {
                fclose($fp);
                throw new RuntimeException('A mail file of ' . $name . ' could not be read.');
            }
            $vol->data($part);
        }
        fclose($fp);

        return true;
    }

    public function close()
    {
    }
}

/** The app data: one record with the same snapshot as Admin › Backup (users, settings, contacts, 2FA, the keys) */
class synapse_backupsource_app
{
    private $files;

    public function __construct(?array $files)
    {
        if ($files === null) {
            throw new RuntimeException('The app data copy needs the SQLite database.');
        }
        $this->files = $files;
    }

    public function folders()
    {
        return [['name' => 'app', 'delimiter' => '', 'special' => []]];
    }

    public function open_folder($name)
    {
        return ['uidvalidity' => 0, 'ids' => ['app']];
    }

    public function after(array $ids, $last)
    {
        return $last === null ? $ids : [];
    }

    public function meta($name, array $ids)
    {
        return ['app' => ['kind' => 'app', 'version' => class_exists('synapse_core', false) ? synapse_core::VERSION : 'test', 'created' => time(), 'n' => 0]];
    }

    public function body($name, $id, synapse_backupvolume $vol)
    {
        $vol->data(synapse_backup::payload($this->files['db'], $this->files['cfg'], class_exists('synapse_core', false) ? synapse_core::VERSION : 'test'));

        return true;
    }

    public function close()
    {
    }
}
