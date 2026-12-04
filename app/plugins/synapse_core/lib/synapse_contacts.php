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
 * Automatic contacts (CE-014). Roundcube already saves every recipient of a sent message (To, Cc, Bcc; new mail,
 * replies and forwards) to the "Collected recipients" address book, which autocomplete searches. This adds:
 *
 * - a plain on/off switch in Settings > Preferences > Contacts, the user's pref `synapse_collect` (default on). Off
 *   only stops new saving: the book and its suggestions stay. (Roundcube's own off, `collected_recipients` = '',
 *   also hides the book and its suggestions.) The switch takes the place of Roundcube's list of books while the
 *   recipients go to "Collected recipients"; a user who picked another book keeps Roundcube's list. An admin who
 *   locks either pref (`dont_override`) sees the switch, not changeable;
 * - when Roundcube collects after a send: the user's own addresses (identities, which include the other inboxes and
 *   Send As addresses, and the sign-in address) are not saved, and an address already in any writable address book
 *   is not saved again (Roundcube checks only the default book).
 *
 * The collection check is told apart by its type: rcmail_sendmail::collect_recipients() asks contact_exists() with
 * TYPE_DEFAULT | TYPE_RECIPIENT, and only after a message went out (hook message_sent). The other callers (remote
 * images, read receipts, "add contact") use other types and are left as they are: an own address must never make a
 * received message trusted.
 */
class synapse_contacts
{
    /** the type rcmail_sendmail::collect_recipients() passes to contact_exists() */
    public const COLLECT_TYPE = 5; // rcube_addressbook::TYPE_DEFAULT | rcube_addressbook::TYPE_RECIPIENT

    /** set by the message_sent hook: this request delivered a message, so Roundcube collects its recipients next */
    private static $sent = false;

    /** Hook message_sent */
    public static function message_sent($args)
    {
        self::$sent = true;

        return $args;
    }

    /** An address for comparing: trimmed, lower case, the domain in its ASCII form */
    public static function norm($email)
    {
        $email = strtolower(trim((string) $email, " \t\r\n<>"));
        if (!strpos($email, '@')) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);

        return $local . '@' . strtolower((string) rcube_utils::idn_to_ascii($domain));
    }

    /**
     * The collection decision, without Roundcube: the hook arguments changed for a collection check, or unchanged.
     * Switched off or an own address: "exists" (abort with result true), so nothing is saved; otherwise every
     * writable book is searched too.
     */
    public static function check(array $args, $collecting, $enabled, array $own, array $writable)
    {
        if (!$collecting || (int) ($args['type'] ?? -1) !== self::COLLECT_TYPE) {
            return $args;
        }
        $email = self::norm($args['email'] ?? '');
        if (!$enabled || ($email !== '' && in_array($email, array_map([self::class, 'norm'], $own), true))) {
            $args['abort'] = true;
            $args['result'] = true;

            return $args;
        }
        $sources = (array) ($args['sources'] ?? []);
        foreach ($writable as $id) {
            if (!in_array((string) $id, array_map('strval', $sources), true)) {
                $sources[] = (string) $id;
            }
        }
        $args['sources'] = $sources;

        return $args;
    }

    /** Hook contact_exists */
    public static function contact_exists($args)
    {
        if (!self::$sent || (int) ($args['type'] ?? -1) !== self::COLLECT_TYPE) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        $own = array_column($rcmail->user->list_emails(), 'email');
        $own[] = $rcmail->get_user_email();
        $own[] = $rcmail->user->get_username();
        $writable = array_column($rcmail->get_address_sources(true, false), 'id');

        return self::check($args, true, (bool) $rcmail->config->get('synapse_collect', true), $own, $writable);
    }

    /** Roundcube's `collected_recipients` value as a string ('' none, '1' Collected recipients, or a book id) */
    public static function book($value)
    {
        return is_bool($value) ? ($value ? (string) rcube_addressbook::TYPE_RECIPIENT : '') : (string) $value;
    }

    /** Is the switch shown in place of Roundcube's list? Yes unless the user picked another book (and nothing is locked) */
    public static function shown($book, $locked)
    {
        return $locked || $book === '' || $book === (string) rcube_addressbook::TYPE_RECIPIENT;
    }

    private static function locked()
    {
        $lock = (array) rcmail::get_instance()->config->get('dont_override');

        return in_array('collected_recipients', $lock, true) || in_array('synapse_collect', $lock, true);
    }

    /** Hook preferences_list: the switch in Settings > Preferences > Contacts */
    public static function preferences_list($args)
    {
        if (($args['section'] ?? '') !== 'addressbook' || empty($args['current'])) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        $book = self::book($rcmail->config->get('collected_recipients'));
        $locked = self::locked();
        if (!self::shown($book, $locked)) {
            return $args;
        }
        $on = $book !== '' && (bool) $rcmail->config->get('synapse_collect', true);
        $id = 'rcmfd_synapse_collect';
        $attrs = ['name' => '_synapse_collect', 'id' => $id, 'value' => '1', 'aria-describedby' => $id . '_hint'];
        $hint = rcube::Q($rcmail->gettext('synapse_core.collect_hint'));
        $keep = '';
        if ($locked) {
            $attrs['disabled'] = 'disabled';
            unset($attrs['name']);
            $hint .= ' ' . rcube::Q($rcmail->gettext('synapse_core.collect_locked'));
        } else {
            // the book comes back with the switch: an empty value (Roundcube's own off) would hide it and its suggestions
            $keep = (new html_hiddenfield(['name' => '_collected_recipients', 'value' => (string) rcube_addressbook::TYPE_RECIPIENT]))->show();
        }
        if (!isset($args['blocks']['collected'])) {
            $args['blocks']['collected'] = ['name' => rcube::Q($rcmail->gettext('collectedaddresses')), 'options' => []];
        }
        $label = $rcmail->gettext(['name' => 'synapse_core.collect_label', 'vars' => ['book' => $rcmail->gettext('collectedrecipients')]]);
        $options = ['synapse_collect' => [
            // the help text under the label, so the box sits on the label's line (CE-010)
            'title' => html::label($id, rcube::Q($label)) . html::p(['class' => 'hint', 'id' => $id . '_hint'], $hint),
            'content' => (new html_checkbox($attrs))->show($on ? '1' : '') . $keep,
        ]];
        $rest = (array) ($args['blocks']['collected']['options'] ?? []);
        unset($rest['collected_recipients']);
        $args['blocks']['collected']['options'] = $options + $rest;

        return $args;
    }

    /** Hook preferences_save: the switch (Roundcube saves `collected_recipients` from the hidden field) */
    public static function preferences_save($args)
    {
        if (($args['section'] ?? '') !== 'addressbook' || self::locked() || !isset($_POST['_collected_recipients'])) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        if (!self::shown(self::book($rcmail->config->get('collected_recipients')), false)) {
            return $args;
        }
        $args['prefs']['synapse_collect'] = !empty($_POST['_synapse_collect']);

        return $args;
    }
}
