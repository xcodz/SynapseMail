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

// Scheduled tasks (CORE-020): run every 15 minutes or hourly from cPanel Cron Jobs, Plesk Scheduled Tasks or
// DirectAdmin cron, for example:
//   php /home/you/synapsemail/plugins/synapse_core/bin/tasks.php
// One run at a time (lock); each task has a time budget and the run stops starting new tasks when the total budget is
// used. Everything works without it; with it, old rows are removed in the background and the update check runs daily.
// Mailbox backups, when they are on, run last with their own budget (Admin › Mailbox backup › Time per cron run).
if (PHP_SAPI !== 'cli') {
    // a cron job that runs php-cgi instead of the command-line PHP (common on cPanel) would otherwise end silently
    if (strpos(PHP_SAPI, 'cgi') === 0 && empty($_SERVER['REQUEST_METHOD'])) {
        echo "synapse-tasks: this needs the command-line PHP, but the cron job runs " . PHP_SAPI . ". Use for example /usr/local/bin/php"
            . " or /opt/cpanel/ea-php81/root/usr/bin/php in the command.\n";
        exit(1);
    }
    http_response_code(404);
    exit;
}

define('INSTALL_PATH', realpath(__DIR__ . '/../../..') . '/');
require INSTALL_PATH . 'program/include/clisetup.php';
require_once INSTALL_PATH . 'plugins/synapse_core/synapse_core.php';

const TOTAL_BUDGET = 50; // seconds for one run

$rc = rcube::get_instance();
$lock = @fopen(rtrim($rc->config->get('temp_dir') ?: INSTALL_PATH . 'temp', '/') . '/synapse-tasks.lock', 'c');
if (!$lock) {
    fwrite(STDERR, "synapse-tasks: cannot open the lock file in temp/ (check that temp/ is writable)\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "synapse-tasks: another run is still busy\n";
    exit(0);
}
$db = $rc->get_dbh();
$start = microtime(true);

// name => [time budget in seconds, task]; a task returns a short result text
$tasks = [
    'schema' => [20, static function () {
        $r = synapse_core::ensure_schema(true);
        $k = synapse_core::ensure_keys();

        if ($r === null && is_file(INSTALL_PATH . synapse_update::JOURNAL)) {
            return 'skipped: an update journal exists';
        }

        return ($r && !$r['ok'] ? 'FAILED: ' . $r['error'] : 'version ' . ($r['to'] ?? '?'))
            . (is_array($k) ? ", {$k['done']} secrets re-encrypted" : '');
    }],
    'cache' => [5, static function () use ($db) {
        return synapse_cache::purge($db) . ' expired rows removed';
    }],
    'events' => [5, static function () use ($db) {
        return synapse_events::prune($db) . ' old events removed';
    }],
    'devices' => [5, static function () use ($db) {
        $res = $db->query('DELETE FROM ' . $db->table_name('synapse_devices', true) . ' WHERE `expires_at` < ?', time());

        return ($res ? (int) $db->affected_rows($res) : 0) . ' expired devices removed';
    }],
    'sessions' => [5, static function () use ($db) {
        $res = $db->query('DELETE FROM ' . $db->table_name('session', true) . ' WHERE `expires_at` < ' . $db->now());

        return ($res ? (int) $db->affected_rows($res) : 0) . ' expired sessions removed';
    }],
    'update_check' => [10, static function () use ($rc) {
        $last = json_decode((string) synapse_core::setting('update'), true);
        $url = (string) (synapse_core::setting('update_url') ?: $rc->config->get('synapse_update_url'));
        if ($url === '' || (is_array($last) && time() - (int) ($last['time'] ?? 0) < 86400 && ($last['url'] ?? null) === $url)) {
            return 'not due';
        }
        $seen = (string) synapse_core::setting('update_seen') ?: null;
        $st = synapse_update::check($url, synapse_core::VERSION, $seen);
        if (!empty($st['latest']['version']) && ($seen === null || version_compare($st['latest']['version'], $seen, '>'))) {
            synapse_core::set_setting('update_seen', $st['latest']['version']);
        }
        synapse_core::set_setting('update', json_encode($st + ['time' => time(), 'url' => $url]));

        return !empty($st['error']) ? $st['error'] : ('latest ' . $st['latest']['version'] . (!empty($st['newer']) ? ' (newer than installed)' : ''));
    }],
];

$failed = 0;
foreach ($tasks as $name => [$budget, $task]) {
    if (microtime(true) - $start + $budget > TOTAL_BUDGET) {
        echo "synapse-tasks: $name skipped (time budget used)\n";
        continue;
    }
    @set_time_limit($budget + 5);
    $t = microtime(true);
    try {
        $out = $task();
    } catch (\Throwable $e) {
        $out = 'FAILED: ' . $e->getMessage();
    }
    $failed += strpos((string) $out, 'FAILED') === 0 ? 1 : 0;
    printf("synapse-tasks: %-12s %s (%.1f s)\n", $name, $out, microtime(true) - $t);
}
// heartbeat: Admin > Overview shows that scheduled tasks run
synapse_core::set_setting('cron_last', (string) time());

// mailbox backups (CE-015): after the tasks above, with their own time (1 to 14 minutes, Admin › Mailbox backup)
$b2 = json_decode((string) synapse_core::setting('b2'), true);
if (is_array($b2) && ($b2['mode'] ?? '') === 'writer' && !empty($b2['enabled'])) {
    require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_backupengine.php';
    if (synapse_backupkey::available()) {
        $secs = 60 * max(1, min(14, (int) synapse_mailbackup::config()['budget']));
        @set_time_limit($secs + 300);
        $t = microtime(true);
        try {
            $r = synapse_backupengine::run($t + $secs, 'cron');
            $out = ($r['ok'] ? '' : 'FAILED: ') . $r['text'];
        } catch (\Throwable $e) {
            $out = 'FAILED: ' . $e->getMessage();
        }
        $failed += strpos($out, 'FAILED') === 0 ? 1 : 0;
        printf("synapse-tasks: %-12s %s (%.1f s)\n", 'mailbackup', $out, microtime(true) - $t);
    }
}
flock($lock, LOCK_UN);
fclose($lock);
exit($failed ? 1 : 0);
