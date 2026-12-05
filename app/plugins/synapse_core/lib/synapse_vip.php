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
 * VIP senders (CE-006): a short list of addresses per user, in its own table (synapse_vip, schema 6). The search
 * operator is:vip (synapse_search) matches mail from any of them, in every inbox; the VIP view under the folders runs
 * it across all folders. The list is edited in Settings > Mailbox View (one address per line) and with the crown
 * button beside the sender of an open message.
 */
class synapse_vip
{
    /** most VIP addresses per user (the search sends one FROM test per address) */
    public const MAX = 200;

    /** @var array|null addresses for the self test, in place of the database */
    public static $test_list = null;

    private static function db()
    {
        static $ready = false;
        $db = rcube::get_instance()->get_dbh();
        if (!$ready) {
            synapse_schema::table($db, 'synapse_vip'); // once per request, as synapse_inbox does (review M-R5)
            $ready = true;
        }

        return $db;
    }

    /** A valid address, lower case (the domain in its ASCII form), or null */
    public static function clean($email)
    {
        $email = strtolower(trim((string) $email, " \t\r\n<>"));
        if ($email === '' || strlen($email) > 254 || !preg_match('/^[^@\s]+@[^@\s]+$/', $email)) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);
        $email = $local . '@' . rcube_utils::idn_to_ascii($domain);

        // Roundcube's own address check in the app; PHP's where Roundcube is not loaded (the self test)
        $ok = class_exists('rcube', false) ? rcube_utils::check_email($email, false) : filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

        return $ok ? $email : null;
    }

    /** The user's VIP addresses, sorted */
    public static function emails($user_id)
    {
        if (self::$test_list !== null) {
            return self::$test_list;
        }
        $db = self::db();
        $res = $db->query('SELECT `email` FROM ' . $db->table_name('synapse_vip', true) . ' WHERE `user_id` = ? ORDER BY `email`', (int) $user_id);
        $out = [];
        while ($res && ($row = $db->fetch_assoc($res))) {
            $out[] = $row['email'];
        }

        return $out;
    }

    /** Adds or removes one address; false when the address is not valid or the list is full */
    public static function set($user_id, $email, $on)
    {
        if (!($email = self::clean($email))) {
            return false;
        }
        $db = self::db();
        $t = $db->table_name('synapse_vip', true);
        if (!$on) {
            $db->query("DELETE FROM {$t} WHERE `user_id` = ? AND `email` = ?", (int) $user_id, $email);

            return true;
        }
        $list = self::emails($user_id);
        if (in_array($email, $list, true)) {
            return true;
        }
        if (count($list) >= self::MAX) {
            return false;
        }
        $db->query("INSERT INTO {$t} (`user_id`, `email`, `created_at`) VALUES (?, ?, ?)", (int) $user_id, $email, time());

        return true;
    }

    /** Replaces the list with the valid addresses of $lines (at most MAX); returns [saved list, refused lines] */
    public static function replace($user_id, array $lines)
    {
        $want = [];
        $bad = [];
        $over = 0;
        foreach ($lines as $line) {
            if (trim((string) $line) === '') {
                continue;
            }
            $e = self::clean($line);
            if ($e === null) {
                $bad[] = trim((string) $line);
            } elseif (isset($want[$e]) || count($want) < self::MAX) {
                $want[$e] = true;
            } else {
                $over++; // a valid address past MAX: the list is full, not "not valid" (review M-R8)
            }
        }
        $now = self::emails($user_id);
        foreach (array_diff($now, array_keys($want)) as $e) {
            self::set($user_id, $e, false);
        }
        foreach (array_diff(array_keys($want), $now) as $e) {
            self::set($user_id, $e, true);
        }

        return [self::emails($user_id), $bad, $over];
    }

    /**
     * IMAP criteria for is:vip: one bracketed OR chain of FROM tests, each value escaped by Roundcube. No VIP at all
     * matches nothing (NOT ALL), never every message. IMAP FROM is a substring test (RFC 3501), so ann@x.com also
     * matches joann@x.com; servers have no exact-address search. Measured cost: 200 addresses add next to nothing;
     * the time of the VIP view is the folder round trips of in:all (CE-006 report).
     */
    public static function criteria(array $emails)
    {
        $emails = array_values(array_filter(array_map([self::class, 'clean'], $emails)));
        if (!$emails) {
            return 'NOT ALL';
        }
        $chain = 'FROM ' . rcube_imap_generic::escape(array_pop($emails));
        while ($emails) {
            $chain = 'OR FROM ' . rcube_imap_generic::escape(array_pop($emails)) . ' ' . $chain;
        }

        return '(' . $chain . ')';
    }

    /** Hook preferences_list: the VIP box in Settings > Mailbox View */
    public static function preferences_list($args)
    {
        if (($args['section'] ?? '') !== 'mailbox' || !($user = rcmail::get_instance()->user) || !$user->ID) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        $list = self::emails($user->ID);
        $field = new html_textarea(['name' => '_synapse_vip', 'id' => 'rcmfd_synapse_vip', 'rows' => 6, 'cols' => 40, 'spellcheck' => 'false',
            'autocomplete' => 'off', 'aria-describedby' => 'rcmfd_synapse_vip_hint']);
        $args['blocks']['synapse_vip'] = [
            'name' => rcube::Q($rcmail->gettext('synapse_core.vip_title')),
            'options' => ['synapse_vip' => [
                'title' => html::label('rcmfd_synapse_vip', rcube::Q($rcmail->gettext('synapse_core.vip_label'))),
                'content' => $field->show(implode("\n", $list))
                    . html::p(['class' => 'hint', 'id' => 'rcmfd_synapse_vip_hint'], rcube::Q($rcmail->gettext(['name' => 'synapse_core.vip_hint', 'vars' => ['max' => self::MAX]]))),
            ]],
        ];

        return $args;
    }

    /** Hook preferences_save: the VIP box is saved to its table (not to the preferences) */
    public static function preferences_save($args)
    {
        if (($args['section'] ?? '') !== 'mailbox' || !isset($_POST['_synapse_vip']) || !($user = rcmail::get_instance()->user) || !$user->ID) {
            return $args;
        }
        $lines = preg_split('/[\r\n,;]+/', (string) rcube_utils::get_input_string('_synapse_vip', rcube_utils::INPUT_POST));
        [, $bad, $over] = self::replace($user->ID, $lines);
        if ($bad || $over) {
            $rcmail = rcmail::get_instance();
            // core shows the message as HTML: the refused text is escaped (review M-R2)
            $text = $bad ? $rcmail->gettext(['name' => 'synapse_core.vip_refused', 'vars' => ['list' => rcube::Q(implode(', ', array_slice($bad, 0, 5)))]]) : '';
            $text .= $over ? ($text !== '' ? ' ' : '') . $rcmail->gettext(['name' => 'synapse_core.vip_full', 'vars' => ['max' => self::MAX]]) : '';
            $rcmail->output->show_message($text, 'warning');
        }

        return $args;
    }

    /** POST plugin.synapse-vip (_email, _on=1|0): the crown beside the sender of an open message */
    public static function action_set()
    {
        $rcmail = rcmail::get_instance();
        $plugin = $rcmail->plugins->get_plugin('synapse_core');
        $plugin->require_post();
        $on = !empty($_POST['_on']);
        $ok = self::set($rcmail->user->ID, (string) rcube_utils::get_input_string('_email', rcube_utils::INPUT_POST), $on);
        $list = self::emails($rcmail->user->ID);
        $plugin->json(['ok' => $ok, 'list' => $list, 'full' => !$ok && $on && count($list) >= self::MAX]);
    }

    /** The mail pages get the list (the crown shows its state from it) */
    public static function page_env()
    {
        $rcmail = rcmail::get_instance();
        if ($rcmail->task === 'mail' && $rcmail->user && $rcmail->user->ID && !empty($rcmail->output) && $rcmail->output->type === 'html') {
            $rcmail->output->set_env('synapse_vip', self::emails($rcmail->user->ID));
        }
    }
}
