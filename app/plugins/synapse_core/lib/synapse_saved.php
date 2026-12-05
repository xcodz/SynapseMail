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
 * Saved searches (CE-007): a name for a search text, listed under the folders like a folder of its own (a smart
 * folder). Opening one writes its text in the search bar and runs it in the folder it was saved from, so it always
 * shows the mail as it is now, straight from the IMAP server (nothing is copied or indexed).
 *
 * Rows live in Roundcube's own `searches` table (no new table, no schema step). They use their own type number:
 * rcube_user::SEARCH_MAIL (2) is left to Roundcube for a mail search format of its own, and the address book uses 1.
 * Every query here is limited to this user and this type, so the address book's saved searches are never touched.
 */
class synapse_saved
{
    /** the `searches`.`type` of SynapseMail's saved mail searches */
    public const TYPE = 20;

    /** most saved searches per user */
    public const MAX = 50;

    /** longest name (characters) and search text (characters, as the recent searches) */
    public const NAME_LEN = 64;
    public const QUERY_LEN = 500;

    /** @var rcube_db|null a database for the self test, in place of Roundcube's */
    public static $test_db = null;

    private static function db()
    {
        return self::$test_db ?: rcube::get_instance()->get_dbh();
    }

    private static function table($db)
    {
        return $db->table_name('searches', true);
    }

    /** A name to store: one line, spaces collapsed, at most NAME_LEN characters; null when empty */
    public static function clean_name($name)
    {
        $name = trim(preg_replace('/[\s\p{Cc}]+/u', ' ', (string) $name) ?? '');

        return $name === '' ? null : mb_substr($name, 0, self::NAME_LEN);
    }

    /** A search text to store: one line, trimmed; null when empty or too long */
    public static function clean_query($q)
    {
        $q = trim(preg_replace('/[\r\n\t\p{Cc}]+/u', ' ', (string) $q) ?? '');

        return $q === '' || mb_strlen($q) > self::QUERY_LEN ? null : $q;
    }

    /** A folder name to store (any IMAP name, one line); INBOX when empty */
    public static function clean_mbox($mbox)
    {
        $mbox = (string) $mbox;
        if ($mbox === '' || strlen($mbox) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $mbox)) {
            return 'INBOX';
        }

        return $mbox;
    }

    /** The user's saved searches, by name: [['id' => int, 'name' => string, 'q' => string, 'mbox' => string], ...] */
    public static function all($user_id)
    {
        $db = self::db();
        $res = $db->query('SELECT `search_id`, `name`, `data` FROM ' . self::table($db) . ' WHERE `user_id` = ? AND `type` = ? ORDER BY `name`',
            (int) $user_id, self::TYPE);
        $out = [];
        while ($res && ($row = $db->fetch_assoc($res))) {
            $data = @unserialize((string) $row['data'], ['allowed_classes' => false]);
            if (!is_array($data) || !is_string($data['q'] ?? null)) {
                continue;
            }
            $out[] = ['id' => (int) $row['search_id'], 'name' => (string) $row['name'], 'q' => $data['q'], 'mbox' => self::clean_mbox($data['mbox'] ?? '')];
        }
        usort($out, static function ($a, $b) { return strnatcasecmp($a['name'], $b['name']); });

        return $out;
    }

    /** The id of the user's saved search with this name (any case), except $skip; 0 when none */
    private static function named(array $list, $name, $skip = 0)
    {
        foreach ($list as $s) {
            if ($s['id'] !== $skip && mb_strtolower($s['name']) === mb_strtolower($name)) {
                return $s['id'];
            }
        }

        return 0;
    }

    /**
     * The id of a search of this user and type whose name the database itself takes as this one, except $skip (review
     * M-R6): MySQL compares names with utf8mb4_unicode_ci, so "Résumé" and "resume" are one name there; 0 when none
     */
    private static function taken($db, $user_id, $name, $skip = 0)
    {
        $res = $db->query('SELECT `search_id` FROM ' . self::table($db) . ' WHERE `user_id` = ? AND `type` = ? AND `name` = ? AND `search_id` <> ?',
            (int) $user_id, self::TYPE, $name, (int) $skip);
        $r = $res ? $db->fetch_assoc($res) : false;

        return $r ? (int) $r['search_id'] : 0;
    }

    /** The last write failed on the unique name (MySQL, PostgreSQL or SQLite wording) */
    private static function duplicate($db, $res)
    {
        return (bool) preg_match('/duplicate|unique constraint|\b(1062|23505)\b/i', (string) $db->is_error($res));
    }

    /**
     * Saves a search. Returns [id, ''] or [0, reason] with reason one of: name, query, exists, full, failed.
     * The same name again (any case) is refused, not overwritten: the user renames or deletes the old one first.
     */
    public static function add($user_id, $name, $q, $mbox)
    {
        if (!($name = self::clean_name($name))) {
            return [0, 'name'];
        }
        if (!($q = self::clean_query($q))) {
            return [0, 'query'];
        }
        $list = self::all($user_id);
        if (self::named($list, $name)) {
            return [0, 'exists'];
        }
        if (count($list) >= self::MAX) {
            return [0, 'full'];
        }
        $db = self::db();
        if (self::taken($db, $user_id, $name)) {
            return [0, 'exists'];
        }
        $res = $db->query('INSERT INTO ' . self::table($db) . ' (`user_id`, `type`, `name`, `data`) VALUES (?, ?, ?, ?)',
            (int) $user_id, self::TYPE, $name, serialize(['q' => $q, 'mbox' => self::clean_mbox($mbox)]));
        $id = $res && $db->affected_rows($res) ? (int) $db->insert_id('searches') : 0;

        return $id ? [$id, ''] : [0, !$res && self::duplicate($db, $res) ? 'exists' : 'failed'];
    }

    /** Renames one of the user's saved searches. Returns '' or a reason: name, exists, missing, failed */
    public static function rename($user_id, $id, $name)
    {
        if (!($name = self::clean_name($name))) {
            return 'name';
        }
        $list = self::all($user_id);
        $i = array_search((int) $id, array_column($list, 'id'), true);
        if ($i === false) {
            return 'missing';
        }
        if ($list[$i]['name'] === $name) {
            return ''; // unchanged (MySQL would count no changed row)
        }
        if (self::named($list, $name, (int) $id)) {
            return 'exists';
        }
        $db = self::db();
        if (self::taken($db, $user_id, $name, (int) $id)) {
            return 'exists';
        }
        // the answer follows what the database did (review M-R6): no changed row is no rename
        $res = $db->query('UPDATE ' . self::table($db) . ' SET `name` = ? WHERE `user_id` = ? AND `type` = ? AND `search_id` = ?',
            $name, (int) $user_id, self::TYPE, (int) $id);
        if ($res && $db->affected_rows($res) > 0) {
            return '';
        }

        return !$res && self::duplicate($db, $res) ? 'exists' : 'failed';
    }

    /** Deletes one of the user's saved searches (only this type: never an address book search) */
    public static function delete($user_id, $id)
    {
        $db = self::db();
        $res = $db->query('DELETE FROM ' . self::table($db) . ' WHERE `user_id` = ? AND `type` = ? AND `search_id` = ?', (int) $user_id, self::TYPE, (int) $id);

        return $res && $db->affected_rows($res) > 0;
    }

    /** POST plugin.synapse-saved (_act=add|rename|delete, _id, _name, _q, _mbox): answers {ok, error, id, list} */
    public static function action()
    {
        $rcmail = rcmail::get_instance();
        $plugin = $rcmail->plugins->get_plugin('synapse_core');
        $plugin->require_post();
        $uid = $rcmail->user->ID;
        $in = static function ($k) { return (string) rcube_utils::get_input_string($k, rcube_utils::INPUT_POST, true); };
        $id = (int) $in('_id');
        $error = '';
        switch ($in('_act')) {
            case 'add':
                [$id, $error] = self::add($uid, $in('_name'), $in('_q'), $in('_mbox'));
                break;
            case 'rename':
                $error = self::rename($uid, $id, $in('_name'));
                break;
            case 'delete':
                $error = self::delete($uid, $id) ? '' : 'missing';
                break;
            default:
                $error = 'failed';
        }
        $plugin->json(['ok' => $error === '', 'error' => $error, 'id' => $id, 'list' => self::all($uid)]);
    }

    /** The mail pages get the list (the sidebar and the command palette draw it) */
    public static function page_env()
    {
        $rcmail = rcmail::get_instance();
        if ($rcmail->task === 'mail' && $rcmail->user && $rcmail->user->ID && !empty($rcmail->output) && $rcmail->output->type === 'html') {
            $rcmail->output->set_env('synapse_saved', self::all($rcmail->user->ID));
            $rcmail->output->set_env('synapse_saved_max', self::MAX);
        }
    }
}
