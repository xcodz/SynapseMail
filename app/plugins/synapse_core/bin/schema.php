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

// Brings the SynapseMail tables to the current schema: php plugins/synapse_core/bin/schema.php
// Exit code 0 when the schema is current, 1 when a migration failed (the database keeps the last good version).
if (PHP_SAPI !== 'cli') {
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
