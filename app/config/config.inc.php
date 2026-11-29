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

$config = [];

// Per-install values (encryption key, database, mail server) are written by the installer to
// config/synapse.inc.php. Until it exists, every web request goes to the installer.
if (is_file(__DIR__ . '/synapse.inc.php')) {
    include __DIR__ . '/synapse.inc.php';
} elseif (PHP_SAPI !== 'cli') {
    header('Location: install.php', true, 302);
    exit;
}

// self-service password change through cPanel's own webmail API (port 2096): the request is authenticated
// with the user's current password, so no API key is stored and only that mailbox can be changed.
// The host must match the server's TLS certificate; the installer detects it, otherwise the server hostname.
if (empty($config['password_cpanel_host'])) {
    $config['password_cpanel_host'] = gethostname();
}
$config['password_driver'] = 'cpanel';
$config['password_cpanel_port'] = 2096;
$config['password_confirm_current'] = true;
$config['password_minimum_length'] = 12;
$config['password_minimum_score'] = 2; // must contain a digit and a symbol
$config['password_log'] = true;

$config['smtp_user'] = '%u';
$config['smtp_pass'] = '%p';
$config['product_name'] = 'SynapseMail';
$config['support_url'] = '';
$config['skin'] = 'synapse';
$config['skins_allowed'] = ['synapse'];
$config['layout'] = 'widescreen';
$config['htmleditor'] = 1;
// empty: the editor picks Tahoma for Persian/Arabic UI languages, Inter otherwise
$config['default_font'] = '';
$config['login_autocomplete'] = 2;
// cookies are not sent with requests from other sites' pages (Roundcube's default sends them)
$config['session_samesite'] = 'Lax';
// Roundcube's session data (des_key) with authenticated AES; SynapseMail's stored secrets use their own key ring
$config['cipher_method'] = 'AES-256-GCM';
// ceiling for "remember this device" (15 days, in minutes); normal sessions use a 30 min idle timeout (synapse_core)
$config['session_lifetime'] = 21600;
$config['mail_pagesize'] = 50;
// two-factor authentication with an authenticator app: 'off', 'optional' (users choose) or 'required'
$config['synapse_2fa_policy'] = 'optional';

// Signed release manifest for the admin panel's update check (https; '' turns the check off in config/synapse.inc.php)
$config['synapse_update_url'] ??= 'https://repo.synapsecyber.io/synapsemail/release.json';
$config['plugins'] = ['synapse_core', 'archive', 'zipdownload', 'synapse_preview', 'synapse_editor', 'password'];
// plugins the admin adds, kept by updates (CORE-017): in config/synapse.inc.php, for example
//   $config['synapse_plugins_extra'] = ['managesieve'];
// A plugin can also be required (CORE-019): sign-in is refused while it is not loaded.
//   $config['synapse_plugins_required'] = ['managesieve'];
foreach ((array) ($config['synapse_plugins_extra'] ?? []) as $name) {
    if (is_string($name) && preg_match('/^[a-z0-9_]{1,64}$/', $name) && !in_array($name, $config['plugins'], true)) {
        $config['plugins'][] = $name;
    }
}
$config['dont_override'] = ['htmleditor', 'skin', 'layout', 'synapse_2fa_policy'];

// developer override (not shipped)
if (is_file(__DIR__ . '/config.local.inc.php')) {
    include __DIR__ . '/config.local.inc.php';
}
