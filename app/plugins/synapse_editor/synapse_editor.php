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
 * SynapseMail: replaces Roundcube's TinyMCE with the Lexical editor (compose + identity signatures).
 * synapse_editor.js implements the rcube_text_editor API on top of lexical.bundle.js.
 */
class synapse_editor extends rcube_plugin
{
    public $task = 'mail|settings';

    public function init()
    {
        $this->add_hook('html_editor', [$this, 'html_editor']);
        $this->add_hook('message_compose_body', [$this, 'compose_body']);
        if (rcmail::get_instance()->action === 'compose') {
            require_once __DIR__ . '/synapse_compose_guard.php';
            $this->add_hook('message_part_structure', ['synapse_compose_guard', 'markdown_as_plain']);
        }
        $this->add_texts('localization/', true);
        // Lumen design: the HUD's upper-case texts in sentence case (synapse_core loads first and holds the rule)
        $rcmail = rcmail::get_instance();
        if (class_exists('synapse_look', false) && !empty($rcmail->output) && synapse_core::lumen_active($rcmail)) {
            $add = [];
            foreach (['quoted_above', 'quoted'] as $key) {
                $add['synapse_editor.' . $key] = synapse_look::text($this->gettext($key));
            }
            $rcmail->load_language($_SESSION['language'] ?? null, [], $add); // merge: these keys are already loaded
            $rcmail->output->add_label(...array_keys($add)); // labels are copied when added: send the new texts
        }
    }

    /** Reply, forward, draft and edit bodies (already washed by core): no form controls reach the compose form */
    public function compose_body($args)
    {
        if (!empty($args['html'])) {
            require_once __DIR__ . '/synapse_compose_guard.php';
            $args['body'] = synapse_compose_guard::defuse($args['body']);
        }

        return $args;
    }

    public function html_editor($args)
    {
        $rcmail = rcmail::get_instance();

        $this->include_script('lexical.bundle.js');
        $this->include_script('synapse_editor.js');

        $rcmail->output->set_env('editor_config', [
            'mode' => $args['mode'],
            'lang' => $_SESSION['language'] ?? 'en_US',
            'default_font' => $rcmail->config->get('default_font', ''),
            'top_posting' => (int) $rcmail->config->get('reply_mode') > 0,
        ]);
        $rcmail->output->add_label('close', 'signature', 'quote', 'undo');

        // core only registers editor_init for these modes after the (aborted) TinyMCE setup
        $ids = ['identity' => 'rcmfd_signature', 'response' => 'fftext'];
        if (!empty($ids[$args['mode']])) {
            $rcmail->output->add_script("rcmail.enable_command('toggle-editor', true); rcmail.editor_init(null, '{$ids[$args['mode']]}');", 'docready');
        }

        $args['abort'] = true;

        return $args;
    }
}
