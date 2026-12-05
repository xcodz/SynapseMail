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
 * What this host can do (CORE-013): one codebase, features switched on by the host's capabilities. Probes run at
 * most once a day (or when the admin asks) and are cached in synapse_cache. Features ask has(); the admin panel shows
 * the list with what each capability is needed for.
 */
class synapse_capabilities
{
    public const TTL = 86400;
    public const CACHE_KEY = 'cap:all';
    // feature => capabilities it needs
    public const FEATURES = [
        'updates' => ['sodium', 'zip'],
        'backups' => ['sqlite'],
        'sieve' => ['managesieve'],
        'carddav' => ['carddav'],
        'scheduled_tasks' => ['cron'],
        'mailbox_backups' => ['sodium'],
    ];
    public const LABELS = [
        'php' => 'PHP 8.1 or newer', 'sqlite' => 'SQLite 3.27 or newer', 'sodium' => 'Signatures and encryption (sodium)', 'zip' => 'Zip files (zip)',
        'intl' => 'International text (intl)', 'openssl' => 'Encryption (openssl)', 'gd' => 'Image thumbnails (gd)', 'fileinfo' => 'File types (fileinfo)',
        'docker' => 'Running in Docker', 'managesieve' => 'Server-side mail rules (ManageSieve, port 4190)',
        'carddav' => 'cPanel address books (CardDAV, port 2080)', 'cron' => 'Scheduled tasks (cron)',
    ];

    /** @return array name => ['ok' => bool, 'detail' => text]; network probes use $mail_host (the IMAP server) */
    public static function probe($pdo_sqlite_version, $mail_host, $cron_last = 0)
    {
        $c = [];
        $c['php'] = [version_compare(PHP_VERSION, '8.1.0', '>='), 'PHP ' . PHP_VERSION];
        $c['sqlite'] = [version_compare((string) $pdo_sqlite_version, '3.27.0', '>='), 'SQLite ' . ($pdo_sqlite_version ?: 'not found')];
        $c['sodium'] = [function_exists('sodium_crypto_sign_verify_detached'), ''];
        $c['zip'] = [class_exists('ZipArchive'), ''];
        foreach (['intl', 'openssl', 'gd', 'fileinfo'] as $ext) {
            $c[$ext] = [extension_loaded($ext), ''];
        }
        $c['docker'] = [is_file('/.dockerenv') || getenv('SYNAPSEMAIL_DOCKER') !== false, ''];
        $host = self::host($mail_host);
        foreach (['managesieve' => 4190, 'carddav' => 2080] as $name => $port) {
            $ok = false;
            if ($host !== '' && ($fp = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 3))) {
                fclose($fp);
                $ok = true;
            }
            $c[$name] = [$ok, $host !== '' ? ($ok ? "$host:$port answers" : "$host:$port does not answer") : 'no mail server set'];
        }
        $c['cron'] = [$cron_last > time() - 2 * 86400, $cron_last ? 'last run ' . gmdate('Y-m-d H:i', $cron_last) . ' UTC' : 'not set up'];
        $out = [];
        foreach ($c as $name => [$ok, $detail]) {
            $out[$name] = ['ok' => (bool) $ok, 'detail' => $detail];
        }

        return $out;
    }

    /** The cached capabilities (probed again when older than a day or when $fresh), with the time they were checked */
    public static function all($db, $fresh = false)
    {
        $cached = $fresh ? null : json_decode((string) synapse_cache::get($db, self::CACHE_KEY), true);
        if (is_array($cached) && isset($cached['caps'])) {
            return $cached;
        }
        $rc = rcube::get_instance();
        $sqlite = '';
        if (($db->db_provider ?? 'sqlite') === 'sqlite') {
            try {
                $res = $db->query('SELECT sqlite_version() AS v');
                $row = $res ? $db->fetch_assoc($res) : null;
                $sqlite = (string) ($row['v'] ?? '');
            } catch (\Throwable $e) {
                $sqlite = '';
            }
        }
        $imap = $rc->config->get('imap_host');
        $out = ['time' => time(), 'caps' => self::probe($sqlite, is_array($imap) ? (string) reset($imap) : (string) $imap, (int) synapse_core::setting('cron_last'))];
        if (($db->db_provider ?? 'sqlite') !== 'sqlite') {
            // another database (CORE-018): app backups are for SQLite; that database has its own backup tools
            $out['caps']['sqlite'] = ['ok' => false, 'detail' => 'the database is ' . $db->db_provider . ': back it up with its own tools'];
        }
        synapse_cache::set($db, self::CACHE_KEY, json_encode($out), self::TTL);

        return $out;
    }

    /** True when every capability a feature needs is there */
    public static function feature($db, $feature)
    {
        $caps = self::all($db)['caps'];
        foreach (self::FEATURES[$feature] ?? [$feature] as $need) {
            if (empty($caps[$need]['ok'])) {
                return false;
            }
        }

        return true;
    }

    /** Features that need a capability, for the admin list */
    public static function needed_by($cap)
    {
        $out = [];
        foreach (self::FEATURES as $feature => $needs) {
            if (in_array($cap, $needs, true)) {
                $out[] = str_replace('_', ' ', $feature);
            }
        }

        return $out;
    }

    /** Host name of a Roundcube server setting such as "ssl://mail.example.com:993" */
    public static function host($setting)
    {
        // %h, %d, %s and the like are filled in as Roundcube does for the sign-in
        $s = (string) $setting;
        if (strpos($s, '%') !== false && class_exists('rcube_utils')) {
            $s = (string) rcube_utils::parse_host($s);
        }
        $u = parse_url(strpos($s, '://') !== false ? $s : 'tcp://' . $s);

        return isset($u['host']) && preg_match('/^[A-Za-z0-9.-]{1,253}$|^\[?[0-9a-fA-F:.]+\]?$/', $u['host']) ? trim($u['host'], '[]') : '';
    }
}
