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
 * Search operators (CE-013). Roundcube's own parser (rcmail_action_mail_search::search_input) still reads the search
 * text, splits it, handles OR, "-" and quotes, and escapes every value. Through the "mail_search_option" hook (a small
 * SynapseMail change in program/actions/mail/search.php, see tools/roundcube-patches/) it asks here first for each
 * "name:value" token, so the operators below need no copy of Roundcube's code and Roundcube's own fixes keep arriving
 * with its upgrades. A token whose value is not valid (a date that does not exist, say) is left to Roundcube, which
 * then searches it as plain text: a typing mistake never becomes an IMAP error.
 *
 *   after:2026-01-31     SINCE that day                  on:2026-01-31   that day only (ON)
 *   until:2026-01-31     up to and including that day    older_than:30d / newer_than:2w (d, w, m, y)
 *   is:starred, is:unstarred, is:replied, is:unreplied   (aliases of flagged, unflagged, answered, unanswered)
 *   is:vip               mail from the user's VIP senders (synapse_vip, CE-006)
 *   has:attachment       mail with attachments; "-has:attachment" and has:noattachment now mean the opposite
 *   in:this, in:sub, in:all, in:inboxes   where to search (the search scope; "inboxes" = All inboxes, CE-004)
 */
class synapse_search
{
    /** @var string|null "has:attachment" criteria for the self test (the real ones come from Roundcube) */
    public static $attachment_criteria = null;

    /** Hook mail_search_option: one "name:value" token of the search text */
    public static function option_hook($args)
    {
        $result = self::criteria((string) ($args['option'] ?? ''), (string) ($args['value'] ?? ''));
        if ($result !== null) {
            $args['result'] = $result;
        }

        return $args;
    }

    /**
     * IMAP SEARCH criteria for an operator added or fixed here; null leaves the token to Roundcube (its own
     * operators, and values that are not valid); false makes the token plain text (a size Roundcube would misread). Each result is one criterion, so "-" and OR apply to all of it.
     */
    public static function criteria($option, $value, ?DateTimeImmutable $now = null)
    {
        $value = trim($value);
        switch (strtolower($option)) {
            case 'after':
                return ($d = self::day($value)) ? self::imap_day('SINCE', $d) : null;
            case 'on':
                return ($d = self::day($value)) ? self::imap_day('ON', $d) : null;
            case 'until':
                // inclusive: before the next day
                return ($d = self::day($value)) ? self::imap_day('BEFORE', $d->modify('+1 day')) : null;
            case 'older_than':
            case 'newer_than':
                if (!preg_match('/^([0-9]{1,4})([dwmy])$/i', $value, $m) || (int) $m[1] < 1) {
                    return null;
                }
                $day = ($now ?? new DateTimeImmutable('now'))->sub(new DateInterval('P' . (int) $m[1] . strtoupper($m[2])));
                // further back than IMAP dates go: from 1970 (Roundcube would otherwise send its own invalid date)
                $day = (int) $day->format('Y') < 1970 ? new DateTimeImmutable('1970-01-01T00:00:00Z') : $day;

                return self::imap_day(strtolower($option) === 'older_than' ? 'BEFORE' : 'SINCE', $day);
            case 'is':
                if (strtolower($value) === 'vip') {
                    // mail from the user's VIP senders (CE-006), in every inbox
                    $user = class_exists('rcmail', false) ? rcmail::get_instance()->user : null;

                    return synapse_vip::criteria(synapse_vip::$test_list ?? ($user && $user->ID ? synapse_vip::emails($user->ID) : []));
                }
                $map = ['starred' => 'FLAGGED', 'unstarred' => 'UNFLAGGED', 'replied' => 'ANSWERED', 'unreplied' => 'UNANSWERED'];

                return $map[strtolower($value)] ?? null;
            case 'has':
                $v = strtolower($value);
                if ($v !== 'attachment' && $v !== 'noattachment') {
                    return null;
                }
                // Roundcube's test is an OR chain followed by "NOT KEYWORD $HasNoAttachment": in brackets, so that
                // "-has:attachment" negates all of it instead of the OR chain only
                $test = '(' . trim(self::$attachment_criteria ?? rcmail_action_mail_index::search_has_attachment()) . ')';

                return $v === 'attachment' ? $test : 'NOT ' . $test;
            case 'in':
                // the scope is set before the search (scope()); as a criterion it matches every message
                return isset(self::SCOPES[strtolower($value)]) ? 'ALL' : null;
            case 'larger':
            case 'smaller':
                // review M-R4: a number with an optional K, M or G (and B), up to IMAP's 4 GB; anything else is plain
                // text, never a LARGER without a number or with a negative one (Roundcube's own reading)
                if (!preg_match('/^([0-9]{1,12}(?:\.[0-9]{1,3})?)\s*([kmg]?)b?$/i', $value, $m)) {
                    return false;
                }
                $n = (float) $m[1] * ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower($m[2])];

                return $n <= 4294967295 ? strtoupper($option) . ' ' . (int) floor($n) : false;
        }

        return null;
    }

    /** recent searches kept per user (CE-013): count and longest text */
    public const RECENT = 10;
    public const RECENT_LEN = 200;

    /**
     * Recent searches: the text of each search the user runs is kept in their preferences (the newest first, no
     * repeats, at most RECENT), and the mail page gets the list for the search bar's suggestions. Not the results.
     */
    public static function recent_start()
    {
        $rcmail = rcmail::get_instance();
        if ($rcmail->task !== 'mail' || !$rcmail->user || !$rcmail->user->ID) {
            return;
        }
        // this runs at plugin start, before core's token and AJAX checks: only the page's own search request (an AJAX call
        // with this session's request token) is recorded, never a link from another site (review M-R3)
        $own = !empty($rcmail->output) && !empty($rcmail->output->ajax_call) && $rcmail->check_request(rcube_utils::INPUT_GET);
        if ($rcmail->action === 'search' && !isset($_GET['_continue']) && $own) {
            $q = trim((string) rcube_utils::get_input_string('_q', rcube_utils::INPUT_GET, true));
            if ($q !== '' && mb_strlen($q) <= self::RECENT_LEN) {
                $list = self::recent_add((array) $rcmail->config->get('synapse_recent_searches', []), $q);
                if ($list !== (array) $rcmail->config->get('synapse_recent_searches', [])) {
                    $rcmail->user->save_prefs(['synapse_recent_searches' => $list]);
                }
            }
        }
        if (!empty($rcmail->output) && $rcmail->output->type === 'html') {
            // the server has a full-text index (a hint only): then the "can be slow" notice stays away (CE-013d)
            $rcmail->output->set_env('synapse_search_fuzzy', !empty($_SESSION['synapse_search_fuzzy']));
            $rcmail->output->set_env('synapse_recent_searches', array_values(array_filter((array) $rcmail->config->get('synapse_recent_searches', []), 'is_string')));
        }
    }

    /** $q first, without an earlier copy (case-insensitive), at most RECENT entries */
    public static function recent_add(array $list, $q)
    {
        $out = [$q];
        foreach ($list as $old) {
            if (is_string($old) && mb_strtolower($old) !== mb_strtolower($q) && count($out) < self::RECENT) {
                $out[] = $old;
            }
        }

        return $out;
    }

    /** POST plugin.synapse-search-recent (_clear=1): forget the recent searches */
    public static function action_recent()
    {
        $plugin = rcmail::get_instance()->plugins->get_plugin('synapse_core');
        $plugin->require_post();
        if (!empty($_POST['_clear'])) {
            rcmail::get_instance()->user->save_prefs(['synapse_recent_searches' => []]);
        }
        $plugin->json(['ok' => true]);
    }

    /** in: values and the search scope each one sets */
    public const SCOPES = ['this' => 'base', 'sub' => 'sub', 'all' => 'all', 'inboxes' => 'base'];

    /**
     * An in: token in the search text sets the search scope for this request, before Roundcube reads _scope. The last
     * one wins. in:inboxes searches the INBOX, which in All inboxes is every inbox's INBOX (CE-004). The text is split
     * the way Roundcube splits it, so "in:all" inside quotes is text, not a scope. A scope cannot be negated:
     * "-in:all" is read as "in:all" (as a negated criterion it would match nothing).
     */
    public static function scope()
    {
        $rcmail = rcmail::get_instance();
        $q = $_GET['_q'] ?? ''; // a string only (_q[]= would be an array)
        if ($rcmail->task !== 'mail' || $rcmail->action !== 'search' || !($s = self::scope_of(is_string($q) ? $q : ''))) {
            return;
        }
        if ($s['q'] !== null) {
            $_GET['_q'] = $s['q'];
        }
        $_GET['_scope'] = self::SCOPES[$s['in']];
        if ($s['in'] === 'inboxes') {
            $_GET['_mbox'] = 'INBOX';
        }
    }

    /** The last in: of a search text, and the text with "-in:" read as "in:" (null when unchanged); null without in: */
    public static function scope_of($q)
    {
        $parts = array_values(array_filter(rcube_utils::explode_quoted_string('\s+', $q), 'strlen'));
        $in = null;
        $negated = false;
        foreach ($parts as $i => $part) {
            if (preg_match('/^(-?)in:(this|sub|all|inboxes)$/i', $part, $m)) {
                $in = strtolower($m[2]);
                if ($m[1] === '-') {
                    $parts[$i] = substr($part, 1);
                    $negated = true;
                }
            }
        }

        return $in === null ? null : ['in' => $in, 'q' => $negated ? implode(' ', $parts) : null];
    }

    /**
     * Hook imap_search_before: "All folders" leaves out Trash and Junk and their subfolders (CE-013), as the search
     * panel says. Roundcube's own search of several folders; All inboxes does the same in its router.
     */
    public static function search_before($args)
    {
        self::note_fuzzy(rcmail::get_instance()->storage);
        if (is_array($args['folder'] ?? null) && count($args['folder']) > 1 && self::all_scope()) {
            $rcmail = rcmail::get_instance();
            $args['folder'] = self::without_bins($args['folder'], [$rcmail->config->get('trash_mbox'), $rcmail->config->get('junk_mbox')]);
        }

        return $args;
    }

    /**
     * SEARCH=FUZZY (RFC 6203) is the only standard sign that an IMAP server searches message text through an index.
     * It is read at sign-in and on each search, and kept in the session for the mail page; it is a hint, not a
     * promise (a server may index without saying so, or say so and still be slow).
     */
    public static function note_fuzzy($storage)
    {
        if ($storage instanceof rcube_imap && $storage->is_connected()) {
            $_SESSION['synapse_search_fuzzy'] = (bool) $storage->get_capability('SEARCH=FUZZY');
        }
    }

    /** Hook login_after: the own server's text-search hint, while the sign-in connection is open */
    public static function login_after($args)
    {
        self::note_fuzzy(rcmail::get_instance()->get_storage());

        return $args;
    }

    /** This request is a search of all folders */
    public static function all_scope()
    {
        return rcmail::get_instance()->action === 'search' && rcube_utils::get_input_string('_scope', rcube_utils::INPUT_GET) === 'all';
    }

    /** The folders that are not one of $bins (Trash, Junk) or below one of them */
    public static function without_bins(array $folders, array $bins)
    {
        $bins = array_values(array_filter($bins, static function ($b) { return is_string($b) && $b !== ''; }));

        return array_values(array_filter($folders, static function ($f) use ($bins) {
            foreach ($bins as $b) {
                if ($f === $b || strncmp((string) $f, $b . '/', strlen($b) + 1) === 0 || strncmp((string) $f, $b . '.', strlen($b) + 1) === 0) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** "<keyword> 31-Jan-2026" for a day IMAP servers accept (years 1970 to 9999), or null: then the token is plain text */
    private static function imap_day($keyword, DateTimeImmutable $day)
    {
        $year = (int) $day->format('Y');

        return $year >= 1970 && $year <= 9999 ? $keyword . ' ' . $day->format('j-M-Y') : null;
    }

    /** A real calendar day written as 2026-01-31 or 2026/1/31, at midnight UTC (IMAP dates have no time), or null */
    private static function day($value)
    {
        if (!preg_match('~^([0-9]{4})[-/]([0-9]{1,2})[-/]([0-9]{1,2})$~', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return new DateTimeImmutable(sprintf('%04d-%02d-%02dT00:00:00Z', $m[1], $m[2], $m[3]));
    }
}
