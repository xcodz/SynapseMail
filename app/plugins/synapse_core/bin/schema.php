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

// Brings the SynapseMail tables to the current schema: php plugins/synapse_core/bin/schema.php
// Exit code 0 when the schema is current, 1 when a migration failed (the database keeps the last good version).
if (PHP_SAPI !== 'cli') {
    // a cron job that runs php-cgi instead of the command-line PHP (common on cPanel) would otherwise end silently
    if (strpos(PHP_SAPI, 'cgi') === 0 && empty($_SERVER['REQUEST_METHOD'])) {
        echo "synapse-schema: this needs the command-line PHP, but the cron job runs " . PHP_SAPI . ". Use for example /usr/local/bin/php"
            . " or /opt/cpanel/ea-php81/root/usr/bin/php in the command.\n";
        exit(1);
    }
    http_response_code(404);
    exit;
}

define('INSTALL_PATH', realpath(__DIR__ . '/../../..') . '/');
require INSTALL_PATH . 'program/include/clisetup.php';
require_once INSTALL_PATH . 'plugins/synapse_core/synapse_core.php';

$res = synapse_core::ensure_schema(true);
if ($res === null) {
    // an update is writing files, or one stopped half way: the next web request finishes or undoes it first
    echo "SynapseMail database schema: skipped, an update journal (db/update-journal.json) exists\n";
    exit(0);
}
if (!$res['ok']) {
    fwrite(STDERR, 'SynapseMail database schema: ' . $res['error'] . "\n");
    exit(1);
}
// the key ring and the re-encryption of stored secrets, so a large install does them here, not in a web request
$keys = synapse_core::ensure_keys();
if (is_array($keys)) {
    echo "SynapseMail stored secrets re-encrypted: {$keys['done']}, already current: {$keys['kept']}, unreadable: {$keys['failed']}\n";
}
echo 'SynapseMail database schema: version ' . $res['to'] . ($res['to'] > $res['from'] ? ' (was ' . $res['from'] . ')' : '')
    . ($res['snapshot'] ? ', copy in db/' . $res['snapshot'] : '') . "\n";
