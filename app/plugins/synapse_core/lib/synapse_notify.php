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
 * In-session notifications (CE-012): two choices in Settings > Mailbox View, both off until the user turns them on.
 *
 * - synapse_notify: a system notification for new mail while SynapseMail is open in a tab (or as the installed app)
 *   and not in view. The browser's permission is asked only when the user ticks the box (ui.js). There is no push and
 *   no background worker for it: with no open SynapseMail, nothing is shown.
 * - synapse_notify_details: the notification names the sender and the subject (else only "New mail" and the count),
 *   because notifications can show on a locked screen.
 *
 * The unread count in the window title and the app badge (an installed app's icon) need no setting (ui.js).
 */
class synapse_notify
{
    /** The user's two choices */
    public static function prefs()
    {
        $config = rcmail::get_instance()->config;

        return ['on' => (bool) $config->get('synapse_notify', false), 'details' => (bool) $config->get('synapse_notify_details', false)];
    }

    /** Hook preferences_list: the block in Settings > Mailbox View */
    public static function preferences_list($args)
    {
        if (($args['section'] ?? '') !== 'mailbox') {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        $p = self::prefs();
        $lock = (array) $rcmail->config->get('dont_override');
        $box = static function ($name, $on, $describedby) use ($lock) {
            $attrs = ['name' => '_' . $name, 'id' => 'rcmfd_' . $name, 'value' => '1', 'aria-describedby' => $describedby];
            if (in_array($name, $lock, true)) {
                $attrs['disabled'] = 'disabled';
                unset($attrs['name']);
            }

            return (new html_checkbox($attrs))->show($on ? '1' : '');
        };
        $args['blocks']['synapse_notify'] = [
            'name' => rcube::Q($rcmail->gettext('synapse_core.notify_title')),
            'options' => [
                'synapse_notify' => [
                    'title' => html::label('rcmfd_synapse_notify', rcube::Q($rcmail->gettext('synapse_core.notify_label')))
                        . html::p(['class' => 'hint', 'id' => 'rcmfd_synapse_notify_hint'], rcube::Q($rcmail->gettext('synapse_core.notify_hint'))),
                    'content' => $box('synapse_notify', $p['on'], 'rcmfd_synapse_notify_hint')
                        . html::p(['class' => 'hint notify-state', 'id' => 'rcmfd_synapse_notify_state', 'role' => 'status'], ''),
                ],
                'synapse_notify_details' => [
                    'title' => html::label('rcmfd_synapse_notify_details', rcube::Q($rcmail->gettext('synapse_core.notify_details_label')))
                        . html::p(['class' => 'hint', 'id' => 'rcmfd_synapse_notify_details_hint'], rcube::Q($rcmail->gettext('synapse_core.notify_details_hint'))),
                    'content' => $box('synapse_notify_details', $p['details'], 'rcmfd_synapse_notify_details_hint'),
                ],
            ],
        ];

        return $args;
    }

    /** Hook preferences_save */
    public static function preferences_save($args)
    {
        if (($args['section'] ?? '') !== 'mailbox') {
            return $args;
        }
        $lock = (array) rcmail::get_instance()->config->get('dont_override');
        foreach (['synapse_notify', 'synapse_notify_details'] as $name) {
            if (!in_array($name, $lock, true)) {
                $args['prefs'][$name] = !empty($_POST['_' . $name]);
            }
        }

        return $args;
    }

    /** The mail pages get the two choices (ui.js shows the notifications) */
    public static function page_env()
    {
        $rcmail = rcmail::get_instance();
        if ($rcmail->task === 'mail' && $rcmail->user && $rcmail->user->ID && !empty($rcmail->output) && $rcmail->output->type === 'html') {
            $rcmail->output->set_env('synapse_notify', self::prefs());
        }
    }
}
