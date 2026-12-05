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
 * Admin > Mailbox backup (CE-015): the B2 connection, the recovery key and its kit, adopting backups that already
 * exist (a new server), and which install writes them. Actions are POST b2_* from admin.php.
 *
 * The recovery key is never stored: a new key is shown in the answer to the request that made it (no redirect, so
 * it is not in the session file either), and keys typed for confirming, checking or adopting are used for that
 * request only. The kit file is made in the browser from the page; a kit picked to fill a form is read in the
 * browser and never uploaded.
 */

namespace SynapseMail\Admin;

use synapse_backupengine;
use synapse_backupkey;
use synapse_backuprestore;
use synapse_core;
use synapse_mailbackup;
use synapse_mailroutes;

require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_mailbackup.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_mailroutes.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_backupengine.php';
require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_backuprestore.php';

const B2_GUIDE = 'https://github.com/xcodz/SynapseMail/blob/main/docs/MAILBOX-BACKUP.md';
/** Backblaze B2 storage price used for the estimate (USD per TB per month, December 2026) */
const B2_PRICE_TB = 6.95;

const B2_SERVER_FIELDS = ['name', 'host', 'security', 'port', 'domains', 'private_ok', 'master_mode', 'master_user', 'test_mailbox'];

function mailbackup_action($RC, $db, $admins, array &$A, $do)
{
    $stepup = ['b2_connect', 'b2_adopt', 'b2_key_create', 'b2_options', 'b2_takeover', 'b2_disconnect', 'b2_run', 'b2_restore_start',
        'b2_server_save', 'b2_server_delete', 'b2_included', 'b2_mailbox_add', 'b2_mailbox_password', 'b2_mailbox_remove', 'b2_optin'];
    // this page waits at most 30 s for Backblaze, so it answers before PHP or the web server gives up (review a-R1)
    synapse_mailbackup::interactive();
    if (!synapse_backupkey::available()) {
        flash('fail', 'Mailbox backups need the PHP sodium extension on this server.');
        back('mailbackup');
    }
    // part b actions belong to the Mailboxes tab (and a server or mailbox page)
    $more = strncmp($do, 'b2_server_', 10) === 0 || strncmp($do, 'b2_mailbox_', 11) === 0 || in_array($do, ['b2_included', 'b2_optin'], true) ? ['tab' => 'mailboxes'] : [];
    $more = strncmp($do, 'b2_restore_', 11) === 0 ? ['tab' => 'restore'] : $more;
    if (in_array($do, $stepup, true) && ($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
        if (!empty($_POST['json'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'text' => $err, 'again' => false, 'next' => self_url(['view' => 'mailbackup'] + $more + array_intersect_key($_POST, array_flip(['day']))
                + (isset($_POST['folder']) ? ['rb' => (string) $_POST['folder']] : []))]);
            exit;
        }
        flash('fail', $err);
        if ($do === 'b2_connect') {
            $A['b2_form'] = array_intersect_key($_POST, array_flip(['bucket_name', 'bucket_id', 'key_id', 'path']));
        }
        if ($do === 'b2_server_save') {
            $A['b2_srv_form'] = array_intersect_key($_POST, array_flip(B2_SERVER_FIELDS));
            $more += (int) ($_POST['id'] ?? 0) ? ['srv' => (int) $_POST['id']] : [];
        }
        if (in_array($do, ['b2_mailbox_password', 'b2_mailbox_remove'], true)) {
            $more['mb'] = (int) ($_POST['id'] ?? 0);
        }
        back('mailbackup', $more);
    }
    if ($more && !in_array(synapse_mailbackup::mode(), ['writer', 'reader'], true)) {
        flash('fail', 'Connect to a backup set first.');
        back('mailbackup');
    }
    $recovery = (string) ($_POST['recovery'] ?? '');
    switch ($do) {
        case 'b2_connect':
            $r = synapse_mailbackup::connect($_POST, $recovery);
            if (!$r['ok']) {
                $A['b2_form'] = array_intersect_key($_POST, array_flip(['bucket_name', 'bucket_id', 'key_id', 'path']));
                audit('could not connect mailbox backups: ' . $r['error']);
                flash('fail', $r['error']);
                break;
            }
            $c = synapse_mailbackup::config();
            audit('connected mailbox backups to the B2 bucket ' . $c['bucket_name'] . ', path ' . $c['path'] . ' (' . $r['mode'] . ($r['mode'] === 'reader' ? ', key ' . $c['fingerprint'] : '') . ')');
            flash('ok', [
                'connected' => 'Connected. The test passed. Now create the recovery key.',
                'found' => 'Connected. SynapseMail backups already exist at this path: enter their recovery key to use them.',
                'reader' => !empty($r['old_key']) ? 'Connected with an older recovery key: it opens the backups made with it. Restore only.' : 'Connected to the existing backups. This install can restore them; take over to write backups from here.',
                'writer' => 'Saved. The test passed.',
            ][$r['mode']] ?? 'Saved.');
            break;

        case 'b2_adopt':
            $r = synapse_mailbackup::adopt($recovery);
            audit($r['ok'] ? 'adopted the existing mailbox backups (key ' . synapse_mailbackup::config()['fingerprint'] . ($r['old_key'] ? ', an older key' : '') . ')' : 'could not adopt the existing mailbox backups: ' . $r['error']);
            flash($r['ok'] ? 'ok' : 'fail', $r['ok'] ? ($r['old_key'] ? 'This is an older recovery key: it opens the backups made with it. Restore only.' : 'The recovery key fits these backups. This install can restore them now.') : $r['error']);
            break;

        case 'b2_key_create':
            $r = synapse_mailbackup::key_create();
            if (!$r['ok']) {
                flash('fail', $r['error']);
                break;
            }
            audit('created a new backup recovery key ' . $r['fingerprint'] . ' (waiting for confirmation)');
            // shown in this answer itself, not after a redirect: the key never goes into the session file
            shell('mailbackup', VIEWS['mailbackup'], 'Encrypted mailbox backups to Backblaze B2, and restores',
                view_mailbackup($A + ['b2_kit' => ['key' => $r['key'], 'kit' => $r['kit'], 'fingerprint' => $r['fingerprint']]]));
            exit;

        case 'b2_key_confirm':
            $r = synapse_mailbackup::key_confirm($recovery);
            if (!$r['ok']) {
                flash('fail', $r['error']);
                break;
            }
            audit('confirmed the backup recovery key ' . $r['fingerprint'] . ($r['replaced'] !== '' ? ', which replaces ' . $r['replaced'] : ''));
            flash('ok', $r['replaced'] !== ''
                ? 'The new recovery key is in use. Keep the old kit until the backups made with it are deleted by retention.'
                : 'The recovery key is confirmed. Keep your kit safe: it is the only way to restore these backups.');
            break;

        case 'b2_key_cancel':
            synapse_mailbackup::key_cancel();
            audit('dropped a backup recovery key that was not confirmed');
            flash('ok', 'The new key was dropped. Nothing else changed.');
            break;

        case 'b2_key_check':
            $r = synapse_mailbackup::key_check($recovery);
            if (!$r['ok']) {
                flash('fail', $r['error']);
                break;
            }
            audit('checked a backup recovery key (' . $r['result'] . ')');
            flash($r['result'] === 'other' ? 'fail' : 'ok', [
                'current' => 'This is the current recovery key (' . $r['fingerprint'] . '). It opens these backups.',
                'older' => 'This is an older recovery key of these backups (' . $r['fingerprint'] . '). It opens only the backups made before it was replaced.',
                'other' => 'This key does not belong to these backups (it has the fingerprint ' . $r['fingerprint'] . ').',
            ][$r['result']]);
            break;

        case 'b2_options':
            [$o, $err] = synapse_mailbackup::clean_options($_POST);
            if ($err) {
                flash('fail', reset($err));
                break;
            }
            synapse_mailbackup::save_options($o);
            audit('changed the mailbox backup settings (' . ($o['enabled'] ? 'on' : 'off') . ", daily at {$o['schedule']}, {$o['retention']} days, names: {$o['names']})");
            flash('ok', 'Saved.');
            break;

        case 'b2_takeover':
            $r = synapse_mailbackup::take_over();
            audit($r['ok'] ? 'took over writing the mailbox backups' . ($r['previous'] !== '' ? ' from install ' . $r['previous'] : '') : 'could not take over the mailbox backups: ' . $r['error']);
            flash($r['ok'] ? 'ok' : 'fail', $r['ok'] ? 'This install writes the backups from now on. The other install stops at its next run.' : $r['error']);
            break;

        case 'b2_disconnect':
            $c = synapse_mailbackup::config();
            synapse_mailbackup::disconnect();
            audit('disconnected mailbox backups from the B2 bucket ' . $c['bucket_name'] . ', path ' . $c['path']);
            flash('ok', 'Disconnected. This server forgot the connection; the backups in the bucket are unchanged.');
            break;

        /* ---------------- part e: restore ---------------- */

        case 'b2_restore_start':
        case 'b2_restore_step':
            $json = !empty($_POST['json']);
            $key = (string) ($_POST['recovery'] ?? '');
            $pw = (string) ($_POST['mbox_pw'] ?? '');
            try {
                $store = synapse_mailbackup::store();
                if ($do === 'b2_restore_start') {
                    $o = ['day' => $_POST['day'] ?? '', 'folder' => $_POST['folder'] ?? '', 'target' => (int) ($_POST['target'] ?? 0),
                        'mode' => $_POST['mode'] ?? '', 'only' => $_POST['only'] ?? '', 'test' => !empty($_POST['test'])];
                    $s = synapse_backuprestore::start($store, synapse_mailbackup::config(), $o, $key, $pw);
                    $r = ['ok' => $s['ok'], 'done' => !$s['ok'], 'text' => $s['ok'] ? 'Opened with your key. ' . synapse_backuprestore::progress($s['job']) : $s['error']];
                    $j = $s['job'] ?? null;
                    audit($s['ok'] ? ($j['test'] ? 'started a test restore of ' : 'started a restore of ') . $j['folder'] . ' from ' . $j['day']
                        . ($j['target'] ? ' into ' . $j['target']['address'] . ' (' . $j['mode'] . ($j['only'] !== '' ? ', folder ' . $j['only'] : '') . ')' : '')
                        : 'could not start a restore: ' . $s['error']);
                } else {
                    $r = synapse_backuprestore::step($store, synapse_mailbackup::config(), $key, $pw, microtime(true) + 20);
                    if ($r['done'] && !empty($r['job'])) {
                        audit('restore of ' . $r['job']['folder'] . ' from ' . $r['job']['day'] . ' ended: ' . $r['text']);
                    }
                }
            } catch (\synapse_store_error $e) {
                $r = ['ok' => false, 'done' => false, 'text' => $e->getMessage()];
            }
            $key = $pw = '';
            if (!empty($r['app_restored'])) {
                // the admin accounts are the restored ones now: sign in again
                $A = ['csrf' => bin2hex(random_bytes(16)), 'flash' => ['ok', $r['text']]];
                session_regenerate_id(true);
            }
            $next = !empty($r['app_restored']) ? self_url() : self_url(['view' => 'mailbackup', 'tab' => 'restore']);
            if ($json) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => $r['ok'], 'text' => $r['text'], 'again' => $r['ok'] && !$r['done'], 'next' => $next]);
                exit;
            }
            if (empty($r['app_restored'])) {
                flash($r['ok'] ? 'ok' : 'fail', $r['text']);
            }
            header('Location: ' . $next, true, 303);
            exit;

        case 'b2_restore_cancel':
            $j = synapse_backuprestore::job();
            synapse_backuprestore::cancel();
            if ($j) {
                audit(($j['state'] === 'running' ? 'stopped the restore of ' : 'closed the restore of ') . $j['folder'] . ' from ' . $j['day']);
            }
            flash('ok', $j && $j['state'] === 'running' ? 'Stopped. The messages written so far stay where they are.' : 'Closed.');
            break;

        /* ---------------- part c: Run now ---------------- */

        case 'b2_run':
            if (synapse_mailbackup::mode() !== 'writer') {
                flash('fail', 'Only the install that writes the backups can run them.');
                break;
            }
            $A['b2_run_until'] = time() + 3600;
            audit('started a mailbox backup run from the admin page');
            back('mailbackup', ['run' => 1]);
            // no break: back() exits

        case 'b2_step':
            $json = !empty($_POST['json']);
            if ((int) ($A['b2_run_until'] ?? 0) < time()) {
                $r = ['ok' => false, 'text' => 'This run has ended. Press Run now to start again.'];
                $again = false;
            } else {
                // a step of 20 s, inside the page's 30 s for Backblaze
                $r = synapse_backupengine::run(microtime(true) + 20, 'admin', ['day' => date('Y-m-d')]);
                $again = empty($r['busy']) ? $r['ok'] && $r['left'] > 0 : true;
                if (!$again) {
                    unset($A['b2_run_until']);
                    audit('mailbox backup run from the admin page ended: ' . $r['text']);
                }
            }
            if ($json) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => $r['ok'], 'text' => $r['text'], 'again' => $again, 'busy' => !empty($r['busy']),
                    'next' => self_url(['view' => 'mailbackup'] + ($again ? ['run' => 1] : []))]);
                exit;
            }
            flash($r['ok'] ? 'ok' : 'fail', $r['text']);
            back('mailbackup', $again ? ['run' => 1] : []);
            // no break: back() exits

        case 'b2_run_stop':
            unset($A['b2_run_until']);
            audit('stopped the mailbox backup run on the admin page');
            flash('ok', 'Stopped. What was uploaded stays; the next run continues from there.');
            break;

        /* ---------------- part b: mail servers and the mailbox list ---------------- */

        case 'b2_server_save':
            $old = (int) ($_POST['id'] ?? 0) ? synapse_mailroutes::server((int) $_POST['id']) : null;
            [$r, $pw, $test, $err] = synapse_mailroutes::clean_server($_POST, $old);
            $res = $err ? ['ok' => false, 'error' => reset($err)] : synapse_mailroutes::save_server($r, $pw, $test, $old);
            if (!$res['ok']) {
                $A['b2_srv_form'] = array_intersect_key($_POST, array_flip(B2_SERVER_FIELDS));
                $more += $old ? ['srv' => $old['id']] : [];
                audit('could not save the mail server ' . $r['host'] . ' for mailbox backups: ' . $res['error']);
                flash('fail', $res['error']);
                break;
            }
            audit(($old ? 'changed' : 'added') . ' the mail server ' . $r['host'] . ':' . $r['port'] . ' for mailbox backups'
                . ($r['master_mode'] !== '' ? ' (master login ' . $r['master_user'] . ')' : '') . ($r['private_ok'] ? ', private address allowed' : ''));
            flash('ok', 'Saved. ' . $res['text']);
            break;

        case 'b2_server_delete':
            $s = synapse_mailroutes::server((int) ($_POST['id'] ?? 0));
            if ($s && synapse_mailroutes::delete_server($s['id'])) {
                audit('removed the mail server ' . $s['host'] . ':' . $s['port'] . ' from mailbox backups');
                flash('ok', 'The mail server was removed. Its master login is deleted from this server.');
            }
            break;

        case 'b2_included':
            $ch = synapse_mailroutes::set_included(array_map('intval', (array) ($_POST['inc'] ?? [])), array_map('intval', (array) ($_POST['shown'] ?? [])));
            audit('changed which mailboxes are backed up (' . $ch['on'] . ' included, ' . $ch['off'] . ' excluded)');
            flash('ok', $ch['on'] || $ch['off'] ? 'Saved: ' . $ch['on'] . ' more included, ' . $ch['off'] . ' excluded.' : 'Nothing changed.');
            break;

        case 'b2_mailbox_add':
            $addr = synapse_mailroutes::clean_address($_POST['address'] ?? '');
            if ($addr === null) {
                flash('fail', 'Enter a mailbox address, for example name@example.com.');
                break;
            }
            $mb = synapse_mailroutes::mailbox_by_address($addr);
            if (!$mb && !synapse_mailroutes::add_mailbox($addr, (string) ($_POST['login'] ?? ''), 'admin')) {
                flash('fail', 'The mailbox could not be added.');
                break;
            }
            $mb = synapse_mailroutes::mailbox_by_address($addr);
            $more['mb'] = $mb['id'];
            $pw = (string) ($_POST['password'] ?? '');
            if ($pw === '') {
                audit('added the mailbox ' . $addr . ' to mailbox backups');
                flash('ok', 'Added. Its route is chosen automatically; test it below.');
                break;
            }
            $t = synapse_mailroutes::set_password($mb, $pw, 'admin');
            audit(($t['ok'] ? 'stored a password for ' : 'could not store a password for ') . $addr . ' (mailbox backups)' . ($t['ok'] ? '' : ': ' . $t['text']));
            flash($t['ok'] ? 'ok' : 'fail', $t['ok'] ? 'Added, and the password works. ' . $t['text'] : 'Added, but the password was not stored: ' . $t['text']);
            break;

        case 'b2_mailbox_password':
            $mb = synapse_mailroutes::mailbox((int) ($_POST['id'] ?? 0));
            if ($mb) {
                $more['mb'] = $mb['id'];
                $t = synapse_mailroutes::set_password($mb, (string) ($_POST['password'] ?? ''), 'admin');
                audit(($t['ok'] ? 'stored a password for ' : 'could not store a password for ') . $mb['address'] . ' (mailbox backups)' . ($t['ok'] ? '' : ': ' . $t['text']));
                flash($t['ok'] ? 'ok' : 'fail', $t['ok'] ? 'The password works and is stored encrypted. ' . $t['text'] : 'Not stored: ' . $t['text']);
            }
            break;

        case 'b2_mailbox_forget':
            $mb = synapse_mailroutes::mailbox((int) ($_POST['id'] ?? 0));
            if ($mb && synapse_mailroutes::forget_password($mb['id'])) {
                $more['mb'] = $mb['id'];
                audit('deleted the stored password of ' . $mb['address'] . ' (mailbox backups)');
                flash('ok', 'The stored password was deleted.');
            }
            break;

        case 'b2_mailbox_remove':
            $mb = synapse_mailroutes::mailbox((int) ($_POST['id'] ?? 0));
            if ($mb && synapse_mailroutes::remove_mailbox($mb['id'])) {
                audit('removed the mailbox ' . $mb['address'] . ' from mailbox backups');
                flash('ok', 'Removed from the list. Its backups in the bucket stay until retention deletes them.');
            }
            break;

        case 'b2_mailbox_test':
            $mb = synapse_mailroutes::mailbox((int) ($_POST['id'] ?? 0));
            if ($mb) {
                $more += !empty($_POST['stay']) ? ['mb' => $mb['id']] : [];
                $t = synapse_mailroutes::test_mailbox($mb['id']);
                audit('tested the backup route of ' . $mb['address'] . ' (' . ($t['route'] ?: 'none') . ', ' . ($t['ok'] ? 'passed' : 'failed') . ')');
                flash($t['ok'] ? 'ok' : 'fail', $mb['address'] . ': ' . $t['text']);
            }
            break;

        case 'b2_optin':
            $on = !empty($_POST['user_optin']);
            synapse_mailbackup::save_options(['user_optin' => $on]);
            $gone = $on ? 0 : synapse_mailroutes::optin_off_all();
            audit(($on ? 'allowed' : 'stopped') . ' users to include their mailbox in backups with their password' . ($gone ? " ({$gone} stored passwords deleted)" : ''));
            flash('ok', $on ? 'Saved. Users see "Include my mailbox in backups" in Settings › Server Settings when no other route reads their mailbox.'
                : 'Saved.' . ($gone ? ' ' . $gone . ' password' . ($gone === 1 ? '' : 's') . ' that users stored were deleted.' : ''));
            break;
    }
    back('mailbackup', $more);
}

/* ---------------- view ---------------- */

function view_mailbackup(array $A)
{
    if (!synapse_backupkey::available()) {
        return '<div class="adm-sections">' . section('PHP sodium extension needed', 'Mailbox backups are encrypted with libsodium, which PHP provides as the <code>sodium</code> extension. This server does not have it.',
            '<ul class="adm-facts"><li><b>cPanel:</b> WHM › EasyApache 4 › Customize › PHP Extensions, search for <code>sodium</code> and add it for the PHP version SynapseMail uses.</li>'
            . '<li><b>CloudLinux:</b> cPanel › Select PHP Version › Extensions › <code>sodium</code>.</li>'
            . '<li><b>Plesk and other servers:</b> install the PHP sodium package for your PHP version (for example <code>php8.2-sodium</code>), then restart PHP.</li>'
            . '<li><b>Docker:</b> the SynapseMail image already has it.</li></ul>') . '</div>';
    }
    $c = synapse_mailbackup::config();
    $kit = $A['b2_kit'] ?? null;
    $out = [];

    if ($c['pending_fingerprint'] !== '') {
        $out[] = $kit ? kit_section($kit) : '';
        $out[] = confirm_section($c, (bool) $kit);
    }

    switch ($c['mode']) {
        case '':
            $out[] = section('How it works', '',
                '<ul class="adm-facts"><li>Every day, each mailbox is packed and <b>encrypted on this server</b>, then uploaded to your Backblaze B2 bucket.</li>'
                . '<li>The encryption uses a <b>recovery key</b> that only you keep, in a recovery kit file. This server keeps only its public half: it can write backups, never read them.</li>'
                . '<li>With the kit and access to your Backblaze account you can restore, also on a <b>new server</b> if this one is lost.</li></ul>'
                . '<p class="adm-hint"><a class="adm-link" href="' . h(B2_GUIDE) . '" target="_blank" rel="noopener">Mailbox backup guide</a>: the bucket and key to create, routes, the kit, moving to a new server.</p>');
            $out[] = connect_section($c, $A);
            break;
        case 'connected':
            if ($c['pending_fingerprint'] === '') {
                $out[] = section('Create the recovery key', 'Every backup is encrypted for this key. You get it once, in a recovery kit file, and SynapseMail asks you to confirm it before any backup runs.',
                    '<ul class="adm-facts"><li>You need it to restore, also on a new server if this one is lost.</li><li><b>Without it, nobody can restore the backups, not even SynapseCyber.</b></li>'
                    . '<li>Keep the kit in a password manager, and a printed copy somewhere safe. Not on this server, not in the bucket.</li></ul>'
                    . form('b2_key_create', code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Create recovery key', ['icon' => 'key-round']) . '</div>', 'adm-form'));
            }
            $out[] = connection_section($c, $A);
            break;
        case 'found':
            $f = (array) $c['found'];
            $out[] = section('Backups found at this path', 'SynapseMail backups already exist here. Enter their recovery key: it is checked against them, then this install can restore them. To write backups from here too, take over afterwards.',
                '<dl class="adm-dl"><dt>Key fingerprint</dt><dd><code>' . h($f['current'] ?? '') . '</code></dd><dt>Started</dt><dd>' . h(substr((string) ($f['created'] ?? ''), 0, 10)) . '</dd>'
                . '<dt>Recovery keys used</dt><dd>' . (int) ($f['keys'] ?? 0) . '</dd><dt>Written by another install since</dt><dd>' . h(substr((string) ($f['writer_since'] ?? ''), 0, 10)) . '</dd></dl>'
                . form('b2_adopt', recovery_input(true) . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Use these backups', ['icon' => 'key-round']) . '</div>', 'adm-form'));
            $out[] = connection_section($c, $A);
            break;
        default:
            $tab = in_array($_GET['tab'] ?? '', ['mailboxes', 'restore'], true) ? $_GET['tab'] : 'backups';
            $nav = '';
            foreach (['backups' => 'Backups', 'mailboxes' => 'Mailboxes', 'restore' => 'Restore'] as $k => $label) {
                $nav .= '<a class="' . ($k === $tab ? 'active' : '') . '" href="' . h(self_url(['view' => 'mailbackup'] + ($k === 'backups' ? [] : ['tab' => $k]))) . '"'
                    . ($k === $tab ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
            }
            $out[] = '<nav class="adm-tabs" aria-label="Mailbox backup">' . $nav . '</nav>';
            if ($tab === 'mailboxes') {
                $out = array_merge($out, mailboxes_tab($c, $A));
                break;
            }
            if ($tab === 'restore') {
                $out = array_merge($out, restore_tab($c));
                break;
            }
            $out[] = status_strip($c);
            if ($c['mode'] === 'reader') {
                $out[] = reader_section($c);
            } else {
                $out[] = runs_section($c, $A);
                $out[] = options_section($c);
            }
            $out[] = key_section($c);
            $out[] = connection_section($c, $A);
    }

    return '<div class="adm-sections">' . implode('', array_filter($out)) . '</div>';
}

/* ---------------- part c: backup runs ---------------- */

function runs_section(array $c, array $A)
{
    $running = (int) ($A['b2_run_until'] ?? 0) > time() && isset($_GET['run']);
    $day = $running ? date('Y-m-d') : synapse_backupengine::day($c);
    $st = synapse_backupengine::status($day);
    $items = [];
    if (synapse_backupengine::app_files() !== null) {
        $items[] = ['id' => synapse_backupengine::APP_ID, 'label' => 'App data', 'sub' => 'users, settings, keys', 'route' => 'app'];
    }
    foreach (synapse_mailroutes::mailboxes() as $mb) {
        if ($mb['included']) {
            $items[] = ['id' => $mb['id'], 'label' => $mb['address'], 'sub' => $mb['effective'] !== '' ? $mb['effective'] : 'no route', 'route' => $mb['effective']];
        }
    }
    $rows = '';
    $count = ['good' => 0, 'all' => count($items)];
    foreach ($items as $it) {
        $r = $st['runs'][$it['id']] ?? null;
        $state = $r['state'] ?? '';
        $count['good'] += $state === 'good' ? 1 : 0;
        $badge = [
            'good' => badge('ok', 'Done'), 'running' => badge('info', 'In progress'), 'failed' => badge('fail', 'Failed'), 'stopped' => badge('warn', 'Stopped'),
        ][$state] ?? ($it['route'] === 'R4' ? badge('off', 'Waits for sign-in') : ($it['route'] === '' ? badge('warn', 'No route') : badge('off', 'Not started')));
        $rows .= '<tr><td class="adm-span"><b class="adm-mono">' . h($it['label']) . '</b> <small class="adm-dim">' . h($it['sub']) . '</small></td>'
            . '<td data-label="State">' . $badge . '</td>'
            . '<td class="adm-num" data-label="Messages">' . ($r ? number_format((int) $r['messages']) : '<span class="adm-dim">0</span>') . '</td>'
            . '<td class="adm-num" data-label="Size">' . ($r ? h(size((int) $r['bytes'])) : '<span class="adm-dim">0</span>') . '</td>'
            . '<td class="adm-num" data-label="Files">' . ($r ? (int) $r['volumes'] + ($state === 'good' ? 1 : 0) : 0) . '</td>'
            . '<td class="adm-span" data-label="Note">' . ($r && $r['error'] !== '' ? '<small>' . h($r['error']) . '</small>' : '<span class="adm-dim">' . ($state === 'good' ? h(short_time(gmdate('Y-m-d H:i:s', (int) $r['finished_at']) . ' +0000')) : '') . '</span>') . '</td></tr>';
    }
    $last = $st['last'];
    $cron = (int) synapse_core::setting('cron_last');
    $facts = '<dl class="adm-dl"><dt>Backup day</dt><dd>' . h($day) . ' · ' . $count['good'] . ' of ' . $count['all'] . ' done</dd>'
        . '<dt>Last run</dt><dd>' . ($last ? h(short_time(gmdate('Y-m-d H:i:s', (int) $last['time']) . ' +0000')) . ' UTC, ' . h(['cron' => 'scheduled', 'admin' => 'Run now'][$last['who']] ?? $last['who']) . ': '
            . ($last['ok'] ? '' : badge('fail', 'Failed') . ' ') . h($last['text']) : 'never') . '</dd>'
        . '<dt>Old backups</dt><dd>' . retention_text() . '</dd>'
        . (synapse_backupengine::app_files() === null ? '<dt>App data</dt><dd><span class="adm-dim">The daily app data copy needs the SQLite database. Back up your MySQL or PostgreSQL database with its own tools.</span></dd>' : '')
        . '<dt>Scheduled tasks</dt><dd>' . ($cron && time() - $cron < 7200 ? 'last ran ' . h(short_time(gmdate('Y-m-d H:i:s', $cron) . ' +0000')) . ' UTC'
            : badge('warn', 'Not running') . ' Add a cron job every 15 minutes: <code>php ' . h(INSTALL_PATH . 'plugins/synapse_core/bin/tasks.php') . '</code>. Until then, use Run now.') . '</dd></dl>';
    $table = '<div class="adm-table-wrap"><table class="adm-table adm-cards"><thead><tr><th scope="col">Backup</th><th scope="col">State</th><th scope="col" class="adm-num">Messages</th>'
        . '<th scope="col" class="adm-num">Size</th><th scope="col" class="adm-num">Files</th><th scope="col">Note</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    if ($running) {
        $action = '<div class="adm-run" role="status" aria-live="polite"><p id="b2RunText">Backing up. Keep this page open; each step takes up to 20 seconds.</p></div>'
            . '<form method="post" class="adm-form" id="b2Step" data-auto="1"><input type="hidden" name="csrf" value="' . h($GLOBALS['A']['csrf']) . '"><input type="hidden" name="do" value="b2_step">'
            . '<div class="adm-form-actions">' . button('Continue', ['tone' => 'ghost', 'icon' => 'play']) . '</div></form>'
            . form('b2_run_stop', '<div class="adm-form-actions">' . button('Stop', ['tone' => 'ghost', 'icon' => 'square']) . '</div>', 'adm-form');
    } else {
        $action = form('b2_run', code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Run now', ['icon' => 'play']) . '</div>'
            . '<p class="adm-hint">Backs up what is not done today while this page stays open, in steps of 20 seconds. For hosts without scheduled tasks, or to test.</p>', 'adm-form');
    }

    return card('Backup runs', '<p class="adm-hint">Each day every included mailbox and the app data are copied in full. Mailboxes read while their users are signed in (R4) are backed up during their sessions.</p>'
        . $facts . $table . '<div class="adm-run-actions">' . $action . '</div>', ['icon' => 'history']);
}

/** The last retention pass (part d), for the Backup runs card */
function retention_text()
{
    $r = json_decode((string) synapse_mailbackup::setting('b2_retention'), true);
    if (!is_array($r)) {
        return '<span class="adm-dim">no pass yet: it runs once a day, after the day\'s backups</span>';
    }

    return h(short_time(gmdate('Y-m-d H:i:s', (int) $r['time']) . ' +0000')) . ' UTC: ' . (!empty($r['ok']) ? '' : badge('fail', 'Stopped') . ' ')
        . h($r['text']) . (empty($r['done']) && !empty($r['ok']) ? ' <span class="adm-dim">(goes on with the next run)</span>' : '');
}

/* ---------------- part e: restore ---------------- */

function restore_tab(array $c)
{
    $job = synapse_backuprestore::job();
    if ($job) {
        return [restore_job($job)];
    }
    // the bucket is read while this page loads: at most 30 s, like the actions
    synapse_mailbackup::interactive();
    try {
        $store = synapse_mailbackup::store();
        $days = synapse_backuprestore::days($store, $c);
        $day = in_array($_GET['day'] ?? '', $days, true) ? $_GET['day'] : ($days[0] ?? '');
        $backups = $day !== '' ? synapse_backuprestore::backups($store, $c, $day) : [];
    } catch (\synapse_store_error $e) {
        return [section('Restore', '', '<p>' . badge('fail', 'Backblaze') . ' ' . h($e->getMessage()) . '</p>')];
    }
    if (!$days) {
        return [section('Restore', '', empty_state('history', 'No backups yet', 'The bucket holds no backup day at ' . $c['path'] . '/ yet.'))];
    }
    $opts = '';
    foreach ($days as $d) {
        $opts .= '<option value="' . h($d) . '"' . ($d === $day ? ' selected' : '') . '>' . h($d) . '</option>';
    }
    $pick = '<form method="get" class="adm-form adm-inline">' . (isset($_GET['k']) ? '<input type="hidden" name="k" value="' . h($_GET['k']) . '">' : '')
        . '<input type="hidden" name="view" value="mailbackup"><input type="hidden" name="tab" value="restore">'
        . '<label class="adm-field"><span>Backup day</span><select name="day" data-ui-select>' . $opts . '</select></label>'
        . '<div class="adm-form-actions">' . button('Show', ['tone' => 'ghost', 'icon' => 'search']) . '</div></form>';
    $rows = '';
    foreach ($backups as $folder => $b) {
        $rows .= '<tr><td class="adm-span"><b class="adm-mono">' . h($b['label']) . '</b>' . ($b['label'] !== $folder && $folder !== '_app' ? ' <small class="adm-dim adm-mono">' . h($folder) . '</small>' : '') . '</td>'
            . '<td data-label="State">' . ($b['good'] ? badge('ok', 'Complete') : badge('warn', 'Unfinished')) . '</td>'
            . '<td class="adm-actions">' . ($b['good'] ? '<a class="adm-btn ghost sm" href="' . h(self_url(['view' => 'mailbackup', 'tab' => 'restore', 'day' => $day, 'rb' => $folder])) . '">' . icon('history') . '<span>Restore…</span></a>' : '<span class="adm-dim">cannot be restored</span>') . '</td></tr>';
    }
    $list = section('Restore', 'Pick a day, then a backup. Mail goes into a new folder "Restored &lt;day&gt;" by default, so nothing is overwritten. You need the recovery key from your kit; it is used for each step and never stored.',
        $pick . '<div class="adm-table-wrap"><table class="adm-table adm-cards"><thead><tr><th scope="col">Backup</th><th scope="col">State</th><th scope="col" class="adm-actions">Actions</th></tr></thead><tbody>' . $rows . '</tbody></table></div>');
    $rb = (string) ($_GET['rb'] ?? '');

    return isset($backups[$rb]) && $backups[$rb]['good'] ? [restore_form($day, $rb, $backups[$rb]['label']), $list] : [$list];
}

function restore_form($day, $folder, $label)
{
    $hidden = '<input type="hidden" name="day" value="' . h($day) . '"><input type="hidden" name="folder" value="' . h($folder) . '">';
    $test = checkbox('test', 'Test restore only', false, 'Downloads and checks every file and counts the messages. Nothing is written.');
    if ($folder === '_app') {
        $what = '<ul class="adm-facts"><li>Users, settings, contacts, Send As, 2FA and the keys that open stored passwords come back as they were on ' . h($day) . '.</li>'
            . '<li><b>Everyone, including you, signs in again</b>, with the admin account from the backup.</li>'
            . '<li>This server keeps its own backup connection, recovery key, mail servers and mailbox list.</li>'
            . '<li>The data from before is saved in db/ first.</li></ul>';
        $fields = $what . $test;
        $title = 'Restore app data from ' . $day;
    } else {
        $boxes = ['' => 'Choose a mailbox'];
        $sel = '';
        foreach (synapse_mailroutes::mailboxes() as $mb) {
            $boxes[$mb['id']] = $mb['address'] . ' (' . ($mb['effective'] !== '' ? $mb['effective'] : 'no route') . ')';
            $sel = $mb['address'] === $label ? (string) $mb['id'] : $sel;
        }
        $fields = '<div class="adm-grid2">' . select('Restore into', 'target', $boxes, $sel, 'A mailbox in the list (Mailboxes tab). Not needed for a test.')
            . select('Where', 'mode', ['restored' => 'New folder "Restored ' . $day . '"', 'original' => 'Original folders'], 'restored',
                'Original folders may get a second copy of messages that are still there.')
            . input('Only this folder (optional)', 'only', ['class' => 'adm-mono-input', 'hint' => 'Its name in the backup, for example INBOX or Sent.', 'attrs' => ['autocomplete' => 'off', 'spellcheck' => 'false']])
            . input('Mailbox password (if needed)', 'mbox_pw', ['type' => 'password', 'class' => 'adm-mono-input', 'hint' => 'Only for a mailbox without a master login or stored password. Used for this restore only.', 'attrs' => ['autocomplete' => 'new-password']])
            . '</div>' . $test;
        $title = 'Restore ' . $label . ' from ' . $day;
    }

    return section($title, 'Each file is checked against the backup\'s manifest before anything is written. Keep this page open while it runs; if it closes, enter the key again to go on.'
        . ($folder === '_app' ? '' : ' <b>Restoring into another person\'s mailbox shows them this mail.</b>'),
        '<form method="post" class="adm-form" id="b2Restore"><input type="hidden" name="csrf" value="' . h($GLOBALS['A']['csrf']) . '"><input type="hidden" name="do" value="b2_restore_start">'
        . $hidden . $fields . recovery_input(true, 'Recovery key') . code_input('Your authenticator code')
        . '<div class="adm-form-actions">' . button('Start', ['icon' => 'history', 'attrs' => ['data-busy' => 'Opening…']]) . '</div></form>'
        . '<div class="adm-run" role="status" aria-live="polite" hidden id="b2RestoreBox"><p id="b2RestoreText"></p></div>');
}

/** A restore that is going on, done or stopped */
function restore_job(array $job)
{
    $state = ['running' => badge('info', 'Going on'), 'done' => badge('ok', 'Finished'), 'failed' => badge('fail', 'Stopped')][$job['state']] ?? '';
    $facts = '<dl class="adm-dl"><dt>Backup</dt><dd class="adm-mono">' . h($job['folder']) . ' · ' . h($job['day']) . '</dd>'
        . '<dt>Into</dt><dd>' . ($job['test'] ? 'nothing (test restore)' : ($job['target'] ? h($job['target']['address']) . ', ' . ($job['mode'] === 'original' ? 'original folders' : '"Restored ' . h($job['day']) . '"') . ($job['only'] !== '' ? ', only ' . h($job['only']) : '') : 'this server\'s app data')) . '</dd>'
        . '<dt>State</dt><dd>' . $state . ' ' . h(synapse_backuprestore::progress($job)) . '</dd>'
        . '<dt>Key</dt><dd class="adm-mono">' . h($job['fingerprint']) . '</dd></dl>';
    $go = '';
    if ($job['state'] === 'running') {
        $go = '<form method="post" class="adm-form" id="b2Restore"><input type="hidden" name="csrf" value="' . h($GLOBALS['A']['csrf']) . '"><input type="hidden" name="do" value="b2_restore_step">'
            . recovery_input(true, 'Recovery key, to go on')
            . (!empty($job['target']['needs_password']) ? input('Mailbox password', 'mbox_pw', ['type' => 'password', 'class' => 'adm-mono-input', 'attrs' => ['autocomplete' => 'new-password', 'required' => true]]) : '')
            . '<div class="adm-form-actions">' . button('Go on', ['icon' => 'play', 'attrs' => ['data-busy' => 'Working…']]) . '</div></form>'
            . '<div class="adm-run" role="status" aria-live="polite" hidden id="b2RestoreBox"><p id="b2RestoreText"></p></div>';
    }
    $close = form('b2_restore_cancel', '<div class="adm-form-actions">' . button($job['state'] === 'running' ? 'Stop this restore' : 'Close', ['tone' => 'ghost', 'icon' => 'x']
        + ($job['state'] === 'running' ? ['attrs' => ['data-confirm' => 'Stop the restore? The messages written so far stay.']] : [])) . '</div>', 'adm-form');

    return section('Restore', $job['state'] === 'running' ? 'Keep this page open while it runs. If it was closed, enter the recovery key again: it goes on where it stopped.' : '', $facts . $go . $close);
}

/* ---------------- part b: mail servers and mailboxes ---------------- */

function mailboxes_tab(array $c, array $A)
{
    synapse_mailroutes::sync_users();
    $servers = synapse_mailroutes::servers();
    if (isset($_GET['srv']) && ($s = synapse_mailroutes::server((int) $_GET['srv']))) {
        return [server_page($s, $A)];
    }
    if (isset($_GET['mb']) && ($mb = synapse_mailroutes::mailbox((int) $_GET['mb']))) {
        return [mailbox_page($mb, $servers)];
    }
    $rows = synapse_mailroutes::mailboxes();
    $by = ['R1' => 0, 'R2' => 0, 'R3' => 0, 'R4' => 0, '' => 0];
    $inc = 0;
    foreach ($rows as $r) {
        $by[$r['effective']]++;
        $inc += $r['included'];
    }
    $routes = [];
    foreach (['R1', 'R2', 'R3', 'R4'] as $k) {
        $by[$k] && $routes[] = $k . ' ' . $by[$k];
    }

    return [
        '<div class="adm-stats">' . stat('Mailboxes', (string) count($rows), 'signed in, or added here') . stat('Included', (string) $inc, 'backed up every day', $inc ? 'ok' : '')
            . stat('Without a route', (string) $by[''], $by[''] ? 'cannot be backed up yet' : 'every mailbox has one', $by[''] ? 'warn' : '')
            . stat('Routes in use', $routes ? implode(' · ', $routes) : 'none', 'R1 files · R2 master · R3 password · R4 signed in', 'mono') . '</div>',
        servers_section($servers, $A),
        mailbox_list($rows),
        add_mailbox_section(),
        optin_section($c),
    ];
}

function route_badge($route)
{
    if ($route === '') {
        return badge('warn', 'No route');
    }

    return badge($route === 'R4' ? 'info' : 'ok', $route) . ' <span class="adm-dim">' . h(synapse_mailroutes::ROUTES[$route]) . '</span>';
}

function servers_section(array $servers, array $A)
{
    $rows = '';
    foreach ($servers as $s) {
        $rows .= '<tr><td class="adm-span"><b>' . h($s['name']) . '</b></td><td class="adm-mono adm-span" data-label="IMAP server">' . h($s['host'] . ':' . $s['port']) . ' <span class="adm-dim">' . ($s['security'] === 'ssl' ? 'TLS' : 'STARTTLS') . '</span>'
            . ($s['private_ok'] ? ' ' . badge('info', 'Private') : '') . '</td>'
            . '<td data-label="Domains">' . ($s['domains'] !== '' ? h($s['domains']) : '<span class="adm-dim">every other domain</span>') . '</td>'
            . '<td data-label="Master login">' . ($s['master_mode'] !== '' ? badge('ok', 'Yes') . ' <span class="adm-mono">' . h($s['master_user']) . '</span>' : badge('off', 'No')) . '</td>'
            . '<td class="adm-actions adm-span"><a class="adm-btn ghost sm" href="' . h(self_url(['view' => 'mailbackup', 'tab' => 'mailboxes', 'srv' => $s['id']])) . '">' . icon('pencil') . '<span>Edit</span></a></td></tr>';
    }
    $table = $servers
        ? '<div class="adm-table-wrap"><table class="adm-table adm-cards"><thead><tr><th scope="col">Name</th><th scope="col">IMAP server</th><th scope="col">Domains</th><th scope="col">Master login</th><th scope="col" class="adm-actions">Actions</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
        : empty_state('server', 'No mail server yet', 'Add the IMAP server of your mailboxes. Mailboxes whose files are on this server (cPanel) need none.');
    $open = !empty($A['b2_srv_form']) && !isset($_GET['srv']);

    return section('Mail servers', 'Backups read each mailbox through the first route that fits: <b>R1</b> its files on this server (cPanel), <b>R2</b> a master login of its mail server, <b>R3</b> its password, <b>R4</b> while its user is signed in (up to 8 seconds added to one webmail refresh every 2 minutes). TLS is always used and the certificate is checked.',
        $table . '<details class="adm-more"' . ($open ? ' open' : '') . '><summary>Add a mail server</summary>' . server_form(($open ? $A['b2_srv_form'] : []) + ['security' => 'ssl', 'port' => '993', 'host' => default_imap_host()], 0) . '</details>');
}

/** The IMAP host users sign in to, as a starting point for the first server */
function default_imap_host()
{
    $h = (string) \rcube::get_instance()->config->get('imap_host');
    $u = parse_url(strpos($h, '://') !== false ? $h : 'tcp://' . $h);
    $host = strtolower((string) ($u['host'] ?? ''));

    return $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) ? '' : $host;
}

/** The fields of a mail server; $id 0 for a new one */
function server_form(array $v, $id)
{
    $v += ['name' => '', 'host' => '', 'security' => 'ssl', 'port' => '', 'domains' => '', 'private_ok' => 0, 'master_mode' => '', 'master_user' => '', 'test_mailbox' => ''];
    $mono = ['autocomplete' => 'off', 'spellcheck' => 'false'];

    return form('b2_server_save', '<input type="hidden" name="id" value="' . (int) $id . '"><div class="adm-grid2">'
        . input('Host', 'host', ['value' => $v['host'], 'class' => 'adm-mono-input', 'hint' => 'The name its certificate is for, for example mail.example.com.', 'attrs' => ['required' => true] + $mono])
        . input('Name', 'name', ['value' => $v['name'], 'hint' => 'Shown in the lists. Optional.', 'attrs' => ['maxlength' => 64]])
        . select('Security', 'security', ['ssl' => 'TLS (port 993)', 'starttls' => 'STARTTLS (port 143)'], $v['security'])
        . input('Port', 'port', ['value' => (string) $v['port'], 'type' => 'number', 'attrs' => ['min' => 1, 'max' => 65535]])
        . '</div>'
        . input('Domains', 'domains', ['value' => $v['domains'], 'class' => 'adm-mono-input', 'hint' => 'The mail domains on this server, separated by commas. Empty: every domain no other server lists.', 'attrs' => $mono])
        . checkbox('private_ok', 'Private or local address', (bool) $v['private_ok'], 'Allow it when this server is on your own network (10.x, 192.168.x or this machine). Off: only public addresses.')
        . '<div class="adm-grid2">'
        . select('Master login (R2)', 'master_mode', \synapse_mailroutes::MASTER_MODES, $v['master_mode'], 'Lets backups read every mailbox on this server without their passwords. Dovecot: a master user in a passdb with master=yes.')
        . input('Master user', 'master_user', ['value' => $v['master_user'], 'class' => 'adm-mono-input', 'attrs' => $mono])
        . input('Master password', 'master_password', ['type' => 'password', 'class' => 'adm-mono-input', 'hint' => $id ? 'Leave it empty to keep the saved one.' : 'Stored encrypted on this server and never shown again.', 'attrs' => ['autocomplete' => 'new-password']])
        . input('Test with mailbox', 'test_mailbox', ['value' => $v['test_mailbox'], 'class' => 'adm-mono-input', 'hint' => 'One mailbox on this server: the master login signs in to it once and reads INBOX.', 'attrs' => $mono])
        . '</div>' . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Test and save', ['icon' => 'plug', 'attrs' => ['data-busy' => 'Testing…']]) . '</div>'
        . '<p class="adm-hint">Without a master login the test checks TLS and the certificate. With one, it signs in to the test mailbox and opens INBOX read-only. Nothing is saved unless the test passes.</p>', 'adm-form');
}

function server_page(array $s, array $A)
{
    $back = '<p><a class="adm-link" href="' . h(self_url(['view' => 'mailbackup', 'tab' => 'mailboxes'])) . '">' . icon('arrow-left') . ' All mail servers and mailboxes</a></p>';
    $v = ($A['b2_srv_form'] ?? []) + $s;
    $delete = form('b2_server_delete', '<input type="hidden" name="id" value="' . $s['id'] . '">' . code_input('Authenticator code to remove it') . '<div class="adm-form-actions">'
        . button('Remove this server', ['tone' => 'danger', 'icon' => 'trash-2', 'attrs' => ['data-confirm' => 'Remove ' . $s['name'] . '? Mailboxes on it need another route.']]) . '</div>', 'adm-form');

    return section('Mail server ' . $s['name'], $back . 'Last test passed on ' . h(gmdate('M j, Y H:i', $s['tested_at'])) . ' UTC.',
        server_form($v, $s['id']) . '<details class="adm-more"><summary>Remove</summary><p class="adm-hint">The master login is deleted from this server. Backups already made stay in the bucket.</p>' . $delete . '</details>');
}

/** Why a mailbox is in the list, short; an address from a user's identity says so (review b-R1) */
function source_text(array $r)
{
    return ['admin' => 'added here', 'user' => 'signs in', 'identity' => 'from the user\'s identity (signs in as ' . $r['login'] . ')'][$r['source']] ?? '';
}

/** The last finished backup of a mailbox, or the last run's error */
function last_backup(array $mb)
{
    $r = json_decode((string) $mb['last_result'], true);
    $good = $mb['last_run'] ? h(gmdate('M j, Y H:i', $mb['last_run'])) . ' UTC' : 'not yet';
    if (is_array($r) && !empty($r['ok'])) {
        return $good . ' <small class="adm-dim">' . number_format((int) ($r['messages'] ?? 0)) . ' messages, ' . h(size((int) ($r['bytes'] ?? 0))) . '</small>';
    }

    return $good . (is_array($r) && !empty($r['text']) ? '<br>' . badge('fail', 'Last try failed') . ' <small>' . h($r['text']) . '</small>' : '');
}

function test_result($json)
{
    $t = json_decode((string) $json, true);

    return is_array($t) ? [(bool) ($t['ok'] ?? false), (string) ($t['text'] ?? '')] : [null, ''];
}

function mailbox_list(array $rows)
{
    if (!$rows) {
        return section('Mailboxes', '', empty_state('users', 'No mailboxes yet', 'Mailboxes appear here after their first sign-in to SynapseMail, or add one below.'));
    }
    $body = '';
    $tags = ['inc' => 0, 'exc' => 0, 'none' => 0];
    foreach ($rows as $r) {
        [$ok, $text] = test_result($r['test_result']);
        $tag = ($r['included'] ? 'inc' : 'exc') . ($r['effective'] === '' ? ' none' : '') . ($r['source'] === 'identity' ? ' identity' : '');
        $tags[$r['included'] ? 'inc' : 'exc']++;
        $tags['none'] += $r['effective'] === '' ? 1 : 0;
        $test = $ok === null ? '<span class="adm-dim">not tested</span>'
            : badge($ok ? 'ok' : 'fail', $ok ? 'Passed' : 'Failed') . ' <small class="adm-dim" title="' . h($text) . '">' . h(short_time(gmdate('Y-m-d H:i:s', $r['tested_at']) . ' +0000')) . '</small>';
        $body .= '<tr data-search="' . h($r['address']) . '" data-tags="' . $tag . '">'
            . '<td class="adm-span"><b class="adm-mono">' . h($r['address']) . '</b><small class="adm-dim"> ' . h(source_text($r)) . '</small></td>'
            . '<td class="adm-span" data-label="Route">' . route_badge($r['effective']) . ($r['effective'] === '' ? '<small class="adm-dim"> ' . h($r['why']) . '</small>' : '') . '</td>'
            . '<td data-label="Last test">' . $test . '</td>'
            . '<td class="adm-dim" data-label="Last backup">' . ($r['last_run'] ? h(short_time(gmdate('Y-m-d H:i:s', $r['last_run']) . ' +0000')) : 'not yet') . '</td>'
            . '<td data-label="Back up"><input type="hidden" form="b2Included" name="shown[]" value="' . $r['id'] . '"><input type="checkbox" form="b2Included" name="inc[]" value="' . $r['id'] . '" aria-label="Back up ' . h($r['address']) . '"' . ($r['included'] ? ' checked' : '') . '></td>'
            . '<td class="adm-actions"><div class="adm-acts">' . form('b2_mailbox_test', '<input type="hidden" name="id" value="' . $r['id'] . '">' . button('Test', ['tone' => 'ghost', 'size' => 'sm', 'icon' => 'plug', 'attrs' => ['data-busy' => 'Testing…']]), 'adm-inline')
            . '<a class="adm-btn ghost sm" href="' . h(self_url(['view' => 'mailbackup', 'tab' => 'mailboxes', 'mb' => $r['id']])) . '">' . icon('settings') . '<span>Manage</span></a></div></td></tr>';
    }
    $filters = '';
    foreach (['all' => ['All', count($rows)], 'inc' => ['Included', $tags['inc']], 'exc' => ['Excluded', $tags['exc']], 'none' => ['No route', $tags['none']]] as $k => [$label, $n]) {
        $filters .= '<button type="button" class="' . ($k === 'all' ? 'active' : '') . '" data-filter="' . $k . '" aria-pressed="' . ($k === 'all' ? 'true' : 'false') . '">' . h($label) . ' <b>' . (int) $n . '</b></button>';
    }
    $save = '<form method="post" id="b2Included" class="adm-form"><input type="hidden" name="csrf" value="' . h($GLOBALS['A']['csrf']) . '"><input type="hidden" name="do" value="b2_included">'
        . '<div class="adm-grid2">' . code_input('Authenticator code to save the ticks') . '<div class="adm-form-actions">' . button('Save included mailboxes', ['icon' => 'save']) . '</div></div></form>';

    return card('Mailboxes', '<div class="adm-toolbar"><label class="adm-search">' . icon('search') . '<input type="search" placeholder="Search mailboxes" data-table-search="b2Boxes" aria-label="Search mailboxes"></label>'
        . '<div class="adm-seg" role="group" aria-label="Filter" data-table-filter="b2Boxes">' . $filters . '</div></div>'
        . '<div class="adm-table-wrap"><table class="adm-table adm-cards" id="b2Boxes"><thead><tr><th scope="col">Mailbox</th><th scope="col">Route</th><th scope="col">Last test</th><th scope="col">Last backup</th><th scope="col">Back up</th><th scope="col" class="adm-actions">Actions</th></tr></thead><tbody>' . $body . '</tbody></table>'
        . '<p class="adm-noresult" hidden>No mailbox matches. <button type="button" class="adm-linkbtn" data-clear-filter="b2Boxes">Show all</button></p></div>'
        . '<p class="adm-hint">New mailboxes are included when their user first signs in. Untick a mailbox to stop backing it up; its backups in the bucket stay until retention deletes them. Other inboxes that users add are not backed up.</p>' . $save, ['icon' => 'users']);
}

function mailbox_page(array $mb, array $servers)
{
    $back = '<p><a class="adm-link" href="' . h(self_url(['view' => 'mailbackup', 'tab' => 'mailboxes'])) . '">' . icon('arrow-left') . ' All mail servers and mailboxes</a></p>';
    $r = synapse_mailroutes::route($mb, $servers);
    [$ok, $text] = test_result($mb['test_result']);
    $id = '<input type="hidden" name="id" value="' . $mb['id'] . '">';
    $pw = $mb['password'] === '' ? 'none' : ($mb['password_by'] === 'user' ? 'stored by its user' : 'stored by an admin');
    $facts = '<dl class="adm-dl"><dt>Route</dt><dd>' . route_badge($r['route']) . ($r['why'] !== '' ? '<br><small class="adm-dim">' . h($r['why']) . '</small>' : '') . '</dd>'
        . '<dt>Mail server</dt><dd>' . ($r['route'] === 'R1' ? 'files on this server' : ($r['server'] ? h($r['server']['name']) . ' <span class="adm-mono adm-dim">' . h($r['server']['host']) . '</span>' : '<span class="adm-dim">none for this domain</span>')) . '</dd>'
        . '<dt>Sign-in name</dt><dd class="adm-mono">' . h($mb['login']) . '</dd>'
        . '<dt>In the list because</dt><dd>' . ['admin' => 'an admin added it', 'user' => 'its user signed in',
            'identity' => 'its user signed in as ' . h($mb['login']) . '; the address is from the user\'s identity, which the user can change'][$mb['source']] . '</dd>'
        . '<dt>Password</dt><dd>' . h($pw) . '</dd>'
        . '<dt>Backed up</dt><dd>' . ($mb['included'] ? 'yes' : 'no, excluded') . '</dd>'
        . '<dt>Last backup</dt><dd>' . last_backup($mb) . '</dd>'
        . '<dt>Last test</dt><dd>' . ($ok === null ? 'never' : badge($ok ? 'ok' : 'fail', $ok ? 'Passed' : 'Failed') . ' ' . h(gmdate('M j, Y H:i', $mb['tested_at'])) . ' UTC<br><small>' . h($text) . '</small>') . '</dd></dl>';
    $test = form('b2_mailbox_test', $id . '<input type="hidden" name="stay" value="1"><div class="adm-form-actions">' . button('Test the route', ['icon' => 'plug', 'attrs' => ['data-busy' => 'Testing…']]) . '</div>', 'adm-form');
    $set = '<details class="adm-more"><summary>' . ($mb['password'] === '' ? 'Enter its password (R3)' : 'Change its password') . '</summary>'
        . '<p class="adm-hint">For a server without a master login. The password is tested with a sign-in, then stored encrypted on this server. An app password works too.</p>'
        . form('b2_mailbox_password', $id . input('Mailbox password', 'password', ['type' => 'password', 'class' => 'adm-mono-input', 'attrs' => ['required' => true, 'autocomplete' => 'new-password']])
            . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Test and store', ['icon' => 'key-round', 'attrs' => ['data-busy' => 'Testing…']]) . '</div>', 'adm-form') . '</details>';
    $forget = $mb['password'] !== '' ? form('b2_mailbox_forget', $id . '<div class="adm-form-actions">' . button('Delete the stored password', ['tone' => 'ghost', 'icon' => 'trash-2',
        'attrs' => ['data-confirm' => 'Delete the stored password of ' . $mb['address'] . '?']]) . '</div>', 'adm-form') : '';
    $remove = $mb['source'] === 'admin' ? '<details class="adm-more"><summary>Remove from the list</summary>'
        . form('b2_mailbox_remove', $id . code_input('Authenticator code to remove it') . '<div class="adm-form-actions">' . button('Remove', ['tone' => 'danger', 'icon' => 'trash-2']) . '</div>', 'adm-form') . '</details>' : '';

    return section($mb['address'], $back . 'How backups read this mailbox. The route is chosen automatically and can change when a server or password is added.',
        $facts . $test . $set . $forget . $remove);
}

function add_mailbox_section()
{
    return section('Add a mailbox', 'For a mailbox whose user does not sign in to SynapseMail. With a master login (R2) or its files on this server (R1), no password is needed.',
        form('b2_mailbox_add', '<div class="adm-grid2">' . input('Mailbox address', 'address', ['type' => 'email', 'class' => 'adm-mono-input', 'attrs' => ['required' => true, 'autocomplete' => 'off', 'spellcheck' => 'false']])
            . input('Sign-in name', 'login', ['class' => 'adm-mono-input', 'hint' => 'Empty: the address.', 'attrs' => ['autocomplete' => 'off', 'spellcheck' => 'false']])
            . input('Password (optional, R3)', 'password', ['type' => 'password', 'class' => 'adm-mono-input', 'hint' => 'Tested, then stored encrypted.', 'attrs' => ['autocomplete' => 'new-password']]) . '</div>'
            . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Add', ['icon' => 'plus']) . '</div>', 'adm-form'));
}

function optin_section(array $c)
{
    return section('Users\' own passwords', 'When no other route reads a mailbox, its user can choose "Include my mailbox in backups" in Settings. Their password is then stored encrypted on this server, so backups run while they are signed out. Turning this off deletes every password users stored.',
        form('b2_optin', checkbox('user_optin', 'Let users include their mailbox with their password', (bool) $c['user_optin'], 'Off by default. Users can turn it off again at any time.')
            . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Save', ['icon' => 'save']) . '</div>', 'adm-form'));
}

function status_strip(array $c)
{
    $writer = $c['mode'] === 'writer';

    return '<div class="adm-stats">'
        . stat('Backups', $writer ? ($c['enabled'] ? 'On' : 'Off') : 'Restore only', $writer ? ($c['enabled'] ? 'daily at ' . $c['schedule'] : 'turn them on below') : 'another install writes them', $writer && $c['enabled'] ? 'ok' : '')
        . stat('Recovery key', $c['fingerprint'], $c['old_key'] ? 'an older key' : 'fingerprint', 'mono')
        . stat('Key confirmed', $c['confirmed'] ? gmdate('M j, Y', $c['confirmed']) : 'never', $c['tested'] ? 'last checked ' . gmdate('M j, Y', $c['tested']) : '')
        . stat('Bucket', $c['bucket_name'], $c['path'] . '/', 'mono')
        . '</div>';
}

/** The new key, shown once, with the kit to download, copy or print */
function kit_section(array $kit)
{
    $file = 'SynapseMail-Recovery-Kit-' . $kit['fingerprint'] . '.txt';

    return section('Save your recovery kit', '<b>Shown only now.</b> Download the kit and keep it in a password manager, and print a copy for a safe place. Do not keep it on this server or in the bucket. Without it, nobody can restore these backups, not even SynapseCyber.',
        '<div class="adm-secret big words"><code>' . h($kit['key']) . '</code>' . button('Copy key', ['tone' => 'ghost', 'size' => 'sm', 'type' => 'button', 'icon' => 'copy', 'attrs' => ['data-copy' => $kit['key']]]) . '</div>'
        . '<p class="adm-hint">Fingerprint <code>' . h($kit['fingerprint']) . '</code>: the admin panel shows it too, so you can tell which kit belongs to which backups.</p>'
        . '<pre class="adm-kit" id="b2Kit" tabindex="0" aria-label="Recovery kit">' . h($kit['kit']) . '</pre>'
        . '<div class="adm-form-actions">' . button('Download kit', ['icon' => 'file-down', 'type' => 'button', 'attrs' => ['data-download' => 'b2Kit', 'data-filename' => $file]])
        . button('Print kit', ['tone' => 'ghost', 'icon' => 'printer', 'type' => 'button', 'attrs' => ['data-print' => 'b2Kit']]) . '</div>');
}

function confirm_section(array $c, $kit_shown)
{
    $help = $kit_shown
        ? 'Paste the key from where you saved it, or pick the kit file you downloaded. This proves that your copy is right. Backups start only after this.'
        : 'A new recovery key (fingerprint <code>' . h($c['pending_fingerprint']) . '</code>) waits for confirmation. It was shown once. If you saved it, confirm it here; if not, make a new one.';
    $body = form('b2_key_confirm', recovery_input(true, 'Recovery key from your kit') . '<div class="adm-form-actions">' . button('Confirm', ['icon' => 'circle-check']) . '</div>', 'adm-form');
    if (!$kit_shown) {
        $body .= '<div class="adm-form-actions">'
            . form('b2_key_create', code_input('Authenticator code for a new key') . '<div class="adm-form-actions">' . button('Make a new key', ['tone' => 'ghost', 'icon' => 'key-round']) . '</div>', 'adm-form')
            . '</div>';
    }
    if ($c['mode'] === 'writer') {
        $body .= form('b2_key_cancel', '<div class="adm-form-actions">' . button('Keep the current key', ['tone' => 'ghost', 'icon' => 'x']) . '</div>', 'adm-form');
    }

    return section('Confirm the recovery key', $help, $body);
}

/** A field for a recovery key, with a picker that reads it from a kit file in the browser */
function recovery_input($required, $label = 'Recovery key')
{
    return '<label class="adm-field"><span>' . h($label) . '</span><input class="adm-input adm-mono-input" name="recovery" type="text" autocomplete="off" spellcheck="false" autocapitalize="characters"'
        . ($required ? ' required' : '') . ' placeholder="XXXX XXXX XXXX …" data-kit-target="key"></label>'
        . kit_picker('Or pick the kit file');
}

/** Reads a recovery kit in the browser and fills the fields of its form (the file is not sent) */
function kit_picker($label)
{
    return '<label class="adm-field adm-kit-pick"><span>' . h($label) . '</span><input class="adm-input adm-file" type="file" accept=".txt,text/plain" data-kit-fill>'
        . '<small>The file is read in your browser; it is not uploaded.</small></label>';
}

function connect_section(array $c, array $A)
{
    $v = ($A['b2_form'] ?? []) + $c;

    return section('Connect to Backblaze B2',
        'In your Backblaze account, create a <b>private</b> bucket and an application key for it: <b>this bucket only</b>, file name prefix <code>' . h($v['path'] !== '' ? $v['path'] : 'synapsemail') . '/</code>, access <b>Read and Write</b>. Do not use the master application key.',
        connect_form($v, false));
}

/** The connection fields; $again: a connection exists (the saved key may stay, no recovery key field) */
function connect_form(array $v, $again)
{
    $mono = static function ($target = null) {
        return ['required' => true, 'autocomplete' => 'off', 'spellcheck' => 'false'] + ($target ? ['data-kit-target' => $target] : []);
    };
    $fields = input('Bucket name', 'bucket_name', ['value' => $v['bucket_name'], 'class' => 'adm-mono-input', 'attrs' => $mono('bucket_name')])
        . input('Bucket ID', 'bucket_id', ['value' => $v['bucket_id'], 'class' => 'adm-mono-input', 'attrs' => $mono('bucket_id')])
        . input('Path', 'path', ['value' => $v['path'], 'class' => 'adm-mono-input', 'hint' => 'A folder in the bucket, for example synapsemail. No "/" at the start or the end.', 'attrs' => $mono('path')])
        . input('Application key ID', 'key_id', ['value' => $v['key_id'], 'class' => 'adm-mono-input', 'attrs' => $mono()])
        . input('Application key', 'app_key', ['type' => 'password', 'class' => 'adm-mono-input', 'hint' => $again ? 'Leave it empty to keep the saved key.' : 'Stored encrypted on this server and never shown again.',
            'attrs' => ['autocomplete' => 'new-password', 'spellcheck' => 'false'] + ($again ? [] : ['required' => true])]);
    $recovery = $again ? '' : '<label class="adm-field"><span>Recovery key (only for backups that already exist at this path)</span>'
        . '<input class="adm-input adm-mono-input" name="recovery" type="text" autocomplete="off" spellcheck="false" placeholder="Leave empty to start new backups" data-kit-target="key"></label>';

    return form('b2_connect', ($again ? '' : kit_picker('Moving to a new server? Fill everything from your recovery kit')) . '<div class="adm-grid2">' . $fields . '</div>' . $recovery
        . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Test and connect', ['icon' => 'plug', 'attrs' => ['data-busy' => 'Testing…']]) . '</div>'
        . '<p class="adm-hint">The test signs in, checks the key\'s rights, lists the path, then writes, reads and deletes a tiny test file. Nothing is saved unless every step passes.</p>', 'adm-form');
}

function connection_section(array $c, array $A)
{
    $facts = '<dl class="adm-dl"><dt>Bucket name</dt><dd><code>' . h($c['bucket_name']) . '</code></dd><dt>Bucket ID</dt><dd><code>' . h($c['bucket_id']) . '</code></dd>'
        . '<dt>Path</dt><dd><code>' . h($c['path']) . '/</code></dd><dt>Application key ID</dt><dd><code>' . h($c['key_id']) . '</code></dd>'
        . '<dt>Last test</dt><dd>' . ($c['connected'] ? h(gmdate('M j, Y H:i', $c['connected'])) . ' UTC' : '?') . '</dd></dl>';
    $locked = in_array($c['mode'], ['writer', 'reader'], true);
    // in use: only the application key can change; before that, any field (another path, a new key)
    $change = $locked
        ? form('b2_connect', '<input type="hidden" name="bucket_name" value="' . h($c['bucket_name']) . '"><input type="hidden" name="bucket_id" value="' . h($c['bucket_id']) . '">'
            . '<input type="hidden" name="path" value="' . h($c['path']) . '">'
            . '<div class="adm-grid2">' . input('Application key ID', 'key_id', ['value' => $c['key_id'], 'class' => 'adm-mono-input', 'attrs' => ['required' => true, 'autocomplete' => 'off', 'spellcheck' => 'false']])
            . input('Application key', 'app_key', ['type' => 'password', 'class' => 'adm-mono-input', 'hint' => 'Leave it empty to keep the saved key.', 'attrs' => ['autocomplete' => 'new-password']]) . '</div>'
            . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Test and save', ['tone' => 'ghost', 'icon' => 'plug', 'attrs' => ['data-busy' => 'Testing…']]) . '</div>', 'adm-form')
        : connect_form(($A['b2_form'] ?? []) + $c, true);
    $disconnect = form('b2_disconnect', code_input('Authenticator code to disconnect') . '<div class="adm-form-actions">'
        . button('Disconnect', ['tone' => 'danger', 'icon' => 'unplug', 'attrs' => ['data-confirm' => 'Disconnect mailbox backups? This server forgets the connection and the keys. The backups in the bucket stay, and the recovery kit still opens them.']]) . '</div>', 'adm-form');

    return section('Connection', $locked ? 'To use another bucket or path, disconnect first. The backups in the bucket are not touched.' : '',
        $facts . '<details class="adm-more"' . (!empty($A['b2_form']) ? ' open' : '') . '><summary>' . ($locked ? 'Change the application key' : 'Change the connection') . '</summary>' . $change . '</details>'
        . '<details class="adm-more"><summary>Disconnect</summary><p class="adm-hint">The backups in the bucket are not touched, and your recovery kit still opens them.</p>' . $disconnect . '</details>');
}

function options_section(array $c)
{
    return section('Backup settings', 'Each mailbox is backed up once a day, as a full copy. Once a day, after the backups, the copies older than the retention are deleted; the newest good copy of each mailbox always stays. Backups run from the scheduled tasks (cron).',
        form('b2_options', checkbox('enabled', 'Back up every day', $c['enabled'], 'Off: nothing is uploaded; the existing backups stay.')
            . '<div class="adm-grid2">'
            . input('Daily start (server time)', 'schedule', ['value' => $c['schedule'], 'type' => 'time', 'attrs' => ['required' => true]])
            . input('Keep backups for (days)', 'retention', ['value' => (string) $c['retention'], 'type' => 'number', 'hint' => 'The newest good backup of each mailbox is always kept. A change takes effect at the next run.', 'attrs' => ['required' => true, 'min' => 1, 'max' => 3650]])
            . select('Folder names in the bucket', 'names', ['address' => 'Mailbox address (easy to find)', 'hashed' => 'Keyed hash (the bucket does not show addresses)'], $c['names'],
                'Backblaze and anyone with bucket access see folder names. The content is always encrypted.')
            . input('Request timeout (seconds)', 'timeout', ['value' => (string) $c['timeout'], 'type' => 'number', 'attrs' => ['required' => true, 'min' => 30, 'max' => 600]])
            . input('Time per cron run (minutes)', 'budget', ['value' => (string) $c['budget'], 'type' => 'number', 'hint' => 'How long one scheduled run may spend on backups. Lower it if your host stops long cron jobs.', 'attrs' => ['required' => true, 'min' => 1, 'max' => 14]])
            . '</div>' . cost_hint($c) . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Save', ['icon' => 'save']) . '</div>', 'adm-form'));
}

/** What the bucket will hold and roughly cost: each day is a full copy, so about one day's size times the days kept */
function cost_hint(array $c)
{
    $d = synapse_backupengine::day_bytes();
    $price = static function ($bytes) {
        $usd = $bytes / 1e12 * B2_PRICE_TB;

        return $usd < 0.01 ? 'less than $0.01' : 'roughly $' . number_format($usd, $usd < 10 ? 2 : 0);
    };
    if ($d === null) {
        $text = 'Each day is a full copy, so the bucket holds about your total mailbox size times the days kept: 30 days of 10 GB of mail is 300 GB, about $2 a month.';
    } else {
        $total = $d['bytes'] * (int) $c['retention'];
        $text = 'Each day is a full copy. Your mail on ' . $d['day'] . ' was ' . size($d['bytes']) . ', so ' . (int) $c['retention'] . ' days hold about ' . size($total)
            . ', ' . $price($total) . ' a month.';
    }

    return '<p class="adm-hint">' . h($text) . ' At $' . B2_PRICE_TB . ' per TB per month (December 2026; downloads free up to three times what you store). '
        . 'Check Backblaze\'s pricing page for current prices. <a class="adm-link" href="' . h(B2_GUIDE) . '" target="_blank" rel="noopener">Mailbox backup guide</a></p>';
}

function reader_section(array $c)
{
    if ($c['old_key']) {
        return section('Restore only, with an older recovery key', 'This key opens the backups made before it was replaced. Newer backups need the current kit. To write backups from this install, disconnect, then connect with the current kit.', '');
    }

    return section('Restore only', 'This install can restore these backups. Another install writes them. When this install should write them instead (after a move to a new server), take over: the other install stops at its next run.',
        form('b2_takeover', code_input('Your authenticator code') . '<div class="adm-form-actions">'
            . button('Take over the backups', ['icon' => 'arrow-right-left', 'attrs' => ['data-confirm' => 'Write the backups from this install from now on? The other install stops writing at its next run.']]) . '</div>', 'adm-form'));
}

function key_section(array $c)
{
    $check = form('b2_key_check', recovery_input(true, 'Check a recovery key') . '<div class="adm-form-actions">' . button('Check', ['tone' => 'ghost', 'icon' => 'shield-check']) . '</div>', 'adm-form');
    $replace = $c['mode'] === 'writer' && $c['pending_fingerprint'] === ''
        ? '<details class="adm-more"><summary>Replace the recovery key</summary><p class="adm-hint">For a key that may have leaked, or a kit you lost while this server still runs. New backups use the new key at once; keep the old kit until the backups made with it are deleted by retention.</p>'
            . form('b2_key_create', code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Make a new recovery key', ['tone' => 'ghost', 'icon' => 'key-round',
                'attrs' => ['data-confirm' => 'Make a new recovery key? Backups made from now on need the new kit.']]) . '</div>', 'adm-form') . '</details>'
        : '';

    return section('Recovery key', 'Check your saved kit now and then, so you know it works before you need it. The key is checked here and not stored.',
        '<dl class="adm-dl"><dt>Fingerprint</dt><dd><code>' . h($c['fingerprint']) . '</code></dd><dt>Confirmed</dt><dd>' . ($c['confirmed'] ? h(gmdate('M j, Y', $c['confirmed'])) : 'never') . '</dd>'
        . '<dt>Last checked</dt><dd>' . ($c['tested'] ? h(gmdate('M j, Y', $c['tested'])) : 'never') . '</dd></dl>' . $check . $replace);
}
