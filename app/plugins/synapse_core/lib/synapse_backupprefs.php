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
 * Mailbox backups on the user's side (CE-015 part b): the "Include my mailbox in backups" switch in Settings › Server
 * Settings (route R3, off by default and offered only when the admin allows it and no other route reads the
 * mailbox), and after each sign-in the mailbox joins the backup list. The backup code is loaded only when mailbox
 * backups are connected, so other requests stay as they were.
 */
class synapse_backupprefs
{
    /** Mailbox backups are connected on this install (without loading their code) */
    private static function connected()
    {
        $c = json_decode((string) synapse_core::setting('b2'), true);

        return is_array($c) && in_array($c['mode'] ?? '', ['writer', 'reader'], true);
    }

    private static function load()
    {
        require_once __DIR__ . '/synapse_mailroutes.php';
    }

    /**
     * The address of the signed-in mailbox, as the backup list names it: the sign-in name when it is an address, else
     * the identity. Every change goes through synapse_mailroutes::owns(), so an identity address never reaches a row
     * of someone else (review b-R1).
     */
    private static function address(rcmail $rcmail)
    {
        self::load();

        return synapse_mailroutes::user_address($rcmail->get_user_name(), $rcmail->get_user_email())[0] ?? null;
    }

    /** Hook preferences_list */
    public static function preferences_list($args)
    {
        if (($args['section'] ?? '') !== 'server' || !self::connected()) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        if (($address = self::address($rcmail)) === null) {
            return $args;
        }
        $st = synapse_mailroutes::user_state($address, $rcmail->user->ID, $rcmail->get_user_name());
        if (!$st['offer'] && !$st['on'] && !$st['admin']) {
            return $args;
        }
        $t = static function ($k) use ($rcmail) { return rcube::Q($rcmail->gettext('synapse_core.' . $k)); };
        $option = $st['admin']
            ? ['title' => $t('backup_label'), 'content' => html::p(['class' => 'hint'], $t('backup_admin'))]
            : ['title' => html::label('rcmfd_synapse_backup', $t('backup_label')) . html::p(['class' => 'hint', 'id' => 'rcmfd_synapse_backup_hint'], $t('backup_hint')),
                'content' => (new html_checkbox(['name' => '_synapse_backup', 'id' => 'rcmfd_synapse_backup', 'value' => '1', 'aria-describedby' => 'rcmfd_synapse_backup_hint']))->show($st['on'] ? '1' : '')
                    . html::tag('input', ['type' => 'hidden', 'name' => '_synapse_backup_shown', 'value' => '1'])];
        $args['blocks']['synapse_backup'] = ['name' => $t('backup_title'), 'options' => ['synapse_backup' => $option]];

        return $args;
    }

    /**
     * Hook preferences_save: only when the switch was on the page. Turning it on signs in once with this session's
     * password before storing it; when that fails nothing is stored and the save reports why.
     */
    public static function preferences_save($args)
    {
        if (($args['section'] ?? '') !== 'server' || empty($_POST['_synapse_backup_shown']) || !self::connected()) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        if (($address = self::address($rcmail)) === null) {
            return $args;
        }
        $on = !empty($_POST['_synapse_backup']);
        $st = synapse_mailroutes::user_state($address, $rcmail->user->ID, $rcmail->get_user_name());
        if ($on === $st['on'] || $st['admin']) {
            return $args;
        }
        $r = synapse_mailroutes::user_optin($rcmail->user->ID, $address, $rcmail->get_user_name(), (string) $rcmail->get_user_password(), $on);
        synapse_core::security_log(($on ? 'included' : 'removed') . ' the mailbox password of ' . $address . ' for backups' . ($r['ok'] ? '' : ' (failed: ' . $r['text'] . ')'));
        if (!$r['ok']) {
            $args['abort'] = true;
            $args['result'] = false;
            $args['message'] = 'synapse_core.backup_failed';
        }

        return $args;
    }

    /** Hook login_after: the mailbox joins the list; a password the user stored follows a password changed elsewhere */
    public static function login_after($args)
    {
        if (self::connected()) {
            try {
                $rcmail = rcmail::get_instance();
                if (($address = self::address($rcmail)) !== null) {
                    synapse_mailroutes::user_signed_in($rcmail->user->ID, $address, $rcmail->get_user_name(), (string) $rcmail->get_user_password());
                }
            } catch (Throwable $e) {
                rcube::raise_error($e, true, false); // a backup list problem never stops a sign-in
            }
        }

        return $args;
    }

    /**
     * Hook refresh (the webmail's periodic request): an R4 mailbox (no stored password, no master login) is backed up in
     * short steps while its user is signed in, with the session's own connection. At most one step every two minutes,
     * only while backups are on, and never while another inbox is open.
     */
    public static function refresh($args)
    {
        $c = json_decode((string) synapse_core::setting('b2'), true);
        $rcmail = rcmail::get_instance();
        if (!is_array($c) || ($c['mode'] ?? '') !== 'writer' || empty($c['enabled']) || empty($rcmail->user->ID)
            || time() - (int) ($_SESSION['synapse_b2_step'] ?? 0) < 120 || (class_exists('synapse_inbox', false) && synapse_inbox::active())) {
            return $args;
        }
        $_SESSION['synapse_b2_step'] = time();
        try {
            require_once __DIR__ . '/synapse_backupengine.php';
            $storage = $rcmail->get_storage();
            if (synapse_backupkey::available() && $storage instanceof rcube_imap && $storage->check_connection()) {
                synapse_backupengine::session_step($rcmail->user->ID, $storage->conn);
            }
        } catch (Throwable $e) {
            rcube::raise_error($e, true, false); // a backup problem never disturbs the webmail
        }

        return $args;
    }

    /** Hook password_change: a password the user stored for backups becomes the new one */
    public static function password_change($args)
    {
        if (self::connected() && isset($args['new_pass'])) {
            try {
                $rcmail = rcmail::get_instance();
                if (($address = self::address($rcmail)) !== null) {
                    synapse_mailroutes::user_signed_in($rcmail->user->ID, $address, $rcmail->get_user_name(), (string) $args['new_pass']);
                }
            } catch (Throwable $e) {
                rcube::raise_error($e, true, false);
            }
        }

        return $args;
    }
}
