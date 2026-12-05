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

// Restores mailbox backups from the command line (CE-015 part e): the same checks as Admin › Mailbox backup › Restore,
// without a web time limit, for very large mailboxes on a server with shell access.
//   php plugins/synapse_core/bin/b2-restore.php --list [--day=YYYY-MM-DD]
//   php plugins/synapse_core/bin/b2-restore.php --day=YYYY-MM-DD --backup=<address, m-..., or _app> [--into=<address>]
//       [--original] [--folder=<name in the backup>] [--test]
// The recovery key, and a mailbox password when the target needs one, are asked for at the prompt (not echoed), never
// taken from the command line, and never stored.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('INSTALL_PATH', realpath(__DIR__ . '/../../..') . '/');
require INSTALL_PATH . 'program/include/clisetup.php';
require_once INSTALL_PATH . 'plugins/synapse_core/synapse_core.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_backuprestore.php';

$opt = getopt('', ['list', 'day:', 'backup:', 'into:', 'original', 'folder:', 'test', 'help']);
$say = static function ($text, $code = null) {
    fwrite($code ? STDERR : STDOUT, $text . "\n");
    if ($code !== null) {
        exit($code);
    }
};
if (isset($opt['help']) || (!isset($opt['list']) && (!isset($opt['day']) || !isset($opt['backup'])))) {
    $say("Usage:\n  php plugins/synapse_core/bin/b2-restore.php --list [--day=YYYY-MM-DD]\n"
        . "  php plugins/synapse_core/bin/b2-restore.php --day=YYYY-MM-DD --backup=<address, m-..., or _app> [--into=<address>] [--original] [--folder=<name>] [--test]\n"
        . 'The recovery key is asked for at the prompt.', isset($opt['help']) ? 0 : 2);
}
if (!synapse_backupkey::available()) {
    $say('Mailbox backups need the PHP sodium extension.', 1);
}
$c = synapse_mailbackup::config();
if (!in_array($c['mode'], ['writer', 'reader'], true)) {
    $say('This install is not connected to a backup set. Connect it in Admin › Mailbox backup first.', 1);
}
try {
    $store = synapse_mailbackup::store();
    if (isset($opt['list'])) {
        $days = synapse_backuprestore::days($store, $c);
        if (!isset($opt['day'])) {
            $say($days ? "Backup days, newest first:\n  " . implode("\n  ", $days) : 'No backup days yet.', 0);
        }
        foreach (synapse_backuprestore::backups($store, $c, (string) $opt['day']) as $folder => $b) {
            $say(sprintf('  %-40s %s%s', $b['label'], $b['good'] ? 'complete' : 'unfinished (cannot be restored)', $b['label'] !== $folder && $folder !== '_app' ? "  [$folder]" : ''));
        }
        exit(0);
    }
} catch (synapse_store_error $e) {
    $say('Backblaze: ' . $e->getMessage(), 1);
}

$job = synapse_backuprestore::job();
if ($job && $job['state'] === 'running') {
    $say('A restore is going on (' . $job['folder'] . ' from ' . $job['day'] . '). Finish or stop it in Admin › Mailbox backup › Restore first.', 1);
}
$ask = static function ($prompt) {
    $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
    fwrite(STDOUT, $prompt);
    $tty && shell_exec('stty -echo 2>/dev/null');
    $line = fgets(STDIN);
    $tty && shell_exec('stty echo 2>/dev/null');
    $tty && fwrite(STDOUT, "\n");

    return trim((string) $line);
};
$backup = (string) $opt['backup'];
$test = isset($opt['test']);
$target = 0;
if ($backup !== '_app' && !$test) {
    $into = (string) ($opt['into'] ?? (strpos($backup, '@') !== false ? $backup : ''));
    $mb = $into !== '' ? synapse_mailroutes::mailbox_by_address($into) : null;
    if (!$mb) {
        $say('Name the mailbox to restore into with --into=<address> (it must be in the list on the Mailboxes tab).', 2);
    }
    $target = $mb['id'];
}
if ($backup === '_app' && !$test) {
    $say('Restoring the app data replaces users, settings and admin accounts with the backup\'s; everyone signs in again.');
    if (strtolower($ask('Type "restore" to go on: ')) !== 'restore') {
        $say('Nothing was changed.', 1);
    }
}

$key = $ask('Recovery key: ');
$pw = '';
$o = ['day' => (string) $opt['day'], 'folder' => $backup, 'target' => $target, 'mode' => isset($opt['original']) ? 'original' : 'restored',
    'only' => (string) ($opt['folder'] ?? ''), 'test' => $test];
$s = synapse_backuprestore::start($store, $c, $o, $key, $pw);
if (!$s['ok'] && strpos($s['error'], 'enter its password') !== false) {
    $pw = $ask('Password of the mailbox to restore into (used for this restore only): ');
    $s = synapse_backuprestore::start($store, $c, $o, $key, $pw);
}
if (!$s['ok']) {
    $say($s['error'], 1);
}
synapse_core::security_log('command line: started a ' . ($test ? 'test restore' : 'restore') . ' of ' . $backup . ' from ' . $o['day']);
$say('Opened with your key: ' . count($s['job']['volumes']) . ' files, ' . $s['job']['messages'] . ' messages.');
do {
    $r = synapse_backuprestore::step($store, $c, $key, $pw, microtime(true) + 600);
    $say($r['text']);
    if (!$r['ok'] && !$r['done']) {
        sleep(10); // Backblaze or the mail server: try again
    }
} while (!$r['done']);
$key = $pw = '';
synapse_core::security_log('command line: restore of ' . $backup . ' from ' . $o['day'] . ' ended: ' . $r['text']);
if ($r['ok'] || !empty($r['job']) && $r['job']['state'] === 'done') {
    synapse_backuprestore::cancel();
}
exit($r['ok'] ? 0 : 1);
