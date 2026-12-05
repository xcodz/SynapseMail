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
 * SynapseMail admin panel (shared-hosting edition).
 *
 * Separate from every mailbox: the admin account created by the installer signs in with its own password
 * plus a mandatory authenticator (or one-time recovery) code. Own PHP session in temp/, 15-minute idle timeout,
 * CSRF token on every change, sign-in rate limits, every action written to logs/synapse_security.log.
 */

namespace SynapseMail\Admin;

use rcube;
use RuntimeException;
use synapse_atomic;
use synapse_backup;
use synapse_core;
use synapse_deliverability;
use synapse_platform;
use synapse_secret;
use synapse_inbox;
use synapse_sendas;
use synapse_totp;
use synapse_update;

const IDLE = 900;
const ABSOLUTE = 8 * 3600;
const VIEWS = ['overview' => 'Overview', 'users' => 'Users', 'security' => 'Security', 'deliverability' => 'Deliverability', 'backup' => 'Backup', 'mailbackup' => 'Mailbox backup', 'updates' => 'Updates', 'logs' => 'Logs', 'account' => 'Admin account'];
const LOGS = ['synapse_security' => 'Security events', 'errors' => 'Errors', 'password' => 'Password changes', 'userlogins' => 'Sign-ins'];

define('INSTALL_PATH', realpath(__DIR__ . '/../../..') . '/');
define('SYNAPSE_ADMIN', true); // lets the public demo build point the admin panel at its showcase database
require_once INSTALL_PATH . 'program/include/iniset.php';
$RC = rcube::get_instance(rcube::INIT_WITH_DB);
require_once INSTALL_PATH . 'plugins/synapse_core/synapse_core.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_probe.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_sendas.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_inbox.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_deliverability.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_backup.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_update.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_platform.php';
require_once __DIR__ . '/views.php';
require_once __DIR__ . '/mailbackup.php';

// stand-ins for a missing admin, so a wrong name or password costs the same as a wrong code (random, unusable values)
const ADMIN_DUMMY_TOTP = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
const ADMIN_DUMMY_CODES = [
    '$2y$10$dr/xwMkmHHt7iizySs7EKeSG/rOwwLSGZ/XbZey3fSDJN9hivfj1a',
    '$2y$10$mTSTQAh2FI/YXcmNLYAnl./0tRW8I0PIVwJFYPlUVBaKit21hPqV6',
    '$2y$10$FgWx41AuYOpDNPAV6f1EH.qo619KVZAeobMAvA1Y1rALW2LsOMVsy',
    '$2y$10$P2mHPJsYsbpgdnXJVNxRV.wan8xz9iXK0npk2Nw13doHkevjRHGAa',
    '$2y$10$D2pzV6TGO8zg7zxoFHEJv.Gq4cPKZ9pqHaSyRImhxfbv9l0APOMtq',
    '$2y$10$7rD3R8rgBoK.parrf.iG7et9HavqNEqP6hEGh5ALhMqj.Y1To52wC',
    '$2y$10$p.5mjmQiLRmFZI6OKPnPve6Der2zjWkiXRL13MXfw/RLbGQZ6UTxG',
    '$2y$10$obQ3CNfQbERdF67QzFtfu.8UH2l6pD1Qco5NycGYvlqumwL56a7rK',
];

header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

/* ---------------- secret address: <base>/admin/<key> (also admin.php/<key> and admin.php?k=<key>) ---------------- */

$https = rcube_https();
$BASE = preg_replace('#admin(?:\.php)?(?:/[^/]*)?/?$#', '', strtok($_SERVER['REQUEST_URI'] ?? '/', '?')) ?: '/';
$KEY = admin_key($RC, $BASE);
// installs from before 2.28 keep the old address until the admin has signed in and saved the new one
$PENDING = (string) synapse_core::setting('admin_key_pending') === '1';
$given = (string) ($_GET['k'] ?? trim((string) ($_SERVER['PATH_INFO'] ?? ''), '/'));
if ($KEY === '') {
    // the private address could not be written: the panel does not answer without one
    moved_page('The admin panel needs a private address, and PHP cannot update config/synapse.inc.php. Make the config folder and that file writable for the account PHP runs as, then open this page again.');
}
if (!hash_equals($KEY, $given)) {
    // an install from before 2.28 that just got its private address: say where it is, show nothing else
    $PENDING && $given === '' ? moved_page('The admin panel has moved to a private address. Find it in config/ADMIN-URL.txt in your file manager.') : not_found();
}
$ADMIN_URL = admin_url($KEY);

/* ---------------- session (separate from webmail sessions) ---------------- */

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_save_path(INSTALL_PATH . 'temp');
session_name('synapse_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => $BASE,
    'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

$A = &$_SESSION['synapse_admin'];
if (!is_array($A)) {
    $A = ['csrf' => bin2hex(random_bytes(16))];
}
if (!empty($A['id']) && (time() - $A['seen'] > IDLE || time() - $A['since'] > ABSOLUTE)) {
    $A = ['csrf' => bin2hex(random_bytes(16)), 'flash' => ['warn', 'Signed out after inactivity.']];
}

$db = $RC->get_dbh();
synapse_core::recover_update(); // an update that stopped half way is undone first
synapse_core::ensure_schema(); // the first request after a manual update may be this one
synapse_core::ensure_keys();
$admins = $db->table_name('synapse_admins', true);
$ip = \rcube_utils::remote_addr(); // honours proxy_whitelist, so a client cannot pick its own rate-limit bucket

/* ---------------- actions (POST only, CSRF checked) ---------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // a request larger than post_max_size arrives with an empty $_POST (no csrf either): name the real cause
    if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $to = isset(VIEWS[$_GET['view'] ?? '']) ? $_GET['view'] : null;
        flash('fail', 'That file is larger than PHP accepts on this server (' . upload_limit()[1] . '). Raise upload_max_filesize and post_max_size'
            . ' in cPanel › MultiPHP INI Editor (Plesk: PHP Settings)' . ($to === 'updates' ? ', or use "Check now" to install from the update server.' : '.'));
        back($to);
    }
    if (!hash_equals($A['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        flash('fail', 'The form expired. Please try again.');
        back();
    }
    $do = (string) ($_POST['do'] ?? '');

    if ($do === 'login') {
        login($db, $admins, $ip);
        back();
    }
    if (empty($A['id'])) {
        back();
    }
    $A['seen'] = time();
    if (demo() && $do !== 'logout') {
        flash('warn', 'Not available in the demo: the admin panel is read-only here.');
        back();
    }

    if (strncmp($do, 'b2_', 3) === 0) {
        mailbackup_action($RC, $db, $admins, $A, $do); // Admin > Mailbox backup (CE-015)
    }

    switch ($do) {
        case 'confirm_url':
            if (!empty($_POST['saved']) && $KEY !== '') {
                synapse_core::set_setting('admin_key_pending', '0');
                audit('confirmed the new admin address');
                flash('ok', 'The admin panel now answers only at its private address.');
                header('Location: ' . admin_url($KEY, true), true, 303);
                exit;
            }
            back();

        case 'rotate_key':
            $new = synapse_secret::admin_key();
            if (set_admin_key($new)) {
                synapse_secret::write_admin_note(INSTALL_PATH, admin_url($new));
                audit('generated a new admin address');
                $A['new_url'] = admin_url($new);
                flash('ok', 'New admin address active. The old one now answers 404.');
                $go = admin_url($new, true);
                header('Location: ' . $go . (strpos($go, '?') ? '&' : '?') . 'view=security', true, 303);
                exit;
            }
            flash('fail', 'config/synapse.inc.php is not writable: the address was not changed.');
            back('security');

        case 'rotate_keys':
            // every stored secret is re-encrypted: a fresh authenticator code first
            if (($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
                flash('fail', $err);
                back('security');
            }
            if (demo()) {
                flash('warn', 'Demo: keys are not changed.');
                back('security');
            }
            $res = \synapse_keys::rotate(); // records keys_kid itself, under the key lock
            audit($res['ok'] ? "rotated the encryption keys to {$res['kid']} ({$res['done']} secrets re-encrypted, {$res['failed']} unreadable)" : 'key rotation failed: ' . $res['error']);
            $res['ok'] ? flash($res['failed'] ? 'warn' : 'ok', "New key {$res['kid']} is active: {$res['done']} stored secrets re-encrypted" . ($res['failed'] ? ", {$res['failed']} could not be read (they were already unreadable)." : '.'))
                : flash('fail', 'Keys not changed: ' . $res['error'] . '.');
            back('security');

        case 'update_journal_clear':
            // the journal stops migrations and re-encryption: only after a fresh authenticator code (A3)
            if (($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
                flash('fail', $err);
                back('updates');
            }
            if (demo()) {
                flash('warn', 'Demo: nothing to clear.');
                back('updates');
            }
            $intact = \synapse_update::installed_intact(INSTALL_PATH, synapse_core::VERSION);
            if (!\synapse_update::clear_journal(INSTALL_PATH)) {
                flash('fail', 'The unfinished update could not be cleared: an update is running, or db/' . basename(\synapse_update::JOURNAL) . ' cannot be removed.');
                back('updates');
            }
            synapse_core::set_setting('update_interrupted', '');
            audit('cleared the unfinished update (files of ' . synapse_core::VERSION . ($intact['ok'] ? ' complete' : ' not complete: ' . implode(', ', $intact['bad'])) . ')');
            flash($intact['ok'] ? 'ok' : 'warn', $intact['ok'] ? 'The unfinished update was cleared. Every file of ' . synapse_core::VERSION . ' is in place; the database steps run now.'
                : 'The unfinished update was cleared, but some files differ from ' . synapse_core::VERSION . ' (for example ' . implode(', ', $intact['bad']) . '). Extract the ' . synapse_core::VERSION . ' release zip over the install.');
            back('updates');

        case 'cap_check':
            \synapse_capabilities::all($db, true);
            flash('ok', 'Server capabilities checked again.');
            back();

        case 'logout':
            audit('signed out');
            $A = ['csrf' => bin2hex(random_bytes(16)), 'flash' => ['ok', 'Signed out.']];
            session_regenerate_id(true);
            back();

        case 'reset_pin':
        case 'reset_2fa':
        case 'unlock':
            $uid = (int) ($_POST['uid'] ?? 0);
            $drop = ['reset_pin' => ['synapse_pin', 'synapse_pin_lock', 'synapse_pin_fails'], 'reset_2fa' => ['synapse_otp'], 'unlock' => ['synapse_pin_lock', 'synapse_pin_fails']][$do];
            if ($name = user_prefs_drop($db, $uid, $drop)) {
                if ($do === 'reset_2fa') {
                    \synapse_factors::remove($db, $uid);
                }
                $n = end_sessions($db, $uid);
                audit(['reset_pin' => 'reset passcode of', 'reset_2fa' => 'reset 2FA of', 'unlock' => 'unlocked'][$do] . ' ' . $name . " ($n sessions ended)");
                flash('ok', ['reset_pin' => 'Passcode removed for ', 'reset_2fa' => '2FA removed for ', 'unlock' => 'Unlocked '][$do] . $name . ". $n session(s) ended.");
            }
            back('users');

        case 'end_sessions':
            $uid = (int) ($_POST['uid'] ?? 0);
            $row = $db->fetch_assoc($db->query('SELECT `username` FROM ' . $db->table_name('users', true) . ' WHERE `user_id` = ?', $uid));
            if ($row) {
                $n = end_sessions($db, $uid);
                audit("ended $n sessions of {$row['username']}");
                flash('ok', "$n session(s) ended for {$row['username']}.");
            }
            back('users');

        case 'policy':
            $policy = (string) ($_POST['policy'] ?? '');
            if (in_array($policy, synapse_core::OTP_POLICIES, true)) {
                synapse_core::set_setting('2fa_policy', $policy);
                audit("set 2FA policy to $policy");
                flash('ok', "2FA policy set to \"$policy\".");
            }
            back('security');

        case 'sendas':
            $max = (int) ($_POST['sendas_max'] ?? 0);
            $domains = array_unique(preg_split('/[\s,]+/', strtolower((string) ($_POST['sendas_domains'] ?? '')), -1, PREG_SPLIT_NO_EMPTY));
            $bad = array_filter($domains, static function ($d) { return !synapse_sendas::valid_host($d); });
            if ($max < 1 || $max > 99 || $bad) {
                flash('fail', $bad ? 'Not a domain: ' . implode(', ', $bad) : 'The limit must be between 1 and 99 addresses.');
                back('security');
            }
            synapse_core::set_setting('sendas', !empty($_POST['sendas_on']) ? '1' : '0');
            synapse_core::set_setting('sendas_max', (string) $max);
            synapse_core::set_setting('sendas_domains', implode(' ', $domains));
            synapse_core::set_setting('sendas_local', !empty($_POST['sendas_local']) ? '1' : '0');
            synapse_core::set_setting('sendas_inbox', !empty($_POST['sendas_inbox']) ? '1' : '0');
            audit('changed the Send As settings');
            flash('ok', 'Send As settings saved.');
            back('security');

        case 'recheck':
            $domain = strtolower((string) ($_POST['domain'] ?? ''));
            if (in_array($domain, mail_domains($db), true)) {
                $last = json_decode((string) \synapse_cache::get(\rcube::get_instance()->get_dbh(), 'deliv:' . $domain), true);
                if ($last && time() - $last['time'] < 300) {
                    flash('warn', 'Checked less than 5 minutes ago. Try again in ' . (5 - intdiv(time() - $last['time'], 60)) . ' minutes.');
                } else {
                    deliverability($RC, $domain, true);
                    audit("rechecked deliverability of $domain");
                }
            }
            back('deliverability', ['domain' => $domain]);

        case 'backup_create':
            // the backup holds the encryption key and every stored secret: a fresh authenticator code first
            if (($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
                flash('fail', $err);
                back('backup');
            }
            if (!db_file($RC)) {
                flash('fail', 'Backups work with the SQLite database of the shared edition only.');
                back('backup');
            }
            foreach (glob(INSTALL_PATH . 'temp/sm-backup-*.smbk') ?: [] as $old) {
                if (filemtime($old) < time() - 3600) {
                    @unlink($old);
                }
            }
            [$data, $key] = synapse_backup::create(db_file($RC), INSTALL_PATH . 'config/synapse.inc.php', synapse_core::VERSION);
            $path = INSTALL_PATH . 'temp/sm-backup-' . bin2hex(random_bytes(8)) . '.smbk';
            file_put_contents($path, $data, LOCK_EX);
            @chmod($path, 0600);
            $A['backup'] = ['path' => $path, 'name' => 'synapsemail-backup-' . gmdate('Ymd-His') . '.smbk', 'size' => strlen($data)];
            $A['backup_key'] = $key;
            audit('created a backup (' . size(strlen($data)) . ')');
            back('backup');

        case 'backup_download':
            $b = $A['backup'] ?? null;
            if (!$b || !is_file($b['path'])) {
                flash('fail', 'This backup is no longer available. Create a new one.');
                back('backup');
            }
            unset($A['backup']);
            session_write_close();
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $b['name'] . '"');
            header('Content-Length: ' . filesize($b['path']));
            readfile($b['path']);
            @unlink($b['path']);
            audit('downloaded backup ' . $b['name']);
            exit;

        case 'restore':
            $up = $_FILES['file'] ?? null;
            if (($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
                flash('fail', $err);
            } elseif (!db_file($RC)) {
                flash('fail', 'Restore works with the SQLite database of the shared edition only.');
            } elseif (!$up || $up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
                flash('fail', 'Upload failed' . ($up && in_array($up['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? ': the file is larger than PHP allows here (' . upload_limit()[1] . ').' : '.'));
            } else {
                try {
                    $backup = synapse_backup::open(file_get_contents($up['tmp_name']), $_POST['key'] ?? '');
                    // tables made on first use: create them now, the restore copies only into tables this server has
                    synapse_sendas::rows(0);
                    synapse_inbox::rows(0);
                    synapse_core::setting('service_name');
                    $db->closeConnection();
                    // this server's mailbox backup connection, mail servers and mailbox list stay (CE-015)
                    $before = \synapse_backuprestore::app_restore($backup, db_file($RC), INSTALL_PATH . 'config/synapse.inc.php');
                    // the next request migrates the restored data and re-encrypts it with the restored keys (CORE-006)
                    audit('restored backup from ' . gmdate('Y-m-d H:i', $backup['meta']['created']) . ' UTC (v' . $backup['meta']['version'] . '); previous data saved as db/' . basename($before));
                    $A = ['csrf' => bin2hex(random_bytes(16)), 'flash' => ['ok', 'Backup restored. Everyone, including you, must sign in again (the admin account is the one from the backup). The previous data was saved as db/' . basename($before) . '.']];
                    session_regenerate_id(true);
                    back();
                } catch (RuntimeException $e) {
                    audit('backup restore failed: ' . $e->getMessage());
                    flash('fail', $e->getMessage());
                }
            }
            back('backup');

        case 'update_check':
            update_status($RC, true);
            audit('checked for updates');
            back('updates');

        case 'update_url':
            $url = trim((string) ($_POST['url'] ?? ''));
            if ($url !== '' && (!preg_match('#^https://[a-z0-9.-]+(:\d+)?/\S*$#i', $url) || strlen($url) > 300)) {
                flash('fail', 'Enter a web address that starts with https:// (or leave it empty for the default).');
                back('updates');
            }
            synapse_core::set_setting('update_url', $url);
            synapse_core::set_setting('update', '');
            audit('set the update server to ' . ($url ?: 'the default'));
            flash('ok', 'Update server saved.');
            back('updates');

        case 'update_install':
        case 'update_upload':
            if (($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
                flash('fail', $err);
                back('updates');
            }
            $file = null;
            try {
                if ($do === 'update_install') {
                    $st = update_check(update_url($RC));
                    if (empty($st['newer'])) {
                        throw new RuntimeException($st['error'] ?? 'No newer version on the update server.');
                    }
                    $file = synapse_update::download($st['latest'], INSTALL_PATH . 'temp');
                } else {
                    $up = $_FILES['file'] ?? null;
                    if (!$up || $up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
                        throw new RuntimeException('Upload failed' . ($up && in_array($up['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                            ? ': the zip is larger than PHP allows here (' . upload_limit()[1] . '). Raise it in cPanel › MultiPHP INI Editor, or use "Check now" to install from the update server.' : '.'));
                    }
                    $file = INSTALL_PATH . 'temp/sm-upload-' . bin2hex(random_bytes(6)) . '.zip';
                    if (!move_uploaded_file($up['tmp_name'], $file)) {
                        throw new RuntimeException('The upload could not be saved in temp/.');
                    }
                }
                install_package($RC, $file, $do === 'update_install' ? 'from the update server' : 'from an uploaded zip');
            } catch (RuntimeException $e) {
                audit('update failed: ' . $e->getMessage());
                flash('fail', $e->getMessage());
            }
            if ($file) {
                @unlink($file);
            }
            back('updates');

        case 'service_name':
            $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($_POST['service'] ?? ''))));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
                flash('fail', 'The mail service name needs 2–40 characters.');
            } else {
                synapse_core::set_setting('service_name', $name);
                audit("set the mail service name to \"$name\"");
                flash('ok', "Login page now shows \"$name\".");
            }
            back('security');

        case 'clear_blocks':
            $n = $db->affected_rows($db->query('DELETE FROM ' . $db->table_name('synapse_ratelimit', true)));
            audit("cleared all rate-limit counters ($n)");
            flash('ok', 'All sign-in blocks and counters cleared.');
            back('security');

        case 'admin_password':
            $row = admin_row($db, $admins, $A['id']);
            $new = (string) ($_POST['new'] ?? '');
            if (!$row || !password_verify((string) ($_POST['current'] ?? ''), $row['password_hash'])) {
                flash('fail', 'Current password is incorrect.');
            } elseif (strlen($new) < 12 || $new !== (string) ($_POST['new2'] ?? '')) {
                flash('fail', 'The new password needs 12+ characters and both entries must match.');
            } else {
                $db->query("UPDATE {$admins} SET `password_hash` = ? WHERE `id` = ?", password_hash($new, PASSWORD_DEFAULT), $row['id']);
                session_regenerate_id(true);
                audit('changed the admin password');
                flash('ok', 'Admin password changed.');
            }
            back('account');

        case 'admin_recovery':
            if (($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
                flash('fail', $err);
            } else {
                $codes = synapse_totp::recovery_codes();
                $db->query("UPDATE {$admins} SET `recovery_codes` = ? WHERE `id` = ?",
                    json_encode(array_map(static function ($c) { return password_hash($c, PASSWORD_DEFAULT); }, $codes)), (int) $A['id']);
                $A['show_codes'] = $codes;
                audit('created new admin recovery codes');
            }
            back('account');
    }
    back();
}

/* ---------------- pages ---------------- */

if (empty($A['id'])) {
    signin_page(demo_note('setup') . flash_html('setup') . form('login', '<label class="field"><span class="field-label">ADMIN USERNAME</span><span class="field-control setup-input"><input name="username" type="text" autocomplete="username" required maxlength="32" spellcheck="false" autofocus></span></label>'
        . '<label class="field"><span class="field-label">PASSWORD</span><span class="field-control setup-input"><input name="password" type="password" autocomplete="current-password" required></span></label>'
        . '<label class="field"><span class="field-label">AUTHENTICATOR OR RECOVERY CODE</span><span class="field-control setup-input"><input name="code" type="text" autocomplete="one-time-code" required maxlength="12" spellcheck="false"></span></label>'
        . '<button class="access-button" type="submit"><span>SIGN IN</span><b aria-hidden="true"></b></button>')
        . '<p class="setup-hint">This is the SynapseMail administrator, not a mailbox. Lost both the authenticator and the recovery codes? Run the installer again (see INSTALL-SYNAPSEMAIL.txt).</p>');
    exit;
}

$A['seen'] = time();
finish_update($RC); // an update installed in the previous request ends here, under the new code

// first sign-in after the upgrade that introduced the private address: show it until the admin confirms
if ($PENDING && $KEY !== '') {
    shell('', 'New admin address', 'Save it before you continue', view_moved(admin_url($KEY), preg_replace('#/admin/([^/]+)$#', '/admin.php?k=$1', admin_url($KEY))));
    exit;
}

$view = isset(VIEWS[$_GET['view'] ?? '']) ? $_GET['view'] : 'overview';
$subtitles = [
    'overview' => 'Health and activity of this SynapseMail install',
    'users' => 'Mailboxes that have signed in, their 2FA and passcode state',
    'security' => 'Admin address, 2FA policy, login page and sign-in protection',
    'deliverability' => 'DNS and reputation checks for your mail domains (read-only)',
    'backup' => 'Encrypted backup and restore of the app data',
    'mailbackup' => 'Encrypted mailbox backups to Backblaze B2, and restores',
    'updates' => 'Install signed SynapseMail releases from the update server or a zip',
    'logs' => 'Security events, errors, password changes and sign-ins',
    'account' => 'Your administrator account',
];
switch ($view) {
    case 'users': $content = view_users($db); break;
    case 'security': $content = view_security($RC, $db); break;
    case 'deliverability': $content = view_deliverability($RC, $db); break;
    case 'backup': $content = view_backup($A); unset($A['backup_key']); break;
    case 'mailbackup': $content = view_mailbackup($A); unset($A['b2_kit'], $A['b2_form'], $A['b2_srv_form']); break; // the new key is shown once
    case 'updates': $content = view_updates($RC, $A); break;
    case 'logs': $content = view_logs($RC); break;
    case 'account': $content = view_account($db, $admins, $A); break;
    default: $content = view_overview($RC, $db);
}
shell($view, VIEWS[$view], $subtitles[$view], $content);

/* ---------------- sign-in ---------------- */

function login($db, $admins, $ip)
{
    global $A, $RC;
    $user = strtolower(trim((string) ($_POST['username'] ?? '')));
    $keys = demo() ? ['admip' => $ip] : ['admip' => $ip, 'admin' => $user]; // demo: one visitor cannot lock the shared account
    // one attempt is taken on every limit before anything is checked, so parallel requests get no extra guesses
    if ($wait = synapse_core::rl_take($keys)) {
        synapse_core::security_log("admin sign-in refused (rate limit) for $user");
        flash('fail', 'Too many failed attempts. Try again in ' . max(1, (int) ceil($wait / 60)) . ' minutes.');
        return;
    }
    $row = $db->fetch_assoc($db->query("SELECT * FROM {$admins} WHERE LOWER(`username`) = ?", $user));
    // same work whether or not the name exists
    $pass_ok = password_verify((string) ($_POST['password'] ?? ''), $row['password_hash'] ?? '$2y$10$TmmjNQXdqiNoFfa9WQwKT.zl.TweH0o6v.0ELOQk4Z/.38zwuNita');
    $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
    // the code is checked with the same work whatever the name and password were, so the time taken never shows
    // whether the password was right: a code is used up only when name and password are right as well
    $ok = false;
    $live = $row && $pass_ok;
    if (demo() && preg_replace('/\s+/', '', $code) === '123456') {
        $ok = $live;
    } elseif (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
        $secret = $row ? synapse_secret::open($row['totp_secret'], 'admin:' . $row['id']) : null;
        $step = synapse_totp::verify($secret ?: ADMIN_DUMMY_TOTP, $code);
        // accepted only if this request moves the stored step forward: a code signs in once
        $ok = $live && $secret && $step !== false && synapse_atomic::admin_step($db, $admins, $row['id'], $step);
    } elseif (strlen($plain = preg_replace('/[^A-Z0-9]/', '', $code)) === 8) {
        $plain = substr($plain, 0, 4) . '-' . substr($plain, 4);
        $hit = admin_recovery_hit($row ? (array) json_decode((string) $row['recovery_codes'], true) : [], $plain);
        // removed by compare-and-swap: a recovery code signs in once
        $ok = $live && $hit && synapse_atomic::admin_recovery($db, $admins, $row['id'], $plain) ? 'recovery' : false;
    }
    synapse_core::rl_settle($keys, (bool) $ok);
    if (!$ok) {
        synapse_core::security_log("admin sign-in failed for $user");
        flash('fail', 'Sign-in failed. Check the username, password and code.');
        return;
    }
    session_regenerate_id(true);
    synapse_core::rl_clear('admin', $user);
    $db->query("UPDATE {$admins} SET `last_login` = ? WHERE `id` = ?", time(), $row['id']);
    $A = ['csrf' => bin2hex(random_bytes(16)), 'id' => (int) $row['id'], 'user' => $row['username'], 'since' => time(), 'seen' => time()];
    audit('signed in' . ($ok === 'recovery' ? ' with a recovery code' : ''));
    if ($ok === 'recovery') {
        flash('warn', 'You used a recovery code. Create new codes under Admin account if you are running low.');
    }
}


/** True when $plain is one of the recovery code hashes; always checks eight hashes (padded), never stops early */
function admin_recovery_hit(array $hashes, $plain)
{
    $hashes = array_values(array_filter($hashes, 'is_string'));
    $hit = false;
    foreach (array_slice(array_merge($hashes, ADMIN_DUMMY_CODES), 0, max(8, count($hashes))) as $i => $hash) {
        $hit = password_verify($plain, $hash) && $i < count($hashes) || $hit;
    }

    return $hit;
}

/**
 * Fresh confirmation with the admin's authenticator code (restore, updates, backups, new recovery codes): one attempt
 * is taken before the check, wrong codes are counted per admin. True, or the message to show.
 */
function admin_stepup($RC, $db, $admins, $id)
{
    $keys = ['admstep' => (int) $id];
    if ($wait = synapse_core::rl_take($keys)) {
        audit('was refused a confirmation (too many wrong codes)');

        return 'Too many wrong authenticator codes. Try again in ' . max(1, (int) ceil($wait / 60)) . ' minutes.';
    }
    $ok = admin_code_ok($RC, $db, $admins, $id);
    synapse_core::rl_settle($keys, $ok);
    if (!$ok) {
        audit('entered a wrong authenticator code');

        return 'Authenticator code is incorrect.';
    }

    return true;
}

/* ---------------- users ---------------- */


/** Remove preference keys of one user; returns the username or null */
function user_prefs_drop($db, $uid, array $keys)
{
    $table = $db->table_name('users', true);
    $u = $db->fetch_assoc($db->query("SELECT `username`, `preferences` FROM {$table} WHERE `user_id` = ?", $uid));
    if (!$u) {
        return null;
    }
    $p = @unserialize((string) $u['preferences'], ['allowed_classes' => false]) ?: [];
    foreach ($keys as $k) {
        unset($p[$k]);
    }
    $db->query("UPDATE {$table} SET `preferences` = ? WHERE `user_id` = ?", serialize($p), $uid);

    return $u['username'];
}

/** Active webmail sessions per user id (session data is base64 of PHP session format) */
function session_counts($db)
{
    $out = [];
    foreach (sessions($db) as $uid) {
        $out[$uid] = ($out[$uid] ?? 0) + 1;
    }

    return $out;
}

function sessions($db)
{
    return \synapse_devices::sessions($db);
}

/** Ends every session of a user and removes the user's trusted devices */
function end_sessions($db, $uid)
{
    \synapse_devices::remove($db, $uid);

    return \synapse_devices::end_sessions($db, $uid);
}

/* ---------------- updates (signed releases) ---------------- */

/** Update server: the panel setting, else config (default https://repo.synapsecyber.io/synapsemail/release.json) */
function update_url($RC)
{
    return (string) (synapse_core::setting('update_url') ?: $RC->config->get('synapse_update_url'));
}

/** Largest file a form can upload here: the smaller of upload_max_filesize and post_max_size (0 = no limit). [bytes, label] */
function upload_limit()
{
    $bytes = static function ($v) {
        $v = trim((string) $v);

        return (int) ((float) $v * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr($v, -1))] ?? 1));
    };
    $up = $bytes(ini_get('upload_max_filesize'));
    $post = $bytes(ini_get('post_max_size'));

    return $post > 0 && ($up <= 0 || $post < $up) ? [$post, 'post_max_size ' . ini_get('post_max_size')] : [$up, 'upload_max_filesize ' . ini_get('upload_max_filesize')];
}

/**
 * Install a release zip (signature, newer version and every file checked by synapse_update). The database steps run
 * on the next request, under the new code (finish_update): this request still has the old classes loaded.
 */
function install_package($RC, $file, $how)
{
    @set_time_limit(300);
    $from = synapse_core::VERSION;
    $pkg = synapse_update::open($file, $from);
    $rollback = INSTALL_PATH . 'db/rollback-v' . $from . '-' . gmdate('Ymd-His') . '.zip';
    $schema_before = (int) synapse_core::setting('schema_version');
    $rc_before = synapse_core::roundcube_schema(); // Roundcube's own database version (A4)
    $res = synapse_update::apply($pkg, INSTALL_PATH, $rollback, null, ['schema_before' => $schema_before, 'rc_schema_before' => $rc_before]);
    $pkg['zip']->close();
    $old = glob(INSTALL_PATH . 'db/rollback-v*.zip') ?: [];
    usort($old, static function ($a, $b) { return filemtime($b) <=> filemtime($a); });
    foreach (array_slice($old, 3) as $f) {
        @unlink($f); // keep the newest three rollback copies
    }
    synapse_core::set_setting('update_finish', json_encode(['from' => $from, 'to' => $pkg['version'], 'how' => $how, 'time' => time(),
        'changed' => $res['changed'], 'added' => $res['added'], 'removed' => $res['removed'], 'rollback' => $res['rollback'] ? basename($res['rollback']) : null,
        'schema_before' => $schema_before, 'rc_schema_before' => $rc_before]));
    audit("installed the files of SynapseMail {$pkg['version']} $how ({$res['changed']} changed, {$res['added']} added, {$res['removed']} removed)");
}

/**
 * Second half of an update (CORE-008), on the first panel request under the new code: Roundcube's schema update and
 * SynapseMail's migrations (already run by ensure_schema at the start of this request). Success is reported only
 * when both worked; otherwise the previous files are put back from the rollback copy and the error is shown.
 */
function finish_update($RC)
{
    $stop = json_decode((string) synapse_core::setting('update_interrupted'), true);
    if (is_array($stop)) {
        synapse_core::set_setting('update_interrupted', '');
        if (!empty($stop['cleared'])) {
            flash('warn', "The update to {$stop['to']} stopped half way and could not be undone ({$stop['error']}), but every file of {$stop['to']} is in place, so it was kept and its database steps run now.");

            return;
        }
        flash('fail', $stop['error']
            ? "The update to {$stop['to']} stopped half way and could not be undone: {$stop['error']}. The install is mixed: extract the {$stop['to']} release zip over it in File Manager, then clear the unfinished update in Updates."
            : "The update to {$stop['to']} stopped half way (for example a time limit). The previous files were put back ({$stop['restored']}). Try the update again, or extract the zip in File Manager.");

        return;
    }
    $job = json_decode((string) synapse_core::setting('update_finish'), true);
    if (!is_array($job) || empty($job['to'])) {
        return;
    }
    synapse_core::set_setting('update_finish', '');
    $error = null;
    if (synapse_core::VERSION !== $job['to']) {
        $error = 'the new files are not in use (this page still runs ' . synapse_core::VERSION . ')';
    } else {
        try {
            if (!\rcmail_utils::db_update(INSTALL_PATH . 'SQL', 'roundcube', null, ['quiet' => true])) {
                $error = 'the Roundcube database update did not finish (see logs/errors.log)';
            } else {
                synapse_core::set_setting('roundcube_version', RCMAIL_VERSION);
            }
        } catch (\Throwable $e) {
            $error = 'the Roundcube database update failed: ' . $e->getMessage();
        }
        $schema = json_decode((string) synapse_core::setting('schema_error'), true);
        if ($error === null && ((int) synapse_core::setting('schema_version') < \synapse_schema::LATEST || $schema)) {
            $error = 'the SynapseMail database update failed: ' . ($schema['error'] ?? 'unknown error');
        }
    }
    if ($error === null) {
        $history = json_decode((string) synapse_core::setting('update_history'), true) ?: [];
        array_unshift($history, ['from' => $job['from'], 'to' => $job['to'], 'time' => $job['time'], 'how' => $job['how'], 'changed' => $job['changed'],
            'added' => $job['added'], 'removed' => $job['removed'] ?? 0, 'rollback' => $job['rollback']]);
        synapse_core::set_setting('update_history', json_encode(array_slice($history, 0, 10)));
        synapse_core::set_setting('update', '');
        audit("SynapseMail {$job['to']} is installed and its database is up to date");
        flash('ok', "SynapseMail {$job['to']} is installed: {$job['changed']} files changed, {$job['added']} added, " . ($job['removed'] ?? 0) . ' removed.'
            . ($job['rollback'] ? ' The replaced files are saved in db/' . $job['rollback'] . '.' : ''));

        return;
    }
    // the database already moved on for the new version: the previous files must not run on it (review U1); Roundcube's
    // own tables count too (A4)
    if ((int) synapse_core::setting('schema_version') > (int) ($job['schema_before'] ?? PHP_INT_MAX)
        || (isset($job['rc_schema_before']) && (int) synapse_core::roundcube_schema() > (int) $job['rc_schema_before'])) {
        synapse_core::set_setting('update_finish', json_encode($job)); // tried again on the next panel page
        audit("update to {$job['to']} not finished: {$error}; the database is already updated, so the new files stay");
        rcube::write_log('errors', synapse_core::log_safe("SynapseMail update to {$job['to']} not finished: {$error}"));
        flash('fail', "The update to {$job['to']} did not finish: {$error}. The database is already updated for {$job['to']}, so the new files stay"
            . ' (putting the old ones back would not work with it). Fix the cause (see logs/errors.log) and open the admin panel again to finish.');

        return;
    }
    $restored = 0;
    $failed = [];
    if (!empty($job['rollback'])) {
        try {
            $rb = synapse_update::rollback(INSTALL_PATH, INSTALL_PATH . 'db/' . basename($job['rollback']));
            [$restored, $failed] = [$rb['restored'], $rb['failed']];
        } catch (RuntimeException $e) {
            $error .= '; the rollback failed too: ' . $e->getMessage();
            $failed[] = '?';
        }
    }
    audit("update to {$job['to']} stopped: {$error}; {$restored} files put back" . ($failed ? ', ' . count($failed) . ' could not be' : ''));
    rcube::write_log('errors', synapse_core::log_safe("SynapseMail update to {$job['to']} stopped: {$error}"));
    flash('fail', $failed
        ? "The update to {$job['to']} did not finish: {$error}. Putting the previous files back failed for " . count($failed) . ' of them, so the install is mixed: extract the '
            . $job['from'] . ' or ' . $job['to'] . ' release zip over it in File Manager.'
        : "The update to {$job['to']} did not finish: {$error}. The previous files were put back ({$restored}), so {$job['from']} keeps running.");
}

/** Authenticator code of the signed-in admin (each code once) */
function admin_code_ok($RC, $db, $admins, $id)
{
    $row = admin_row($db, $admins, $id);
    $secret = $row ? synapse_secret::open($row['totp_secret'], 'admin:' . $row['id']) : null;
    $step = $secret ? synapse_totp::verify($secret, $_POST['code'] ?? '') : false;

    // the step is used up atomically: two parallel requests with one code cannot both pass
    return $step !== false && synapse_atomic::admin_step($db, $admins, $row['id'], $step);
}

/** Overview row; checks the network when asked or when the last check is older than a day */
function update_status($RC, $fresh = false)
{
    $url = update_url($RC);
    $last = json_decode((string) synapse_core::setting('update'), true);
    if ($fresh || !$last || time() - $last['time'] > 86400 || ($last['url'] ?? null) !== $url) {
        $last = update_check($url) + ['time' => time(), 'url' => $url];
        synapse_core::set_setting('update', json_encode($last));
    }
    $when = ' · checked ' . gmdate('Y-m-d H:i', $last['time']) . ' UTC';
    if (!empty($last['error'])) {
        return ['pending', 'Updates', $last['error'] . $when, 'N/A'];
    }
    $m = $last['latest'];
    if (!empty($last['stale'])) {
        return ['warn', 'Updates', 'The update server\'s signed release list expired on ' . ($m['expires'] ?? '?') . ': a newer release may be held back. Check github.com/xcodz/SynapseMail/releases.' . $when, 'CHECK'];
    }
    if (!$last['newer'] || version_compare($m['version'], synapse_core::VERSION, '<=')) {
        return ['pass', 'Updates', 'Up to date (latest signed release ' . $m['version'] . ')' . $when, 'OK'];
    }

    return ['warn', 'Update available: SynapseMail ' . $m['version'], 'Signed release from ' . ($m['released'] ?? 'the update server') . '. Install it under Updates.', 'NEW'];
}

/** Update check that refuses a release list older than one seen before (CORE-009), and remembers the newest */
function update_check($url)
{
    $seen = (string) synapse_core::setting('update_seen') ?: null;
    $st = synapse_update::check($url, synapse_core::VERSION, $seen);
    if (!empty($st['latest']['version']) && ($seen === null || version_compare($st['latest']['version'], $seen, '>'))) {
        synapse_core::set_setting('update_seen', $st['latest']['version']);
    }

    return $st;
}

/* ---------------- health ---------------- */

function health($RC, $db)
{
    $c = [];
    $c[] = ['pass', 'SynapseMail ' . synapse_core::VERSION, 'Roundcube ' . RCMAIL_VERSION . ' · PHP ' . PHP_VERSION, 'OK'];
    $missing = array_filter(['pdo_sqlite', 'intl', 'mbstring', 'openssl', 'json', 'fileinfo'], static function ($e) { return !extension_loaded($e); });
    $c[] = [$missing ? 'fail' : 'pass', 'PHP extensions', $missing ? 'Missing: ' . implode(', ', $missing) : 'All required extensions loaded', $missing ? 'NO' : 'OK'];
    $c[] = [rcube_https() ? 'pass' : 'fail', 'HTTPS', rcube_https() ? 'This page was served over HTTPS' : 'Not HTTPS: passwords travel in clear text', rcube_https() ? 'OK' : 'NO'];
    foreach (['temp', 'logs', 'db'] as $dir) {
        $w = is_writable(INSTALL_PATH . $dir);
        $c[] = [$w ? 'pass' : 'fail', "Folder $dir/", $w ? 'Writable' : 'Not writable by PHP', $w ? 'OK' : 'NO'];
    }
    $ws = synapse_platform::web_server($_SERVER['SERVER_SOFTWARE'] ?? '');
    $c[] = ['pass', 'Hosting', synapse_platform::PANELS[synapse_platform::panel(realpath(INSTALL_PATH))] . ' (detected) · web server ' . $ws, 'INFO'];
    $locked = is_file(INSTALL_PATH . 'config/installed.lock');
    $c[] = [$locked ? 'pass' : 'warn', 'Installer', $locked ? 'Locked' : 'config/installed.lock is missing', $locked ? 'OK' : 'CHECK'];
    // updates bring back the example file; only a real code left behind is worth a warning
    $key = is_file(INSTALL_PATH . 'setup.key') && !preg_match('/^SM-XXXX-XXXX-XXXX$/m', (string) file_get_contents(INSTALL_PATH . 'setup.key', false, null, 0, 4096));
    $extra = array_values(array_filter((array) $RC->config->get('synapse_plugins_extra', []), 'is_string'));
    $missing = synapse_core::missing_plugins_on_disk();
    $c[] = $missing ? ['fail', 'Plugins', 'Required but not installed: ' . implode(', ', $missing) . '. Nobody can sign in until they are in plugins/.', 'NO']
        : ['pass', 'Plugins', $extra ? 'Added by you: ' . implode(', ', $extra) : 'Shipped plugins only', $extra ? 'INFO' : 'OK'];
    $ring = \synapse_secret::ring();
    $c[] = $ring['current'] !== null ? ['pass', 'Encryption keys', 'Key ring in config/synapse.inc.php, current key ' . $ring['current'], 'OK']
        : ['warn', 'Encryption keys', 'No key ring: make config/synapse.inc.php writable for PHP (stored secrets keep the 3.5 format)', 'CHECK'];
    $ver = (int) synapse_core::setting('schema_version');
    $err = json_decode((string) synapse_core::setting('schema_error'), true);
    // until migration 3 runs, users with a 3.5 two-factor record cannot sign in (it fails closed): say who and why (A6)
    $waiting = $ver < 3 ? otp_waiting($db) : 0;
    $c[] = $err ? ['fail', 'Database schema', 'Version ' . $ver . ' of ' . \synapse_schema::LATEST . ': ' . $err['error'] . ' (see logs/errors.log)'
        . ($waiting ? '. ' . $waiting . ($waiting === 1 ? ' user' : ' users') . ' with two-factor sign-in from 3.5 cannot sign in until this update runs: fix the cause, then open this page again' : ''), 'NO']
        : [$ver >= \synapse_schema::LATEST ? 'pass' : 'warn', 'Database schema', 'Version ' . $ver . ' of ' . \synapse_schema::LATEST
            . ($waiting ? ': ' . $waiting . ($waiting === 1 ? ' user' : ' users') . ' with two-factor sign-in from 3.5 cannot sign in until the update runs' : ''), $ver >= \synapse_schema::LATEST ? 'OK' : 'CHECK'];
    if (($job = \synapse_update::journal(INSTALL_PATH)) !== null) {
        $c[] = ['fail', 'Unfinished update', 'An update' . (!empty($job['to']) ? ' to ' . $job['to'] : '') . ' stopped half way' . (!empty($job['error']) ? ': ' . $job['error'] : '')
            . '. Database updates wait until it is cleared in Updates.', 'NO'];
    }
    $c[] = [$key ? 'warn' : 'pass', 'setup.key', $key ? 'Still holds an installer code: delete it in File Manager' : 'Removed or example only', $key ? 'CHECK' : 'OK'];
    foreach (['imap_host' => 'IMAP', 'smtp_host' => 'SMTP'] as $k => $label) {
        $c[] = probe($RC->config->get($k), $label);
    }
    $c[] = outgoing_smtp();
    $pw = $RC->config->get('password_cpanel_host');
    $c[] = [$pw ? 'pass' : 'warn', 'Password change host', $pw ? $pw . ':2096' : 'Not set: password change uses the server hostname', $pw ? 'OK' : 'CHECK'];
    $dbfile = INSTALL_PATH . 'db/synapsemail.db';
    $free = @disk_free_space(INSTALL_PATH);
    $c[] = ['pass', 'Storage', 'Database ' . size(@filesize($dbfile)) . ($free !== false ? ' · free disk ' . size($free) : ''), 'INFO'];
    $users = (int) $db->fetch_array($db->query('SELECT COUNT(*) FROM ' . $db->table_name('users', true)))[0];
    $c[] = ['pass', 'Users', $users . ' known mailboxes · ' . count(sessions($db)) . ' active sessions', 'INFO'];

    return $c;
}

/** Users whose two-factor record is still in their preferences (3.5 format, before migration 3) */
function otp_waiting($db)
{
    $n = 0;
    $res = $db->query('SELECT `preferences` FROM ' . $db->table_name('users', true) . ' WHERE `preferences` LIKE ?', '%synapse_otp%');
    while ($res && ($row = $db->fetch_assoc($res))) {
        $prefs = @unserialize((string) $row['preferences'], ['allowed_classes' => false]);
        $n += is_array($prefs) && !empty($prefs['synapse_otp']['secret']) ? 1 : 0;
    }

    return $n;
}

function probe($host, $label)
{
    if (demo()) {
        return ['pass', "$label server", 'Demo: no mail server is connected', 'INFO'];
    }
    $host = is_array($host) ? reset($host) : (string) $host;
    $url = parse_url(strpos($host, '://') ? $host : 'tcp://' . $host);
    $name = $url['host'] ?? '';
    $port = $url['port'] ?? ($label === 'IMAP' ? 143 : 587);
    $t = microtime(true);
    $fp = $name ? @fsockopen($name, $port, $errno, $errstr, 4) : false;
    if (!$fp) {
        return ['fail', "$label server", "$name:$port not reachable" . (!empty($errstr) ? " ($errstr)" : ''), 'NO'];
    }
    fclose($fp);

    return ['pass', "$label server", "$name:$port reachable in " . (int) ((microtime(true) - $t) * 1000) . ' ms', 'OK'];
}

/** Send As needs outgoing connections to other mail servers; many shared hosts block them for PHP */
function outgoing_smtp()
{
    if (demo()) {
        return ['pass', 'Outgoing SMTP (Send As)', 'Demo: no connection is made', 'INFO'];
    }
    // reads the greeting too: a firewall can also send the connection to this server's own mail server
    $st = synapse_sendas::outbound_status();
    if (!$st['blocked'] && !$st['redirected']) {
        return ['pass', 'Outgoing SMTP (Send As)', 'This server can reach other mail servers (' . implode(', ', $st['open']) . ')', 'OK'];
    }
    $panel = synapse_platform::panel(realpath(INSTALL_PATH));
    $tip = $panel === 'cpanel' ? 'With the CSF firewall: add 465 and 587 to TCP_OUT, and set SMTP_BLOCK = 0 or add this cPanel user to SMTP_ALLOWUSER. In WHM: Tweak Settings > "Restrict outgoing SMTP to root, exim, and mailman" must be off.'
        : 'Ask your host to allow outgoing connections on ports 465 and 587 for the webmail.';
    $what = ($st['blocked'] ? 'Blocked: ' . implode(', ', $st['blocked']) . '. ' : '') . ($st['redirected'] ? 'Sent to this server\'s own mail server instead: ' . implode(', ', $st['redirected']) . '. ' : '');

    return [$st['open'] ? 'warn' : 'fail', 'Outgoing SMTP (Send As)', $what . 'Send As with outside servers will not work. ' . $tip, $st['open'] ? 'CHECK' : 'NO'];
}

/* ---------------- deliverability (read-only) ---------------- */

/** Domains of mailboxes that use this install */
function mail_domains($db)
{
    $res = $db->query('SELECT DISTINCT `username` FROM ' . $db->table_name('users', true));
    $out = [];
    while ($r = $db->fetch_assoc($res)) {
        if ($d = strtolower((string) substr(strrchr($r['username'], '@') ?: '', 1))) {
            $out[$d] = $d;
        }
    }
    sort($out);

    return array_values($out);
}

/** Cached result (1 hour) or a fresh run */
function deliverability($RC, $domain, $fresh = false)
{
    $cached = json_decode((string) \synapse_cache::get(\rcube::get_instance()->get_dbh(), 'deliv:' . $domain), true);
    if (!$fresh && $cached && time() - $cached['time'] < 3600) {
        return $cached;
    }
    $tls = [];
    foreach (['imap_host' => ['IMAP', 'imap', 993, 143], 'smtp_host' => ['SMTP', 'smtp', 465, 587]] as $k => [$label, $proto, $ssl_port, $tls_port]) {
        $u = parse_url(($h = (string) $RC->config->get($k)) && strpos($h, '://') ? $h : 'tcp://' . $h);
        $implicit = ($u['scheme'] ?? '') === 'ssl';
        $host = $u['host'] ?? '';
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            $host = 'mail.' . $domain; // the name mail apps and other servers use
        }
        $tls[$label] = [$host, $u['port'] ?? ($implicit ? $ssl_port : $tls_port), $proto, $implicit];
    }
    $result = synapse_deliverability::run($domain, sending_ip($RC, $tls['SMTP'][0]), $tls);
    \synapse_cache::set(\rcube::get_instance()->get_dbh(), 'deliv:' . $domain, json_encode($result), 30 * 86400);

    return $result;
}

/** Best guess at the public address mail leaves from: the SMTP host, else this server */
function sending_ip($RC, $smtp_host)
{
    foreach ([$smtp_host, gethostname()] as $h) {
        $ip = gethostbyname((string) $h);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $ip;
        }
    }
    $ip = $_SERVER['SERVER_ADDR'] ?? '';

    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? $ip : '';
}


/* ---------------- logs ---------------- */


/* ---------------- secret address ---------------- */

/** Key from config; installs from before 2.28 get one now (pending until the admin confirms it after signing in) */
function admin_key($RC, $base)
{
    $key = (string) $RC->config->get('synapse_admin_key');
    if (preg_match('/^[a-z0-9-]{16,64}$/', $key)) {
        return $key;
    }
    $key = synapse_secret::admin_key();
    if (!set_admin_key($key)) {
        return ''; // config not writable: keep the old address working
    }
    synapse_core::set_setting('admin_key_pending', '1');
    // the visitor who triggers this is not signed in: the host comes from the installer's note, not from the request
    synapse_secret::write_admin_note(INSTALL_PATH, note_origin(INSTALL_PATH) . $base . 'admin/' . $key);
    rcube::write_log('synapse_security', 'admin panel moved to a private address (see config/ADMIN-URL.txt)');

    return $key;
}

/** Scheme and host of the address in config/ADMIN-URL.txt (written by the installer), or a placeholder */
function note_origin($root)
{
    $note = (string) @file_get_contents($root . 'config/ADMIN-URL.txt', false, null, 0, 4096);
    if (preg_match('#^(https?://[a-z0-9.-]+(?::\d{1,5})?)/#mi', $note, $m)) {
        return strtolower($m[1]);
    }

    return 'https://YOUR-WEBMAIL-ADDRESS';
}

/** A plain notice in place of the panel (no sign-in form) */
function moved_page($text)
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "SynapseMail admin panel\n\n" . $text . "\n";
    exit;
}

/** Write (or replace) synapse_admin_key in config/synapse.inc.php, atomically */
function set_admin_key($key)
{
    $file = INSTALL_PATH . 'config/synapse.inc.php';
    $cfg = (string) @file_get_contents($file);
    if ($cfg === '') {
        return false;
    }
    $line = "\$config['synapse_admin_key'] = " . var_export($key, true) . ';';
    $cfg = preg_match("/^\\\$config\['synapse_admin_key'\].*$/m", $cfg)
        ? preg_replace("/^\\\$config\['synapse_admin_key'\].*$/m", $line, $cfg)
        : rtrim($cfg) . "\n// admin panel address: <base>/admin/<key>\n" . $line . "\n";
    $tmp = $file . '.tmp';
    if (file_put_contents($tmp, $cfg, LOCK_EX) === false || !@chmod($tmp, 0640) || !rename($tmp, $file)) {
        @unlink($tmp);

        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }

    return true;
}

/**
 * Full address of the panel. $reachable: the form that works on this server right now
 * (admin/<key> needs the .htaccess rewrite: Apache or LiteSpeed; otherwise admin.php?k=<key>).
 */
function admin_url($key, $reachable = false)
{
    $root = (rcube_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $GLOBALS['BASE'];
    $rewrite = preg_match('#/admin/[^/]+$#', strtok($_SERVER['REQUEST_URI'], '?')) || preg_match('/apache|litespeed/i', $_SERVER['SERVER_SOFTWARE'] ?? '');

    return $reachable && !$rewrite ? $root . 'admin.php?k=' . $key : $root . 'admin/' . $key;
}

function not_found()
{
    http_response_code(404);
    header('Content-Type: text/html; charset=iso-8859-1');
    echo "<!DOCTYPE HTML PUBLIC \"-//IETF//DTD HTML 2.0//EN\">\n<html><head>\n<title>404 Not Found</title>\n</head><body>\n<h1>Not Found</h1>\n<p>The requested URL was not found on this server.</p>\n</body></html>\n";
    exit;
}

/** Current address of this page (keeps ?k= when the server has no rewrite) plus parameters */
function self_url(array $params = [])
{
    $path = strtok($_SERVER['REQUEST_URI'], '?');
    if (isset($_GET['k']) && preg_match('#admin\.php$#', $path)) {
        $params = ['k' => $_GET['k']] + $params; // no rewrite: the key travels in the query
    }

    return $path . ($params ? '?' . http_build_query($params) : '');
}

/* ---------------- helpers ---------------- */

/** Path of the SQLite database file, or null for other databases */
function db_file($RC)
{
    $dsn = (string) $RC->config->get('db_dsnw');

    return preg_match('#^sqlite:///(.+?)(\?.*)?$#', $dsn, $m) ? $m[1] : null;
}

function admin_row($db, $admins, $id)
{
    return $db->fetch_assoc($db->query("SELECT * FROM {$admins} WHERE `id` = ?", $id));
}

/** Public demo build ($config['synapse_demo']): read-only panel on sample data */
function demo()
{
    return \synapse_core::demo_build();
}

function audit($what)
{
    global $A, $ip;
    if (demo()) {
        return; // the demo log view shows sample entries, never visitors
    }
    // one entry per line: names, hosts and messages cannot break the line or forge another entry
    rcube::write_log('synapse_security', synapse_core::log_safe('admin ' . ($A['user'] ?? '?') . " $what (from $ip)"));
    synapse_core::event('admin', 'admin ' . ($A['user'] ?? '?') . " $what", 0);
}

function rcube_https()
{
    return \rcube_utils::https_check();
}

function size($b)
{
    if ($b === false || $b === null) {
        return '?';
    }
    foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
        if ($b < 1024) {
            return round($b, 1) . " $u";
        }
        $b /= 1024;
    }

    return round($b, 1) . ' PB';
}


function flash($level, $text)
{
    $GLOBALS['A']['flash'] = [$level, $text];
}

/** Public demo: the notice at the top of every admin page */
function demo_note($style = 'adm')
{
    if (!demo()) {
        return '';
    }
    if ($style === 'setup') {
        return '<div class="setup-note" role="note"><p><b>DEMO</b> Sign in with admin / demo and the 2FA code 123456. The panel is read-only and shows sample data.</p></div>';
    }

    return '<div class="adm-flash warn" role="note">' . icon('info') . '<p><b>DEMO:</b> read-only admin panel with sample data. Nothing you click here changes anything.</p></div>';
}

function flash_html($style = 'adm')
{
    global $A;
    if (empty($A['flash'])) {
        return '';
    }
    [$level, $text] = $A['flash'];
    unset($A['flash']);
    if ($style === 'setup') {
        return '<div class="setup-note' . ($level === 'ok' ? ' ok' : '') . ($level === 'fail' ? ' admin-fail' : '') . '" role="status"><p>' . h($text) . '</p></div>';
    }
    $tone = ['ok' => 'ok', 'warn' => 'warn', 'fail' => 'fail'][$level] ?? 'info';

    return '<div class="adm-flash ' . $tone . '" role="status">' . icon(['ok' => 'circle-check', 'warn' => 'triangle-alert', 'fail' => 'circle-x'][$level] ?? 'info') . '<p>' . h($text) . '</p></div>';
}

function back($view = null, array $more = [])
{
    header('Location: ' . self_url(($view ? ['view' => $view] : []) + $more), true, 303);
    exit;
}

function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function form($do, $inner, $class = 'setup-form')
{
    return '<form method="post" class="' . $class . '"><input type="hidden" name="csrf" value="' . h($GLOBALS['A']['csrf']) . '"><input type="hidden" name="do" value="' . h($do) . '">' . $inner . '</form>';
}

