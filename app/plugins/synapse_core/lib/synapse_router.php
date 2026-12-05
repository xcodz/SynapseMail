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
 * All inboxes: the own INBOX list also shows the INBOX of every other inbox (Send As address). Nothing is copied:
 * messages of another inbox carry the folder name "@sm#<identity id>:<folder>" and every storage call for such a
 * folder goes to that address's own IMAP server (synapse_inbox::kid_imap), with its own session caches.
 * Core lists them like a multi-folder search (uids "<uid>-<folder>"), so preview, flags, delete and reply just work.
 */
trait synapse_router
{
    /** @var array identity id => storage object, or null when that inbox cannot be opened */
    protected $sm_kids = [];
    /** @var bool true while the own mailbox is asked directly (no merging) */
    protected $sm_raw = false;
    /** @var array merged order of this request, by sort: ['need' => n, 'ids' => [[inbox, uid], ...], 'count' => total] */
    protected $sm_order_req = [];
    /** @var array text sort keys (subject, from, to) of this request only, by inbox: never kept in the session */
    protected $sm_text_keys = [];
    /** @var array merged order of the current All inboxes search in this request, by sort (CE-004) */
    protected $sm_search_req = [];

    /** Connected storage for another inbox, or null */
    abstract protected function sm_open($iid);

    public static function sm_folder($iid, $folder = 'INBOX')
    {
        return synapse_inbox::folder_of($iid, $folder);
    }

    /** [identity id, real folder] of a virtual folder name, null for own folders */
    public static function sm_parse($folder)
    {
        return synapse_inbox::parse_folder($folder);
    }

    protected function sm_f($folder)
    {
        return is_string($folder) && strlen($folder) ? $folder : $this->folder;
    }

    /** The merged INBOX list applies here */
    protected function sm_all($folder)
    {
        return !$this->sm_raw && synapse_inbox::$all && synapse_inbox::$others && $folder === 'INBOX' && empty($this->search_set);
    }

    protected function sm_kid($iid)
    {
        if (!array_key_exists($iid, $this->sm_kids)) {
            $this->sm_kids[$iid] = isset(synapse_inbox::$others[$iid]) ? synapse_inbox::timed($iid, function () use ($iid) {
                return synapse_inbox::in_bag($iid, function () use ($iid) { return $this->sm_open($iid); });
            }) : null;
            if (!$this->sm_kids[$iid] && isset(synapse_inbox::$others[$iid]) && !synapse_inbox::is_skipped($iid)) {
                synapse_inbox::unreachable($iid);
            }
        }

        return $this->sm_kids[$iid];
    }

    /**
     * Run $fn($storage, $real_folder) against the inbox of a virtual folder; $fail when it is not available. $grace:
     * seconds over the request's time for other inboxes this call may still start (synapse_inbox::timed).
     */
    protected function sm_on($folder, callable $fn, $fail = false, $grace = synapse_inbox::BUDGET / 2)
    {
        [$iid, $real] = self::sm_parse($folder);
        $kid = $this->sm_kid($iid);

        return $kid ? synapse_inbox::timed($iid, static function () use ($iid, $kid, $real, $fn) {
            return synapse_inbox::in_bag($iid, static function () use ($kid, $real, $fn) {
                $kid->set_folder($real);

                return $fn($kid, $real);
            });
        }, $fail, $grace) : $fail;
    }

    /** Run against the own mailbox only */
    protected function sm_own(callable $fn)
    {
        $was = $this->sm_raw;
        $this->sm_raw = true;
        try {
            return $fn();
        } finally {
            $this->sm_raw = $was;
        }
    }

    protected static function sm_tag($iid, $headers)
    {
        foreach ((array) $headers as $h) {
            if ($h) {
                $h->folder = self::sm_folder($iid, $h->folder ?: 'INBOX');
            }
        }

        return (array) $headers;
    }

    /** Own unread or total count of INBOX, without the other inboxes */
    public function sm_own_count($mode = 'UNSEEN')
    {
        return $this->sm_own(function () use ($mode) { return parent::count('INBOX', $mode); });
    }

    /* ---------------- listing ---------------- */

    public function get_search_set()
    {
        // core shows a list as multi-folder (uid-folder ids, folder per message) when the search set says so
        if ($this->sm_all($this->folder)) {
            $folders = ['INBOX'];
            foreach (array_keys(synapse_inbox::$others) as $iid) {
                $folders[] = self::sm_folder($iid);
            }

            return [null, new rcube_result_multifolder($folders), null, null, false];
        }

        return parent::get_search_set();
    }

    public function get_threading()
    {
        return $this->sm_all($this->folder) || self::sm_parse($this->folder) ? false : parent::get_threading();
    }

    public function count($folder = null, $mode = 'ALL', $force = false, $status = true)
    {
        $folder = $this->sm_f($folder);
        if (self::sm_parse($folder)) {
            return (int) $this->sm_on($folder, static function ($k, $r) use ($mode, $force, $status) { return $k->count($r, $mode === 'THREADS' ? 'ALL' : $mode, $force, $status); }, 0);
        }
        if ($folder === $this->folder && ($mode === 'ALL' || $mode === 'THREADS') && $this->sm_is_search()) {
            return $this->search_set->count(); // the inboxes that answered the search (CE-004)
        }
        if (!$this->sm_all($folder)) {
            return parent::count($folder, $mode, $force, $status);
        }
        [$field, $order] = self::sm_session_sort();
        if (($mode === 'ALL' || $mode === 'THREADS') && $this->sm_sets_ok($field)) {
            // the same per-inbox sets as the rows: an inbox left out for time is left out of the total too
            if ($force) {
                $this->sm_drop();
            }

            return (int) $this->sm_order(max(1, (int) $this->list_page) * $this->page_size, $field, $order)['count'];
        }
        $mode = $mode === 'THREADS' ? 'ALL' : $mode;
        $n = (int) $this->sm_own(function () use ($folder, $mode, $force, $status) { return parent::count($folder, $mode, $force, $status); });
        foreach (array_keys(synapse_inbox::$others) as $iid) {
            $n += (int) $this->count(self::sm_folder($iid), $mode, $force, $status);
        }

        return $n;
    }

    public function list_messages($folder = null, $page = null, $sort_field = null, $sort_order = null, $slice = 0)
    {
        $folder = $this->sm_f($folder);
        $size = $this->page_size;
        if ($v = self::sm_parse($folder)) {
            $page = $page ?: $this->list_page;

            return self::sm_tag($v[0], $this->sm_on($folder, static function ($k, $r) use ($page, $size, $sort_field, $sort_order, $slice) {
                $k->set_pagesize($size);

                return $k->list_messages($r, $page, $sort_field, $sort_order, $slice);
            }, []));
        }
        if ($folder === $this->folder && $this->sm_is_search()) {
            return $this->sm_search_page($page ?: $this->list_page, $size, $sort_field ?? $this->sort_field, $sort_order ?? $this->sort_order, $slice);
        }
        if (!$this->sm_all($folder)) {
            return parent::list_messages($folder, $page, $sort_field, $sort_order, $slice);
        }

        // the first $page * $size of every inbox, merged and cut to the page
        $page = $page ?: $this->list_page;
        $field = $sort_field ?? $this->sort_field;
        if ($this->sm_sets_ok($field)) {
            $all = $this->sm_page($page, $size, $field, $sort_order ?? $this->sort_order);

            return $slice ? array_slice($all, -$slice, $slice) : $all;
        }
        $all = array_slice($this->sm_merged($folder, $page * $size, $sort_field, $sort_order), ($page - 1) * $size, $size);

        return $slice ? array_slice($all, -$slice, $slice) : $all;
    }

    /** The first $need messages of the own INBOX and of every other inbox, merged and sorted as the All inboxes list shows them */
    protected function sm_merged($folder, $need, $sort_field, $sort_order)
    {
        $size = $this->page_size;
        $threads = $this->threading;
        $this->threading = false;
        $this->set_pagesize($need);
        $all = (array) $this->sm_own(function () use ($folder, $sort_field, $sort_order) { return parent::list_messages($folder, 1, $sort_field, $sort_order); });
        $this->set_pagesize($size);
        $this->threading = $threads;
        $field = (string) ($this->sort_field ?: $sort_field);
        $desc = strtoupper((string) ($this->sort_order ?: $sort_order ?: 'DESC')) === 'DESC';
        foreach (array_keys(synapse_inbox::$others) as $iid) {
            $all = array_merge($all, self::sm_tag($iid, $this->sm_on(self::sm_folder($iid), static function ($k, $r) use ($need, $field, $desc) {
                $k->set_pagesize($need);

                return $k->list_messages($r, 1, $field, $desc ? 'DESC' : 'ASC');
            }, [])));
            if (synapse_inbox::is_skipped($iid)) {
                synapse_inbox::say_skipped($iid); // only when its rows are missing, not for a skipped preview later
            }
        }
        $key = static function ($h) use ($field) {
            switch ($field) {
                case 'subject':
                case 'from':
                case 'to':
                    return mb_strtolower((string) rcube_mime::decode_header((string) $h->{$field}, $h->charset));
                case 'size':
                    return (int) $h->size;
                case 'arrival':
                case '':
                    return (int) (rcube_utils::strtotime((string) $h->internaldate) ?: $h->timestamp);
                default:
                    return (int) ($h->timestamp ?: rcube_utils::strtotime((string) $h->date));
            }
        };
        usort($all, static function ($a, $b) use ($key, $desc) {
            $c = $key($a) <=> $key($b);

            return $desc ? -$c : $c;
        });

        return array_values(array_filter($all));
    }

    /**
     * Next and previous in the message view (core's pagenav) follow the All inboxes list, also for a message of another
     * inbox: the merged order of the pages up to the one after the current list page, with the merged count.
     */
    protected function sm_nav($folder, $sort_field, $sort_order)
    {
        $v = self::sm_parse($folder);
        if ($this->sm_raw || !synapse_inbox::$all || !synapse_inbox::$others || rcmail::get_instance()->action !== 'pagenav' || !empty($this->search_set)
            || !($folder === 'INBOX' || ($v && $v[1] === 'INBOX' && isset(synapse_inbox::$others[$v[0]])))) {
            return null;
        }
        if (method_exists($this, 'set_sort_order')) {
            $this->set_sort_order($sort_field, $sort_order);
        }
        $page = max(1, (int) ($_SESSION['page'] ?? 1));
        $folders = ['INBOX'];
        foreach (array_keys(synapse_inbox::$others) as $iid) {
            $folders[] = self::sm_folder($iid);
        }
        $res = new synapse_merged_index($folders);
        $need = ($page + 1) * max(1, (int) $this->page_size);
        if ($this->sm_sets_ok($sort_field)) {
            $o = $this->sm_order($need, $sort_field, $sort_order);
            $res->set_ids(array_map(static function ($id) { return $id[1] . '-' . ($id[0] ? self::sm_folder($id[0]) : 'INBOX'); }, $o['ids']));
            $res->set_count($o['count']);
        } else {
            $res->set_message_index($this->sm_merged('INBOX', $need, $sort_field, $sort_order), $sort_field, $sort_order);
            $res->set_count($this->count('INBOX', 'ALL'));
        }
        $res->folder = $folder; // core asks for the plain uid of the message shown

        return $res;
    }

    /* ---------------- CE-001: the merged list from per-inbox sorted UID sets ---------------- */

    /** IMAP sort field (server index and cross-inbox key) for a list sort, null when the sets do not cover it */
    protected static function sm_sortkey($field)
    {
        $map = ['' => 'ARRIVAL', 'arrival' => 'ARRIVAL', 'date' => 'DATE', 'subject' => 'SUBJECT', 'from' => 'FROM', 'to' => 'TO', 'size' => 'SIZE'];

        return $map[strtolower((string) $field)] ?? null;
    }

    /** The sets need real IMAP (the demo storage keeps the plain merge) and a sort they cover */
    protected function sm_sets_ok($field)
    {
        return $this instanceof rcube_imap && self::sm_sortkey($field) !== null;
    }

    /** The list sort of the session, as core's list action uses it */
    protected static function sm_session_sort()
    {
        if (class_exists('rcmail_action_mail_index', false)) {
            return [rcmail_action_mail_index::sort_column(), rcmail_action_mail_index::sort_order()];
        }

        return [$_SESSION['sort_col'] ?? rcmail::get_instance()->config->get('message_sort_col'), $_SESSION['sort_order'] ?? 'DESC'];
    }

    /** Forget the cached sets: after any change to messages through this storage, and on a forced refresh */
    public function sm_drop()
    {
        unset($_SESSION['synapse_sets']);
        $this->sm_order_req = [];
    }

    /** Comparable value of a sort key from fetchHeaderIndex */
    protected static function sm_keyval($key, $v)
    {
        if (in_array($key, ['ARRIVAL', 'DATE', 'SIZE'], true)) {
            return (int) $v;
        }

        return mb_strtolower(trim((string) rcube_mime::decode_header((string) $v, RCUBE_CHARSET)));
    }

    /**
     * The sorted UID set of one inbox (0 = the own INBOX), with sort keys for its first $need messages. Kept in the
     * session for SET_TTL seconds while the mailbox has the same message count and next UID; null when that inbox is
     * not reachable in this request.
     */
    protected function sm_set($a, $need, $field, $order)
    {
        $key = self::sm_sortkey($field);
        // the session keeps UIDs and numbers only; subjects and addresses would be a stored copy of mail
        $text = !in_array($key, ['ARRIVAL', 'DATE', 'SIZE'], true);
        $load = function ($st, $folder) use ($a, $need, $field, $order, $key, $text) {
            $conn = $st->conn ?? null;
            if (!$conn instanceof rcube_imap_generic || !$conn->connected() || !$conn->select($folder)) {
                return null;
            }
            $sort = strtolower((string) $field) . ' ' . $order;
            $exists = (int) ($conn->data['EXISTS'] ?? -1);
            $next = (int) ($conn->data['UIDNEXT'] ?? 0);
            $c = $_SESSION['synapse_sets'][$a] ?? null;
            if (!is_array($c) || $c['sort'] !== $sort || $c['t'] < time() - synapse_inbox::SET_TTL || $c['exists'] !== $exists || $c['next'] !== $next
                || (count($c['uids']) < $need && count($c['uids']) < $c['n'])) {
                $index = $st->index_direct($folder, strtolower($key), $order);
                if (!$index || $index->is_error()) {
                    return null;
                }
                $uids = array_map('intval', $index->get());
                $c = ['sort' => $sort, 't' => time(), 'exists' => $exists, 'next' => $next, 'n' => count($uids),
                    'uids' => array_slice($uids, 0, max(2 * $need, 500)), 'keys' => []];
                unset($this->sm_text_keys[$a]);
            }
            $keys = $text ? ($this->sm_text_keys[$a][$sort] ?? []) : $c['keys'];
            $missing = array_values(array_diff(array_slice($c['uids'], 0, $need), array_keys($keys)));
            if ($missing) {
                $got = $conn->fetchHeaderIndex($folder, $missing, $key, false, true, true);
                if (!is_array($got)) {
                    return null;
                }
                foreach ($missing as $uid) {
                    $keys[$uid] = self::sm_keyval($key, $got[$uid] ?? null);
                }
            }
            if ($text) {
                $this->sm_text_keys[$a][$sort] = $keys;
                $c['keys'] = [];
            } else {
                $c['keys'] = $keys;
            }
            $_SESSION['synapse_sets'][$a] = $c;

            return ['keys' => $keys] + $c;
        };

        return $a === 0 ? $this->sm_own(function () use ($load) { return $this->check_connection() ? $load($this, 'INBOX') : null; })
            : $this->sm_on(self::sm_folder($a), static function ($k, $r) use ($load) { return $load($k, $r); }, null);
    }

    /**
     * The first $need messages of All inboxes as [inbox, uid] pairs, and the total of the inboxes that answered. Each
     * inbox keeps its server's order; the inboxes are interleaved by the sort key (a merge of sorted lists).
     */
    protected function sm_order($need, $field, $order)
    {
        $order = strtoupper((string) $order) === 'ASC' ? 'ASC' : 'DESC';
        $rk = strtolower((string) $field) . ' ' . $order;
        if (isset($this->sm_order_req[$rk]) && $this->sm_order_req[$rk]['need'] >= $need) {
            return $this->sm_order_req[$rk];
        }
        $sets = [];
        foreach (array_merge([0], array_keys(synapse_inbox::$others)) as $a) {
            if (($s = $this->sm_set($a, $need, $field, $order)) !== null) {
                $sets[$a] = $s;
            }
        }
        foreach (array_keys(synapse_inbox::$others) as $iid) {
            if (!isset($sets[$iid]) && synapse_inbox::is_skipped($iid)) {
                synapse_inbox::say_skipped($iid);
            }
        }
        $total = 0;
        foreach ($sets as $s) {
            $total += $s['n'];
        }

        return $this->sm_order_req[$rk] = ['need' => $need, 'ids' => synapse_inbox::merge($sets, $need, $order === 'DESC'), 'count' => $total];
    }

    /** One page of All inboxes: the merged order cut to the page, then full headers for only those messages */
    protected function sm_page($page, $size, $field, $order)
    {
        $slice = array_slice($this->sm_order($page * $size, $field, $order)['ids'], ($page - 1) * $size, $size);
        $by = [];
        foreach ($slice as [$a, $uid]) {
            $by[$a][] = $uid;
        }
        $headers = [];
        foreach ($by as $a => $uids) {
            $headers[$a] = $a === 0 ? (array) $this->sm_own(function () use ($uids) { return parent::fetch_headers('INBOX', $uids, false); })
                : self::sm_tag($a, $this->sm_on(self::sm_folder($a), static function ($k, $r) use ($uids) { return $k->fetch_headers($r, $uids, false); }, [], INF));
        }
        $out = [];
        foreach ($slice as [$a, $uid]) {
            if (isset($headers[$a][$uid])) {
                $out[] = $headers[$a][$uid];
            }
        }

        return $out;
    }

    /* ---------------- CE-004: one search across all inboxes ---------------- */

    /**
     * Folders an All inboxes search reads, as [folder name here => [inbox id (0 = own), real folder]], or null when
     * the search stays in the own mailbox (another inbox is open, there are no other inboxes, or the own folders
     * searched do not include INBOX). The search scope decides the folders of the other inboxes: INBOX, INBOX and
     * its subfolders, or all their subscribed folders (at most SEARCH_FOLDERS, the rest is named).
     */
    protected function sm_search_targets($folder)
    {
        if ($this->sm_raw || !synapse_inbox::$all || !synapse_inbox::$others) {
            return null;
        }
        $list = is_array($folder) ? array_values($folder) : [is_string($folder) && strlen($folder) ? $folder : $this->folder];
        $out = [];
        $again = false;
        foreach ($list ?: [$this->folder] as $f) {
            if ($v = self::sm_parse($f)) {
                $again = true;
                if (isset(synapse_inbox::$others[$v[0]])) {
                    $out[$f] = $v;
                }
            } elseif (is_string($f) && strlen($f)) {
                $out[$f] = [0, $f];
            }
        }
        if ($again) {
            return $out; // a stored All inboxes search run again (refresh, or another sort): the same folders
        }
        if (!isset($out['INBOX'])) {
            return null;
        }
        $rcmail = rcmail::get_instance();
        $scope = $rcmail->action === 'search' ? rcube_utils::get_input_string('_scope', rcube_utils::INPUT_GET) : 'base';
        if ($scope === 'all') {
            // "All folders" leaves out Trash and Junk (CE-013), the own ones here and each other inbox's below
            $own = synapse_search::without_bins(array_keys($out), [$rcmail->config->get('trash_mbox'), $rcmail->config->get('junk_mbox')]);
            $out = array_intersect_key($out, array_flip($own));
        }
        foreach (array_keys(synapse_inbox::$others) as $iid) {
            $names = ['INBOX'];
            if ($scope === 'all' || $scope === 'sub') {
                $got = $this->sm_on(self::sm_folder($iid), static function ($k) use ($scope) {
                    if ($scope === 'all') {
                        return (array) $k->list_folders_subscribed('', '*', 'mail', null, true);
                    }

                    return array_merge(['INBOX'], (array) $k->list_folders_subscribed('INBOX' . $k->get_hierarchy_delimiter(), '*', 'mail'));
                }, null);
                if (is_array($got) && $got) {
                    $names = array_values(array_unique(array_merge(['INBOX'], $got)));
                    if ($scope === 'all' && ($kid = $this->sm_kid($iid))) {
                        $names = synapse_search::without_bins($names, [synapse_inbox::special_of($iid, $kid, 'trash'), synapse_inbox::special_of($iid, $kid, 'junk')]);
                    }
                    if (count($names) > synapse_inbox::SEARCH_FOLDERS) {
                        $names = array_slice($names, 0, synapse_inbox::SEARCH_FOLDERS);
                        synapse_inbox::say_search($iid, 'ib_search_capped');
                    }
                }
            }
            foreach ($names as $n) {
                $out[self::sm_folder($iid, $n)] = [$iid, $n];
            }
        }

        return $out;
    }

    /**
     * All inboxes: the same search on every inbox (CE-004). The result keeps only UIDs per folder, sorted by each
     * server; the pages merge them by sort key like the list (sm_search_order). An inbox left out for time or because
     * its server failed is named, never dropped silently.
     */
    public function search($folder = '', $search = 'ALL', $charset = null, $sort_field = null)
    {
        $targets = $search && $search !== 'ALL' ? $this->sm_search_targets($folder) : null;
        if ($targets === null) {
            return parent::search($folder, $search, $charset, $sort_field);
        }
        $this->threading = false;
        $this->sm_search_req = [];
        $sort = strtolower(self::sm_sortkey($sort_field) ?? 'DATE');
        $by = [];
        foreach ($targets as $name => [$iid, $real]) {
            $by[$iid][$name] = $real;
        }
        $found = [];
        foreach ($by as $iid => $folders) {
            if ($iid === 0) {
                // review M-R1: core's time slices apply only to one search over a list of folders; folder by folder, the
                // own mailbox gets the time another inbox gets, the folders searched in time count, and it is named
                $t0 = microtime(true);
                $own = $this->sm_own(function () use ($folders, $search, $charset, $sort, $t0) {
                    $out = [];
                    foreach ($folders as $name => $real) {
                        if ($out && synapse_inbox::over($t0, synapse_inbox::BUDGET / 2)) {
                            break; // the time is used up: the folders searched so far count
                        }
                        $out[$name] = parent::search($real, $search, $charset, $sort);
                    }

                    return $out;
                });
                if (count($own) < count($folders)) {
                    synapse_inbox::say_search(0, 'ib_search_partial');
                }
                foreach ($own as $name => $r) {
                    if ($r->is_error()) {
                        synapse_inbox::say_search(0, 'ib_search_failed');
                    } else {
                        $found[$name] = $r;
                    }
                }
                continue;
            }
            $got = $this->sm_on(self::sm_folder($iid), static function ($k) use ($folders, $search, $charset, $sort) {
                $t0 = microtime(true);
                $out = [];
                foreach ($folders as $name => $real) {
                    if ($out && synapse_inbox::over($t0, synapse_inbox::BUDGET / 2)) {
                        break; // the time for other inboxes is used up: the folders searched so far count
                    }
                    $out[$name] = $k->search($real, $search, $charset, $sort);
                }

                return $out;
            }, null);
            if ($got === null && synapse_inbox::is_skipped($iid)) {
                synapse_inbox::say_skipped($iid);
            }
            if (is_array($got) && count($got) < count($folders)) {
                synapse_inbox::say_search($iid, 'ib_search_partial');
            }
            $failed = false;
            foreach (array_keys($folders) as $name) {
                $r = $got[$name] ?? null;
                if ($r && !$r->is_error()) {
                    // the same UIDs under this storage's name for that folder
                    $found[$name] = new rcube_result_index($name, '* SORT ' . implode(' ', $r->get()));
                } elseif ($r) {
                    $failed = true;
                }
            }
            if ($failed) {
                synapse_inbox::say_search($iid, 'ib_search_failed');
            }
        }
        // the result names only the folders searched, so a later refresh asks the same ones again
        $result = new rcube_result_multifolder(array_keys($found));
        foreach ($found as $r) {
            $result->add($r);
        }
        $this->set_search_set([$search, $result, $charset, $sort, true]);

        return $result;
    }

    /** The current search is an All inboxes search (its folders include another inbox's) */
    protected function sm_is_search()
    {
        if ($this->sm_raw || !synapse_inbox::$all || !synapse_inbox::$others || !$this->search_set instanceof rcube_result_multifolder) {
            return false;
        }
        foreach ((array) $this->search_set->get_parameters('MAILBOX') as $f) {
            if (self::sm_parse($f)) {
                return true;
            }
        }

        return false;
    }

    /** Sort keys [uid => comparable value] of messages of one folder, or null when its server does not answer */
    protected static function sm_keys_of($st, $folder, array $uids, $key)
    {
        if (!$uids) {
            return [];
        }
        $conn = $st->conn ?? null;
        if ($conn instanceof rcube_imap_generic) {
            $got = $conn->connected() ? $conn->fetchHeaderIndex($folder, $uids, $key, false, true, true) : null;
            if (!is_array($got)) {
                return null;
            }
            $out = [];
            foreach ($uids as $uid) {
                $out[$uid] = self::sm_keyval($key, $got[$uid] ?? null);
            }

            return $out;
        }
        // a storage without an IMAP connection (the demo): the keys from its headers
        $field = ['ARRIVAL' => 'timestamp', 'DATE' => 'timestamp', 'SIZE' => 'size', 'SUBJECT' => 'subject', 'FROM' => 'from', 'TO' => 'to'][$key] ?? 'timestamp';
        $out = [];
        foreach ((array) $st->fetch_headers($folder, $uids, false) as $uid => $h) {
            $v = $h->{$field} ?? null;
            $out[$uid] = in_array($field, ['timestamp', 'size'], true) ? (int) $v : mb_strtolower(trim((string) rcube_mime::decode_header((string) $v, RCUBE_CHARSET)));
        }

        return $out;
    }

    /**
     * The first $need messages of the current All inboxes search as [folder name, uid] pairs. Each folder keeps its
     * server's sorted order; the folders are interleaved by the sort key (synapse_inbox::merge). Only the keys of
     * those first messages are read, for this request only.
     */
    protected function sm_search_order($need, $field, $order)
    {
        $order = strtoupper((string) $order) === 'ASC' ? 'ASC' : 'DESC';
        $key = self::sm_sortkey($field) ?? 'DATE';
        if (strtolower((string) $this->search_sort_field) !== strtolower($key)) {
            // another sort than the search was run with: run it again sorted that way (core does the same)
            $this->search($this->search_set->get_parameters('MAILBOX'), $this->search_string, $this->search_charset ?? null, strtolower($key));
            $_SESSION['search'] = $this->get_search_set();
        }
        $rk = $key . ' ' . $order;
        if (isset($this->sm_search_req[$rk]) && $this->sm_search_req[$rk]['need'] >= $need) {
            return $this->sm_search_req[$rk];
        }
        $by = [];
        foreach ($this->search_set->sets as $set) {
            $uids = array_map('intval', $set->get());
            if ($uids) {
                $name = $set->get_parameters('MAILBOX');
                $v = self::sm_parse($name);
                $by[$v ? $v[0] : 0][$name] = [$v ? $v[1] : $name, $uids];
            }
        }
        // numeric keys (arrival, date, size) of the current search are kept in the session, like the list's (CE-001);
        // a message's key never changes. Subjects and addresses are read again for each request and never kept.
        $numeric = in_array($key, ['ARRIVAL', 'DATE', 'SIZE'], true);
        $sig = md5(serialize([$this->search_string, $key]));
        $cache = $numeric && ($_SESSION['synapse_search_keys']['sig'] ?? '') === $sig ? (array) $_SESSION['synapse_search_keys']['keys'] : [];
        $sets = [];
        foreach ($by as $iid => $folders) {
            $run = static function ($st) use ($iid, $folders, $need, $key, $order, &$cache) {
                $t0 = microtime(true);
                $out = [];
                $sorted = $st->get_capability('SORT');
                foreach ($folders as $name => [$real, $uids]) {
                    if ($sorted) {
                        $uids = $order === 'DESC' ? array_reverse($uids) : $uids;
                        $have = $cache[$name] ?? [];
                        $missing = array_values(array_diff(array_slice($uids, 0, $need), array_keys($have)));
                        if ($iid && $missing && $out && synapse_inbox::over($t0, synapse_inbox::BUDGET / 2)) {
                            continue; // no time left to read this folder's keys: it leaves the result below
                        }
                        $got = self::sm_keys_of($st, $real, $missing, $key);
                        $keys = is_array($got) ? $have + $got : null;
                        if (is_array($keys)) {
                            $cache[$name] = $keys;
                        }
                    } else {
                        // no server sort: every match's key, sorted here
                        $keys = self::sm_keys_of($st, $real, $uids, $key);
                        if (is_array($keys)) {
                            $order === 'DESC' ? arsort($keys) : asort($keys);
                            $uids = array_keys($keys);
                        }
                    }
                    if (is_array($keys)) {
                        $out[$name] = ['uids' => $uids, 'keys' => $keys];
                    }
                }

                return $out;
            };
            // real IMAP connects here when needed; the demo storage has no connection to make
            $got = $iid === 0 ? $this->sm_own(function () use ($run) { return !$this instanceof rcube_imap || $this->check_connection() ? $run($this) : []; })
                : $this->sm_on(self::sm_folder($iid), static function ($k) use ($run) { return $run($k); }, [], INF);
            $sets += (array) $got;
        }
        $drop = [];
        foreach ($by as $folders) {
            $drop = array_merge($drop, array_diff(array_keys($folders), array_keys($sets)));
        }
        if ($drop) {
            $this->sm_search_drop($drop);
        }
        if ($numeric) {
            $_SESSION['synapse_search_keys'] = ['sig' => $sig, 'keys' => $cache];
        }

        return $this->sm_search_req[$rk] = ['need' => $need, 'ids' => synapse_inbox::merge($sets, $need, $order === 'DESC'), 'count' => $this->search_set->count()];
    }

    /**
     * Folders whose sort keys could not be read in time (or whose server failed) leave the current search, so its total
     * always matches the rows that can be paged; their inbox is named as partly searched.
     */
    protected function sm_search_drop(array $names)
    {
        $keep = array_values(array_diff((array) $this->search_set->get_parameters('MAILBOX'), $names));
        $res = new rcube_result_multifolder($keep);
        foreach ($this->search_set->sets as $set) {
            if (!in_array($set->get_parameters('MAILBOX'), $names, true)) {
                $res->add($set);
            }
        }
        $this->set_search_set([$this->search_string, $res, $this->search_charset ?? null, $this->search_sort_field, true]);
        $_SESSION['search'] = $this->get_search_set();
        foreach ($names as $name) {
            $v = self::sm_parse($name);
            synapse_inbox::say_search($v ? $v[0] : 0, $v ? 'ib_search_partial' : 'ib_search_failed');
        }
    }

    /** One page of the current All inboxes search: the merged order cut to the page, then headers for those only */
    protected function sm_search_page($page, $size, $field, $order, $slice = 0)
    {
        if (method_exists($this, 'set_sort_order')) {
            $this->set_sort_order($field, $order);
        }
        $ids = array_slice($this->sm_search_order($page * $size, $field, $order)['ids'], ($page - 1) * $size, $size);
        $by = [];
        foreach ($ids as [$name, $uid]) {
            $by[$name][] = $uid;
        }
        $headers = [];
        foreach ($by as $name => $uids) {
            $headers[$name] = self::sm_parse($name) ? (array) $this->fetch_headers($name, $uids, false)
                : (array) $this->sm_own(function () use ($name, $uids) { return parent::fetch_headers($name, $uids, false); });
        }
        $out = [];
        foreach ($ids as [$name, $uid]) {
            if (isset($headers[$name][$uid])) {
                $out[] = $headers[$name][$uid];
            }
        }

        return $slice ? array_slice($out, -$slice, $slice) : $out;
    }

    /** Next/previous inside an All inboxes search: the ids in the same merged order as the pages */
    protected function sm_search_nav($folder, $sort_field, $sort_order)
    {
        if (rcmail::get_instance()->action !== 'pagenav' || !$this->sm_is_search()
            || ($folder !== $this->folder && !in_array($folder, (array) $this->search_set->get_parameters('MAILBOX'), true))) {
            return null;
        }
        $page = max(1, (int) ($_SESSION['page'] ?? 1));
        $o = $this->sm_search_order(($page + 1) * max(1, (int) $this->page_size), $sort_field, $sort_order);
        $res = new synapse_merged_index((array) $this->search_set->get_parameters('MAILBOX'));
        $res->set_ids(array_map(static function ($id) { return $id[1] . '-' . $id[0]; }, $o['ids']));
        $res->set_count($o['count']);
        $res->folder = $folder; // core asks for the plain uid of the message shown

        return $res;
    }

    /** Headers of another inbox's messages (an All inboxes search lists them) */
    public function fetch_headers($folder, $msgs, $sort = true, $force = false)
    {
        if ($v = self::sm_parse($folder)) {
            return self::sm_tag($v[0], $this->sm_on($folder, static function ($k, $r) use ($msgs, $sort, $force) { return $k->fetch_headers($r, $msgs, $sort, $force); }, [], INF));
        }

        return parent::fetch_headers($folder, $msgs, $sort, $force);
    }

    public function folder_status($folder = null, &$diff = [])
    {
        $folder = $this->sm_f($folder);
        if (self::sm_parse($folder)) {
            return (int) $this->sm_on($folder, static function ($k, $r) { return $k->folder_status($r); }, 0);
        }
        $status = parent::folder_status($folder, $diff);
        if ($this->sm_all($folder)) {
            foreach (array_keys(synapse_inbox::$others) as $iid) {
                $status |= $this->folder_status(self::sm_folder($iid));
            }
        }

        return $status;
    }

    /* ---------------- one message ---------------- */

    public function get_message_headers($uid, $folder = null, $force = false)
    {
        $folder = $this->sm_f($folder);
        if ($v = self::sm_parse($folder)) {
            $h = $this->sm_on($folder, static function ($k, $r) use ($uid, $force) { return $k->get_message_headers($uid, $r, $force); });

            return $h ? self::sm_tag($v[0], [$h])[0] : $h;
        }

        return parent::get_message_headers($uid, $folder, $force);
    }

    public function get_message($uid, $folder = null)
    {
        $folder = $this->sm_f($folder);
        if ($v = self::sm_parse($folder)) {
            $h = $this->sm_on($folder, static function ($k, $r) use ($uid) { return $k->get_message($uid, $r); });

            return $h ? self::sm_tag($v[0], [$h])[0] : $h;
        }

        return parent::get_message($uid, $folder);
    }

    public function get_message_part($uid, $part, $o_part = null, $print = null, $fp = null, $skip_charset_conv = false, $max_bytes = 0, $formatted = true)
    {
        if (self::sm_parse($this->folder)) {
            return $this->sm_on($this->folder, static function ($k) use ($uid, $part, $o_part, $print, $fp, $skip_charset_conv, $max_bytes, $formatted) {
                return $k->get_message_part($uid, $part, $o_part, $print, $fp, $skip_charset_conv, $max_bytes, $formatted);
            });
        }

        return parent::get_message_part($uid, $part, $o_part, $print, $fp, $skip_charset_conv, $max_bytes, $formatted);
    }

    public function get_raw_body($uid, $fp = null, $part = null)
    {
        return self::sm_parse($this->folder) ? $this->sm_on($this->folder, static function ($k) use ($uid, $fp, $part) { return $k->get_raw_body($uid, $fp, $part); })
            : parent::get_raw_body($uid, $fp, $part);
    }

    public function get_raw_headers($uid, $part = null)
    {
        return self::sm_parse($this->folder) ? $this->sm_on($this->folder, static function ($k) use ($uid, $part) { return $k->get_raw_headers($uid, $part); })
            : parent::get_raw_headers($uid, $part);
    }

    public function print_raw_body($uid, $formatted = true)
    {
        return self::sm_parse($this->folder) ? $this->sm_on($this->folder, static function ($k) use ($uid, $formatted) { return $k->print_raw_body($uid, $formatted); })
            : parent::print_raw_body($uid, $formatted);
    }

    public function index($folder = null, $sort_field = null, $sort_order = null, $no_threads = false, $no_search = false)
    {
        $folder = $this->sm_f($folder);
        if ($nav = $this->sm_nav($folder, $sort_field, $sort_order)) {
            return $nav;
        }
        if ($nav = $this->sm_search_nav($folder, $sort_field, $sort_order)) {
            return $nav;
        }
        if (self::sm_parse($folder)) {
            return $this->sm_on($folder, static function ($k, $r) use ($sort_field, $sort_order) { return $k->index($r, $sort_field, $sort_order, true, true); }, new rcube_result_index($folder));
        }

        return parent::index($folder, $sort_field, $sort_order, $no_threads, $no_search);
    }

    public function list_flags($folder, $uids, $mod_seq = null)
    {
        return self::sm_parse($folder) ? (array) $this->sm_on($folder, static function ($k, $r) use ($uids, $mod_seq) { return $k->list_flags($r, $uids, $mod_seq); }, [])
            : parent::list_flags($folder, $uids, $mod_seq);
    }

    /* ---------------- changes ---------------- */

    public function set_flag($uids, $flag, $folder = null, $skip_cache = false)
    {
        $this->sm_drop(); // the merged list sets (CE-001) may change
        $folder = $this->sm_f($folder);
        if (self::sm_parse($folder)) {
            return (bool) $this->sm_on($folder, static function ($k, $r) use ($uids, $flag) { return $k->set_flag($uids, $flag, $r); });
        }
        $ok = parent::set_flag($uids, $flag, $folder, $skip_cache);
        if ($uids === '*' && $this->sm_all($folder)) {
            // "mark all as read" in All inboxes
            foreach (array_keys(synapse_inbox::$others) as $iid) {
                $this->set_flag('*', $flag, self::sm_folder($iid));
            }
        }

        return $ok;
    }

    /** Within one other inbox only; its own Trash, Junk and Archive stand in for the own ones */
    public function move_message($uids, $to_mbox, $from_mbox = '')
    {
        $this->sm_drop(); // the merged list sets (CE-001) may change
        $from = $this->sm_f($from_mbox);
        $src = self::sm_parse($from);
        $dst = self::sm_parse($to_mbox);
        if (!$src && !$dst) {
            return parent::move_message($uids, $to_mbox, $from_mbox);
        }
        if ($src && !$dst) {
            $rcmail = rcmail::get_instance();
            foreach (['trash', 'junk', 'archive'] as $type) {
                if ($to_mbox !== '' && $to_mbox === $rcmail->config->get($type . '_mbox')) {
                    $dst = [$src[0], synapse_inbox::special_of($src[0], $this->sm_kid($src[0]), $type)];
                }
            }
        }
        if (!$src || !$dst || $src[0] !== $dst[0] || empty($dst[1])) {
            return false; // between two mail servers: not supported
        }

        return (bool) $this->sm_on($from, static function ($k, $r) use ($uids, $dst) { return $k->move_message($uids, $dst[1], $r); });
    }

    public function copy_message($uids, $to_mbox, $from_mbox = '')
    {
        $this->sm_drop(); // the merged list sets (CE-001) may change
        $src = self::sm_parse($this->sm_f($from_mbox));
        $dst = self::sm_parse($to_mbox);
        if (!$src && !$dst) {
            return parent::copy_message($uids, $to_mbox, $from_mbox);
        }

        return $src && $dst && $src[0] === $dst[0]
            && $this->sm_on($this->sm_f($from_mbox), static function ($k, $r) use ($uids, $dst) { return $k->copy_message($uids, $dst[1], $r); });
    }

    public function delete_message($uids, $folder = null)
    {
        $this->sm_drop(); // the merged list sets (CE-001) may change
        $folder = $this->sm_f($folder);

        return self::sm_parse($folder) ? (bool) $this->sm_on($folder, static function ($k, $r) use ($uids) { return $k->delete_message($uids, $r); })
            : parent::delete_message($uids, $folder);
    }

    public function expunge_message($uids, $folder = null, $clear_cache = true)
    {
        $this->sm_drop(); // the merged list sets (CE-001) may change
        $folder = $this->sm_f($folder);

        return self::sm_parse($folder) ? (bool) $this->sm_on($folder, static function ($k, $r) use ($uids) { return $k->expunge_message($uids, $r); })
            : parent::expunge_message($uids, $folder, $clear_cache);
    }

    /* ---------------- folder facts ---------------- */

    public function folder_exists($folder, $subscription = false)
    {
        return self::sm_parse($folder) ? (bool) $this->sm_on($folder, static function ($k, $r) { return $k->folder_exists($r); }) : parent::folder_exists($folder, $subscription);
    }

    public function folder_info($folder)
    {
        return self::sm_parse($folder) ? (array) $this->sm_on($folder, static function ($k, $r) { return $k->folder_info($r); }, []) : parent::folder_info($folder);
    }

    public function folder_data($folder)
    {
        return self::sm_parse($folder) ? (array) $this->sm_on($folder, static function ($k, $r) { return $k->folder_data($r); }, []) : parent::folder_data($folder);
    }

    public function folder_sync($folder)
    {
        return self::sm_parse($folder) ? true : parent::folder_sync($folder);
    }

    public function my_rights($folder)
    {
        return self::sm_parse($folder) ? $this->sm_on($folder, static function ($k, $r) { return $k->my_rights($r); }) : parent::my_rights($folder);
    }

    /**
     * For plugins that talk IMAP directly (list previews): $fn($connection, $real_folder) on the server of another
     * inbox's folder. Null when $folder is not such a folder or that inbox cannot be opened now.
     */
    public function sm_conn($folder, callable $fn)
    {
        return self::sm_parse($folder) ? $this->sm_on($folder, static function ($k, $r) use ($fn) {
            return isset($k->conn) && $k->conn instanceof rcube_imap_generic ? $fn($k->conn, $r) : null;
        }, null) : null;
    }
}

/** The merged All inboxes order for next and previous, with the merged message count */
class synapse_merged_index extends rcube_result_multifolder
{
    public function set_count($count)
    {
        $this->meta['count'] = (int) $count;
    }

    /** The merged order as "uid-folder" ids */
    public function set_ids(array $ids)
    {
        $this->index = array_values($ids);
    }
}

/** IMAP storage with All inboxes: put in place of rcube_imap by synapse_inbox::storage_init (storage_driver stays 'imap') */
class rcube_synapse extends rcube_imap
{
    use synapse_router;

    protected function sm_open($iid)
    {
        return synapse_inbox::kid_imap($iid);
    }
}

// the demo build: the same with the sample mailboxes
if (class_exists('rcube_demo')) {
    class rcube_demo_all extends rcube_demo
    {
        use synapse_router;

        protected function sm_open($iid)
        {
            $kid = new rcube_demo();
            $kid->dir = 'mail-studio';
            $kid->connect(synapse_demo::DEMO_EMAIL, synapse_demo::DEMO_EMAIL, (string) rcube::get_instance()->config->get('synapse_demo_pass', 'demo'));

            return $kid;
        }
    }
}
