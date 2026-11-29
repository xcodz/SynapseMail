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
 * Lumen background pictures: a user uploads a picture, the last KEEP uploads are kept, one can be chosen.
 *
 * The browser prepares two files (ui.js bgPrepare): the picture (longest side up to 2560 px) and its "glass" copy
 * (blurred and saturated as the window glass shows it, so the page needs no live full-screen blur). Both are WebP or
 * JPEG; the server only checks and stores them. Files live outside the web root in db/backgrounds/<user id>-<account tag>/, named
 * <id>.<ext> and <id>.glass.<ext>; the id starts with the upload time, so names sort oldest first.
 * Pref synapse_bg = the chosen id ('' = the style's own picture). Not in backups (pictures are not account data).
 */
class synapse_background
{
    public const KEEP = 5;
    private const MAX_IMAGE = 3145728; // 3 MB
    private const MAX_GLASS = 524288; // 512 KB
    private const MAX_SIDE = 4096;
    private const ID = '/^\d{10}[0-9a-f]{8}$/';

    private $plugin;

    public function __construct(rcube_plugin $plugin)
    {
        $this->plugin = $plugin;
    }

    public function init()
    {
        foreach (['list', 'upload', 'select', 'delete', 'file'] as $a) {
            $this->plugin->register_action('plugin.synapse-bg-' . $a, [$this, 'action_' . $a]);
        }
    }

    /** Page start (signed in): the chosen picture for ui.js, and as a style so it shows before any script runs */
    public static function page(rcmail $rcmail)
    {
        $id = (string) $rcmail->config->get('synapse_bg', '');
        $item = $id !== '' ? self::find(self::dir($rcmail->user), $id) : null;
        $rcmail->output->set_env('synapse_bg', $item ? self::item($rcmail, $item) : null);
        $rcmail->output->set_env('synapse_bg_upload', !self::demo());
        if ($item) {
            $i = self::item($rcmail, $item);
            $rcmail->output->add_header('<style id="synapseBg">html:root[data-look="lumen"] { --scene: url("' . $i['url'] . '"); --scene-glass: url("' . $i['glass'] . '"); }</style>');
        }
    }

    /* ---------------- files ---------------- */

    /**
     * The account's folder: its id plus a tag of its name and creation time, so a new account that gets the id of a
     * deleted one (SQLite reuses free ids) never sees the old account's pictures
     */
    public static function dir(rcube_user $user)
    {
        $base = (string) rcube::get_instance()->config->get('synapse_bg_dir', '');
        $tag = substr(hash('sha256', ($user->data['username'] ?? '') . '|' . ($user->data['mail_host'] ?? '') . '|' . ($user->data['created'] ?? '')), 0, 12);

        return rtrim($base !== '' ? $base : RCUBE_INSTALL_PATH . 'db/backgrounds', '/') . '/' . (int) $user->ID . '-' . $tag;
    }

    /** @return array [id => ext], oldest first. An all-digit id becomes an int key: callers cast it back to string */
    public static function items($dir)
    {
        $out = [];
        foreach ((array) @scandir($dir) as $f) {
            if (preg_match('/^(\d{10}[0-9a-f]{8})\.(webp|jpg)$/', (string) $f, $m) && is_file("$dir/$m[1].glass.$m[2]")) {
                $out[$m[1]] = $m[2];
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    public static function find($dir, $id)
    {
        $items = preg_match(self::ID, (string) $id) ? self::items($dir) : [];

        return isset($items[$id]) ? ['id' => $id, 'ext' => $items[$id]] : null;
    }

    /** Keeps the newest $keep pictures; returns the ids removed */
    public static function prune($dir, $keep = self::KEEP)
    {
        $items = self::items($dir);
        $gone = array_map('strval', array_slice(array_keys($items), 0, max(0, count($items) - $keep)));
        foreach ($gone as $id) {
            self::unlink($dir, $id, $items[$id]);
        }

        return $gone;
    }

    private static function unlink($dir, $id, $ext)
    {
        @unlink("$dir/$id.$ext");
        @unlink("$dir/$id.glass.$ext");
    }

    /**
     * The file type from its first bytes and header: 'webp', 'jpg' or null. A picture has to be one of the two, the
     * size the browser said, and no larger than MAX_SIDE; anything else (SVG, HTML, a renamed file) is refused.
     */
    public static function sniff($path, $max_side = self::MAX_SIDE)
    {
        $head = (string) @file_get_contents($path, false, null, 0, 16);
        $type = strncmp($head, "\xFF\xD8\xFF", 3) === 0 ? 'jpg' : (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP' ? 'webp' : null);
        $info = $type ? @getimagesize($path) : false;
        if (!$info || $info[2] !== ($type === 'jpg' ? IMAGETYPE_JPEG : IMAGETYPE_WEBP) || $info[0] < 1 || $info[1] < 1
            || $info[0] > $max_side || $info[1] > $max_side
        ) {
            return null;
        }

        return $type;
    }

    /* ---------------- actions ---------------- */

    public function action_list()
    {
        $this->plugin->require_post();
        $this->answer();
    }

    public function action_upload()
    {
        $this->plugin->require_post();
        if (self::demo()) {
            $this->fail('demo');
        }
        $rcmail = rcmail::get_instance();
        $image = $_FILES['_image'] ?? null;
        $glass = $_FILES['_glass'] ?? null;
        foreach ([[$image, self::MAX_IMAGE], [$glass, self::MAX_GLASS]] as [$f, $max]) {
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] < 1) {
                $this->fail('failed');
            }
            if ($f['size'] > $max) {
                $this->fail('big');
            }
        }
        $type = self::sniff($image['tmp_name']);
        if (!$type || self::sniff($glass['tmp_name'], 2048) !== $type) {
            $this->fail('bad');
        }
        $dir = self::dir($rcmail->user);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            $this->fail('failed');
        }
        $id = sprintf('%010d', time()) . bin2hex(random_bytes(4));
        if (!@move_uploaded_file($glass['tmp_name'], "$dir/$id.glass.$type") || !@move_uploaded_file($image['tmp_name'], "$dir/$id.$type")) {
            self::unlink($dir, $id, $type);
            $this->fail('failed');
        }
        @chmod("$dir/$id.$type", 0640);
        @chmod("$dir/$id.glass.$type", 0640);
        $this->choose($id);
        self::prune($dir);
        $this->answer();
    }

    public function action_select()
    {
        $this->plugin->require_post();
        if (self::demo()) {
            $this->fail('demo');
        }
        $id = (string) rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        if ($id !== '' && !self::find(self::dir(rcmail::get_instance()->user), $id)) {
            $this->fail('gone');
        }
        $this->choose($id);
        $this->answer();
    }

    public function action_delete()
    {
        $this->plugin->require_post();
        if (self::demo()) {
            $this->fail('demo');
        }
        $rcmail = rcmail::get_instance();
        $dir = self::dir($rcmail->user);
        $id = (string) rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        if ($item = self::find($dir, $id)) {
            self::unlink($dir, $item['id'], $item['ext']);
        }
        if ((string) $rcmail->config->get('synapse_bg', '') === $id) {
            $this->choose('');
        }
        $this->answer();
    }

    /** One of the user's own pictures (GET, same-origin pages only use it as a CSS background) */
    public function action_file()
    {
        $rcmail = rcmail::get_instance();
        $item = self::find(self::dir($rcmail->user), (string) rcube_utils::get_input_string('_id', rcube_utils::INPUT_GET));
        while (ob_get_level()) {
            ob_end_clean();
        }
        if (!$item) {
            http_response_code(404);
            exit;
        }
        $path = self::dir($rcmail->user) . '/' . $item['id'] . (rcube_utils::get_input_string('_part', rcube_utils::INPUT_GET) === 'glass' ? '.glass.' : '.') . $item['ext'];
        header('Content-Type: ' . ($item['ext'] === 'jpg' ? 'image/jpeg' : 'image/webp'));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=31536000, immutable'); // a picture never changes under its id
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="background.' . $item['ext'] . '"');
        readfile($path);
        exit;
    }

    /* ---------------- helpers ---------------- */

    private function choose($id)
    {
        $this->plugin->update_prefs(static function () use ($id) { return ['synapse_bg' => $id === '' ? null : $id]; });
    }

    private function answer()
    {
        $rcmail = rcmail::get_instance();
        $dir = self::dir($rcmail->user);
        $chosen = (string) $rcmail->config->get('synapse_bg', '');
        $list = [];
        foreach (array_reverse(self::items($dir), true) as $id => $ext) {
            $list[] = self::item($rcmail, ['id' => $id, 'ext' => $ext]);
        }
        $this->plugin->json(['ok' => true, 'items' => $list, 'chosen' => self::find($dir, $chosen) ? $chosen : '', 'upload' => !self::demo()]);
    }

    private static function item(rcmail $rcmail, array $item)
    {
        // always a string: an all-digit id would otherwise reach the browser as a number above 2^53 (review P6)
        $id = (string) $item['id'];
        $url = $rcmail->url(['_task' => 'settings', '_action' => 'plugin.synapse-bg-file', '_id' => $id]);

        return ['id' => $id, 'url' => $url, 'glass' => $url . '&_part=glass'];
    }

    private function fail($key)
    {
        $this->plugin->json(['ok' => false, 'error' => $key, 'message' => $this->plugin->gettext('ap_bg_err_' . $key)]);
    }

    private static function demo()
    {
        return synapse_core::demo_build(); // flag, demo plugin and sample-mail storage together
    }
}
