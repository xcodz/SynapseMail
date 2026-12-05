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

use synapse_backupkey;
use synapse_core;
use synapse_mailbackup;

require_once INSTALL_PATH . 'plugins/synapse_core/lib/synapse_mailbackup.php';

function mailbackup_action($RC, $db, $admins, array &$A, $do)
{
    $stepup = ['b2_connect', 'b2_adopt', 'b2_key_create', 'b2_options', 'b2_takeover', 'b2_disconnect'];
    if (!synapse_backupkey::available()) {
        flash('fail', 'Mailbox backups need the PHP sodium extension on this server.');
        back('mailbackup');
    }
    if (in_array($do, $stepup, true) && ($err = admin_stepup($RC, $db, $admins, $A['id'])) !== true) {
        flash('fail', $err);
        if ($do === 'b2_connect') {
            $A['b2_form'] = array_intersect_key($_POST, array_flip(['bucket_name', 'bucket_id', 'key_id', 'path']));
        }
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
    }
    back('mailbackup');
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
                . '<li>With the kit and access to your Backblaze account you can restore, also on a <b>new server</b> if this one is lost.</li></ul>');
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
            $out[] = status_strip($c);
            if ($c['mode'] === 'reader') {
                $out[] = reader_section($c);
            } else {
                $out[] = options_section($c);
            }
            $out[] = key_section($c);
            $out[] = connection_section($c, $A);
    }

    return '<div class="adm-sections">' . implode('', array_filter($out)) . '</div>';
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
    return section('Backup settings', 'Each mailbox is backed up once a day, as a full copy, and the copies older than the retention are deleted after each run. Backups run from the scheduled tasks (cron).',
        form('b2_options', checkbox('enabled', 'Back up every day', $c['enabled'], 'Off: nothing is uploaded; the existing backups stay.')
            . '<div class="adm-grid2">'
            . input('Daily start (server time)', 'schedule', ['value' => $c['schedule'], 'type' => 'time', 'attrs' => ['required' => true]])
            . input('Keep backups for (days)', 'retention', ['value' => (string) $c['retention'], 'type' => 'number', 'hint' => 'The newest good backup of each mailbox is always kept.', 'attrs' => ['required' => true, 'min' => 1, 'max' => 3650]])
            . select('Folder names in the bucket', 'names', ['address' => 'Mailbox address (easy to find)', 'hashed' => 'Keyed hash (the bucket does not show addresses)'], $c['names'],
                'Backblaze and anyone with bucket access see folder names. The content is always encrypted.')
            . input('Request timeout (seconds)', 'timeout', ['value' => (string) $c['timeout'], 'type' => 'number', 'attrs' => ['required' => true, 'min' => 30, 'max' => 600]])
            . input('Time per cron run (minutes)', 'budget', ['value' => (string) $c['budget'], 'type' => 'number', 'hint' => 'How long one scheduled run may spend on backups. Lower it if your host stops long cron jobs.', 'attrs' => ['required' => true, 'min' => 1, 'max' => 14]])
            . '</div>' . code_input('Your authenticator code') . '<div class="adm-form-actions">' . button('Save', ['icon' => 'save']) . '</div>', 'adm-form'));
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
