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

require_once __DIR__ . '/synapse_sendas.php';
require_once __DIR__ . '/synapse_mailbackup.php';

/**
 * Mailbox backups (CE-015 part b): how the server reads each mailbox while its user is signed out.
 *
 * Every mailbox gets one route, chosen automatically in this order:
 *   R1  files on this server: SynapseMail runs in the same cPanel account as the mail (~/mail/<domain>/<user>)
 *   R2  a master login of the mail server (Dovecot "user*master", or SASL PLAIN with an authorization id)
 *   R3  the mailbox password: entered by the admin, or stored by the user who includes their mailbox
 *   R4  while its user is signed in (no stored secret)
 *
 * Mail servers are defined by the admin: TLS always, the certificate checked, the address pinned to the checked IP.
 * A private or local address is used only when the admin allows it for that server. Master passwords are sealed for
 * "b2:server:<id>" and mailbox passwords for "b2:mbox:<id>" (both in synapse_keys::locations()). Other inboxes that
 * users add are not backed up: only the mailboxes in this list.
 */
class synapse_mailroutes
{
    public const ROUTES = [
        'R1' => 'Files on this server',
        'R2' => 'Master login',
        'R3' => 'Mailbox password',
        'R4' => 'While signed in',
    ];
    public const MASTER_MODES = [
        '' => 'No master login',
        'dovecot' => 'Dovecot master user (address*master)',
        'authzid' => 'SASL PLAIN with an authorization id',
    ];
    /** seconds for a connection to a mail server */
    public const TIMEOUT = 10;
    /** seconds for one reply: a mail server slows down sign-ins after failed ones (Dovecot up to 15 s) */
    public const REPLY_TIMEOUT = 20;
    private const COUNT_MAX = 100000;

    /** tests: a database (rcube_db-like), a key ring, the account home for R1, and TLS options (a test CA) */
    public static $test_db = null;
    public static $test_ring = null;
    public static $test_home = null;
    public static $test_ssl = [];

    /* ---------------- database ---------------- */

    private static function db()
    {
        return self::$test_db ?? rcube::get_instance()->get_dbh();
    }

    private static function t($name)
    {
        return self::db()->table_name($name, true);
    }

    /** @return array rows (empty on an error: a database that is not migrated yet has no table) */
    private static function rows($sql, ...$args)
    {
        $db = self::db();
        try {
            $res = $db->query($sql, ...$args);
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        while ($res && ($r = $db->fetch_assoc($res))) {
            $out[] = $r;
        }

        return $out;
    }

    /** @return int changed rows, or -1 on an error */
    private static function exec($sql, ...$args)
    {
        $db = self::db();
        try {
            $res = $db->query($sql, ...$args);
        } catch (Throwable $e) {
            return -1;
        }

        return $res ? (int) $db->affected_rows($res) : -1;
    }

    private static function seal($plain, $context)
    {
        return $plain === '' ? '' : synapse_secret::seal($plain, $context, self::$test_ring);
    }

    private static function open($sealed, $context)
    {
        return (string) $sealed === '' ? null : synapse_secret::open($sealed, $context, self::$test_ring);
    }

    /* ---------------- mail servers ---------------- */

    /** @return array id => server row (the sealed master password stays sealed) */
    public static function servers()
    {
        $out = [];
        foreach (self::rows('SELECT * FROM ' . self::t('synapse_b2_servers') . ' ORDER BY `id`') as $r) {
            $r['id'] = (int) $r['id'];
            $r['port'] = (int) $r['port'];
            $r['private_ok'] = (int) $r['private_ok'];
            $out[$r['id']] = $r;
        }

        return $out;
    }

    public static function server($id)
    {
        return self::servers()[(int) $id] ?? null;
    }

    public static function master_password(array $s)
    {
        return self::open($s['master_password'] ?? '', 'b2:server:' . $s['id']);
    }

    /** A domain name by its form (letters, digits, dashes, dots between labels); nothing is looked up */
    public static function domain_ok($d)
    {
        return (bool) preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', (string) $d);
    }

    /** Domains as a list: lower case, ASCII (IDN), no duplicates */
    public static function domain_list($text)
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim((string) $text))) as $d) {
            if ($d !== '') {
                $out[] = class_exists('rcube_utils') ? rcube_utils::idn_to_ascii($d) : $d;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * What the admin entered for a mail server, cleaned; errors by field. An empty master password keeps the stored
     * one (same server, same master user).
     *
     * @return array [row, master password or null, test mailbox, errors]
     */
    public static function clean_server(array $in, ?array $old = null)
    {
        $err = [];
        $r = ['id' => (int) ($old['id'] ?? 0)];
        $r['private_ok'] = !empty($in['private_ok']) ? 1 : 0;
        $r['host'] = strtolower(trim((string) ($in['host'] ?? '')));
        $host = class_exists('rcube_utils') ? rcube_utils::idn_to_ascii($r['host']) : $r['host'];
        $name_ok = filter_var($host, FILTER_VALIDATE_IP) || synapse_sendas::valid_host($host)
            || ($r['private_ok'] && preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host));
        if (!$name_ok) {
            $err['host'] = !$r['private_ok'] && self::domain_ok($host . '.x') ? $r['host'] . ' is a private or local name. If this mail server is on your own network, tick "Private or local address" for it.'
                : 'Enter the host name of the IMAP server, for example mail.example.com.';
        }
        $r['security'] = ($in['security'] ?? '') === 'starttls' ? 'starttls' : 'ssl';
        $port = trim((string) ($in['port'] ?? ''));
        $r['port'] = $port === '' ? ($r['security'] === 'ssl' ? 993 : 143) : (int) $port;
        if (($port !== '' && !ctype_digit($port)) || $r['port'] < 1 || $r['port'] > 65535) {
            $err['port'] = 'The port is a number from 1 to 65535 (993 with TLS, 143 with STARTTLS).';
        }
        $r['name'] = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string) ($in['name'] ?? '')));
        $r['name'] = mb_substr($r['name'] !== '' ? $r['name'] : $r['host'], 0, 64);
        $domains = self::domain_list($in['domains'] ?? '');
        foreach ($domains as $d) {
            if (!self::domain_ok($d)) {
                $err['domains'] = '"' . $d . '" is not a domain name. Separate domains with commas or spaces.';
                break;
            }
        }
        if (count($domains) > 200) {
            $err['domains'] = 'Enter at most 200 domains.';
        }
        $r['domains'] = implode(', ', $domains);
        $mode = (string) ($in['master_mode'] ?? '');
        $r['master_mode'] = isset(self::MASTER_MODES[$mode]) ? $mode : '';
        $r['master_user'] = $r['master_mode'] === '' ? '' : trim((string) ($in['master_user'] ?? ''));
        $pw = (string) ($in['master_password'] ?? '');
        $test = strtolower(trim((string) ($in['test_mailbox'] ?? '')));
        if ($r['master_mode'] !== '') {
            if ($r['master_user'] === '' || strlen($r['master_user']) > 255 || preg_match('/[\x00-\x20\x7f*]/', $r['master_user'])) {
                $err['master_user'] = 'Enter the master user name (no spaces and no "*").';
            }
            $same = $old && $old['master_mode'] !== '' && $old['master_user'] === $r['master_user'] && $old['master_password'] !== '';
            if ($pw === '' && !$same) {
                $err['master_password'] = 'Enter the master password.';
            }
            if ($test === '' || self::clean_address($test) === null) {
                $err['test_mailbox'] = 'Enter one mailbox on this server, to test the master login with it.';
            }
        }
        if (strlen($pw) > 1024 || preg_match('/[\x00\r\n]/', $pw)) {
            $err['master_password'] = 'The master password is too long or has line breaks.';
        }
        foreach (self::servers() as $s) {
            if ($s['id'] !== $r['id'] && $s['host'] === $r['host'] && $s['port'] === $r['port']) {
                $err['host'] = 'This server is already in the list.';
            }
        }

        return [$r, $r['master_mode'] === '' ? null : ($pw === '' ? false : $pw), $test, $err];
    }

    /**
     * Tests a server as entered: TLS and the certificate, and with a master login a sign-in to one mailbox. Saves it
     * only when the test passed.
     *
     * @param string|false|null $master_pw new master password, false = keep the stored one, null = no master login
     * @return array ['ok', 'error', 'text', 'id']
     */
    public static function save_server(array $r, $master_pw, $test_mailbox, ?array $old = null)
    {
        if ($master_pw === false) {
            $master_pw = $old ? self::master_password($old) : null;
            if ($master_pw === null) {
                return ['ok' => false, 'error' => 'The stored master password cannot be read on this server. Enter it again.'];
            }
        }
        $t = $master_pw === null ? self::tls_check($r) : self::test_signin($r, self::login_for($test_mailbox), ['master' => $master_pw]);
        if (!$t['ok']) {
            return ['ok' => false, 'error' => $t['text']];
        }
        $now = time();
        $tbl = self::t('synapse_b2_servers');
        if ($r['id']) {
            $n = self::exec("UPDATE {$tbl} SET `name` = ?, `host` = ?, `port` = ?, `security` = ?, `domains` = ?, `private_ok` = ?, `master_mode` = ?, `master_user` = ?, `tested_at` = ? WHERE `id` = ?",
                $r['name'], $r['host'], $r['port'], $r['security'], $r['domains'], $r['private_ok'], $r['master_mode'], $r['master_user'], $now, $r['id']);
            $id = $n >= 0 ? $r['id'] : 0;
        } else {
            $n = self::exec("INSERT INTO {$tbl} (`name`, `host`, `port`, `security`, `domains`, `private_ok`, `master_mode`, `master_user`, `master_password`, `created_at`, `tested_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?)",
                $r['name'], $r['host'], $r['port'], $r['security'], $r['domains'], $r['private_ok'], $r['master_mode'], $r['master_user'], $now, $now);
            $row = self::rows("SELECT `id` FROM {$tbl} WHERE `host` = ? AND `port` = ? ORDER BY `id` DESC", $r['host'], $r['port']);
            $id = $n > 0 && $row ? (int) $row[0]['id'] : 0;
        }
        if (!$id) {
            return ['ok' => false, 'error' => 'The server could not be saved (database error).'];
        }
        self::exec("UPDATE {$tbl} SET `master_password` = ? WHERE `id` = ?", $master_pw === null ? '' : self::seal($master_pw, 'b2:server:' . $id), $id);

        return ['ok' => true, 'error' => '', 'text' => $t['text'], 'id' => $id];
    }

    public static function delete_server($id)
    {
        return self::exec('DELETE FROM ' . self::t('synapse_b2_servers') . ' WHERE `id` = ?', (int) $id) > 0;
    }

    /** The server of an address: the first one that lists its domain, else the first one without a domain list */
    public static function server_for($address, array $servers)
    {
        $domain = strtolower((string) substr(strrchr((string) $address, '@'), 1));
        $any = null;
        foreach ($servers as $s) {
            $list = self::domain_list($s['domains']);
            if (in_array($domain, $list, true)) {
                return $s;
            }
            if (!$list && $any === null) {
                $any = $s;
            }
        }

        return $any;
    }

    /* ---------------- connections ---------------- */

    /**
     * The server's addresses. A public server must resolve to public addresses only (the same guard as Send As); a
     * server the admin marked private may also use a local name (localhost, a name on the own network).
     *
     * @return array|string list of IPs, or an error key
     */
    private static function resolve(array $s)
    {
        if (!$s['private_ok'] || filter_var($s['host'], FILTER_VALIDATE_IP) || synapse_sendas::valid_host($s['host'])) {
            return synapse_sendas::resolve($s['host'], (bool) $s['private_ok']);
        }
        $ips = @gethostbynamel(rcube_utils::idn_to_ascii($s['host']));

        return $ips ?: 'nohost';
    }

    private static function ssl_options(array $s, $verify)
    {
        return ['peer_name' => rcube_utils::idn_to_ascii($s['host']), 'verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => false,
            'SNI_enabled' => true] + self::$test_ssl;
    }

    /**
     * TLS to the server without signing in: the address is allowed, the port answers, TLS works and the certificate
     * is valid for the host name.
     *
     * @return array ['ok', 'text', 'ip']
     */
    public static function tls_check(array $s)
    {
        $ips = self::resolve($s);
        if (is_string($ips)) {
            return ['ok' => false, 'text' => self::address_text($ips, $s)];
        }
        $ip = $ips[0];
        $state = self::tls_open($ip, $s, true, $greeting);
        if ($state === 'ok') {
            return ['ok' => true, 'text' => 'TLS works and the certificate is valid for ' . $s['host'] . '.', 'ip' => $ip];
        }
        if ($state === 'tlsfail') {
            // read the certificate without trusting it, only to say what is wrong with it
            $names = [];
            $why = self::tls_open($ip, $s, false, $greeting, $names);
            if ($why === 'ok') {
                $match = false;
                foreach ($names as $n) {
                    $match = $match || synapse_sendas::name_match(strtolower($s['host']), $n);
                }
                $state = $match ? 'certbad' : 'certname';
            }
        }

        return ['ok' => false, 'text' => self::tls_text($state, $s, $names ?? [])];
    }

    /** @return string ok, unreachable, notimap, notls, tlsfail; with $verify false, $names gets the certificate's names */
    private static function tls_open($ip, array $s, $verify, &$greeting, &$names = [])
    {
        $addr = strpos($ip, ':') !== false ? "[{$ip}]" : $ip;
        $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => !$verify] + self::ssl_options($s, $verify)]);
        $fp = @stream_socket_client("tcp://{$addr}:{$s['port']}", $no, $str, self::TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return 'unreachable';
        }
        stream_set_timeout($fp, self::TIMEOUT);
        $close = static function ($state) use ($fp) {
            fclose($fp);

            return $state;
        };
        if ($s['security'] === 'starttls') {
            $greeting = (string) fgets($fp, 1024);
            if (!preg_match('/^\* (OK|PREAUTH)/i', $greeting)) {
                return $close('notimap');
            }
            fwrite($fp, "S1 STARTTLS\r\n");
            do {
                $line = (string) fgets($fp, 1024);
            } while ($line !== '' && strpos($line, 'S1 ') !== 0);
            if (stripos($line, 'S1 OK') !== 0) {
                return $close('notls');
            }
        }
        $method = STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
        if (!@stream_socket_enable_crypto($fp, true, $method)) {
            return $close('tlsfail');
        }
        if (!$verify) {
            $cert = stream_context_get_params($fp)['options']['ssl']['peer_certificate'] ?? null;
            $info = $cert ? openssl_x509_parse($cert) : null;
            foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $n) {
                if (stripos(trim($n), 'DNS:') === 0) {
                    $names[] = strtolower(substr(trim($n), 4));
                }
            }
            if (!$names && !empty($info['subject']['CN'])) {
                $names[] = strtolower((string) $info['subject']['CN']);
            }
        }
        if ($s['security'] === 'ssl') {
            $greeting = (string) fgets($fp, 1024);
            if (!preg_match('/^\* (OK|PREAUTH)/i', $greeting)) {
                return $close('notimap');
            }
        }

        return $close('ok');
    }

    private static function address_text($key, array $s)
    {
        if ($key === 'host' && !$s['private_ok'] && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $s['host'])) {
            $key = 'blocked'; // localhost, a name of the own network
        }

        return [
            'host' => 'The host name "' . $s['host'] . '" is not valid.',
            'nohost' => 'The host name "' . $s['host'] . '" does not resolve to an address.',
            'blocked' => $s['host'] . ' is a private or local address. If this mail server is on your own network, tick "Private or local address" for it.',
        ][$key] ?? 'The address of ' . $s['host'] . ' cannot be used.';
    }

    private static function tls_text($state, array $s, array $names)
    {
        $where = $s['host'] . ':' . $s['port'];
        $names = array_slice(array_values(array_filter($names, static function ($n) { return strpos($n, '*') === false; })), 0, 3);

        return [
            'unreachable' => 'No connection to ' . $where . ' (refused or timed out).',
            'notimap' => $where . ' does not answer like an IMAP server.',
            'notls' => $where . ' does not offer STARTTLS. Use port 993 with TLS.',
            'tlsfail' => 'TLS to ' . $where . ' failed. Port 993 uses TLS from the start, port 143 uses STARTTLS.',
            'certname' => 'The certificate of ' . $where . ' is for other names' . ($names ? ' (' . implode(', ', $names) . ')' : '') . '. Use the name it is for as the host.',
            'certbad' => 'The certificate of ' . $where . ' is not trusted (self-signed, expired, or from an unknown authority).',
        ][$state] ?? 'The connection to ' . $where . ' failed.';
    }

    /**
     * Signs in to a mailbox on a server: with ['password' => mailbox password] (R3), or ['master' => master password]
     * (R2; the server's master mode and user decide how).
     *
     * @return array [rcube_imap_generic|null, error text]
     */
    public static function imap_open(array $s, $login, array $auth)
    {
        $ips = self::resolve($s);
        if (is_string($ips)) {
            return [null, self::address_text($ips, $s)];
        }
        $ip = $ips[0];
        $o = ['port' => (int) $s['port'], 'ssl_mode' => $s['security'] === 'starttls' ? 'tls' : 'ssl', 'timeout' => self::REPLY_TIMEOUT,
            'socket_options' => ['ssl' => self::ssl_options($s, true)]];
        $user = (string) $login;
        $pass = (string) ($auth['password'] ?? '');
        $master = isset($auth['master']);
        if ($master) {
            $pass = (string) $auth['master'];
            if ($s['master_mode'] === 'dovecot') {
                $user = $login . '*' . $s['master_user'];
            } else {
                $o += ['auth_type' => 'PLAIN', 'auth_cid' => $s['master_user'], 'auth_pw' => $pass];
            }
        }
        $c = new rcube_imap_generic();
        $ok = @$c->connect(strpos($ip, ':') !== false ? "[{$ip}]" : $ip, $user, $pass, $o);
        if ($ok) {
            return [$c, ''];
        }
        $error = trim(preg_replace('/\s+/', ' ', (string) $c->error));
        // refused: the server answered NO (with or without AUTHENTICATIONFAILED); no answer is not a refusal
        $refused = $c->errornum === rcube_imap_generic::ERROR_NO || in_array($c->resultcode, ['AUTHENTICATIONFAILED', 'AUTHORIZATIONFAILED'], true);
        $silent = $error === '' || preg_match('/^(AUTHENTICATE \S+|LOGIN): ?$|Connection error$/', $error);
        $c->closeConnection();
        if ($refused) {
            return [null, $master
                ? 'The server refused the master login for ' . $login . '. Check the master user and password, and that the mailbox exists.'
                : 'The server refused the password for ' . $login . '.'];
        }
        if ($silent) {
            return [null, $s['host'] . ' did not answer the sign-in within ' . self::REPLY_TIMEOUT . ' s. Mail servers slow down sign-ins after failed ones: try again in a minute.'];
        }
        $t = self::tls_check($s);

        return [null, $t['ok'] ? 'Signing in to ' . $s['host'] . ' failed: ' . mb_substr($error, 0, 160) : $t['text']];
    }

    /**
     * Signs in and opens INBOX read-only (EXAMINE), so the test proves read access without changing anything.
     *
     * @return array ['ok', 'text']
     */
    public static function test_signin(array $s, $login, array $auth)
    {
        [$c, $error] = self::imap_open($s, $login, $auth);
        if (!$c) {
            return ['ok' => false, 'text' => $error];
        }
        $st = $c->status('INBOX', ['MESSAGES']);
        $ex = $c->execute('EXAMINE', ['INBOX']);
        $c->closeConnection();
        if (!is_array($st) || !is_array($ex) || $ex[0] !== rcube_imap_generic::ERROR_OK) {
            return ['ok' => false, 'text' => 'Signed in to ' . $login . ', but INBOX could not be opened for reading.'];
        }
        $n = (int) ($st['MESSAGES'] ?? 0);

        return ['ok' => true, 'text' => 'Signed in and read INBOX (' . number_format($n) . ' message' . ($n === 1 ? '' : 's') . ').'];
    }

    /* ---------------- R1: files on this server (cPanel) ---------------- */

    /** The hosting account's home (/home/<user>), when SynapseMail is installed inside one */
    public static function home()
    {
        if (self::$test_home !== null) {
            return self::$test_home;
        }
        $path = str_replace('\\', '/', defined('INSTALL_PATH') ? INSTALL_PATH : __DIR__);

        return preg_match('#^(/home\d*/[^/]+)/#', $path, $m) ? $m[1] : null;
    }

    /** The Maildir of an address in this account (~/mail/<domain>/<user>), when it is there and readable */
    public static function maildir($address)
    {
        $home = self::home();
        if ($home === null || ($address = self::clean_address($address)) === null) {
            return null;
        }
        [$local, $domain] = explode('@', $address, 2);
        if (!preg_match('/^[a-z0-9!#$%&\'*+=?^_`{|}~-]+(\.[a-z0-9!#$%&\'*+=?^_`{|}~-]+)*$/', $local) || !self::domain_ok($domain)) {
            return null;
        }
        $dir = "{$home}/mail/{$domain}/{$local}";

        return @is_dir("{$dir}/cur") && @is_dir("{$dir}/new") && @is_readable("{$dir}/cur") && @is_readable("{$dir}/new") ? $dir : null;
    }

    /** Reads the Maildir: counts INBOX and the folders, and opens one message */
    public static function maildir_test($dir)
    {
        $n = 0;
        $file = null;
        foreach (['cur', 'new'] as $sub) {
            $h = @opendir("{$dir}/{$sub}");
            if (!$h) {
                return ['ok' => false, 'text' => 'The mail files of this mailbox cannot be read (' . $sub . '/).'];
            }
            while (($e = readdir($h)) !== false && $n < self::COUNT_MAX) {
                if ($e[0] !== '.') {
                    $n++;
                    $file = $file ?? "{$dir}/{$sub}/{$e}";
                }
            }
            closedir($h);
        }
        if ($file !== null) {
            $fp = @fopen($file, 'rb');
            $ok = $fp && fread($fp, 1) !== false;
            $fp && fclose($fp);
            if (!$ok) {
                return ['ok' => false, 'text' => 'The mail files are listed but cannot be opened. Check their owner and permissions.'];
            }
        }
        $folders = 0;
        foreach ((array) @scandir($dir) as $e) {
            $folders += is_string($e) && $e !== '.' && $e !== '..' && $e[0] === '.' && @is_dir("{$dir}/{$e}/cur") ? 1 : 0;
        }

        return ['ok' => true, 'text' => 'Read the mail files: INBOX has ' . ($n >= self::COUNT_MAX ? 'over ' : '') . number_format($n) . ' message' . ($n === 1 ? '' : 's')
            . ', and ' . $folders . ' other folder' . ($folders === 1 ? '' : 's') . '.'];
    }

    /* ---------------- the mailbox list ---------------- */

    /** A mailbox address: lower case, ASCII domain, at most 191 characters; null when it is not one */
    public static function clean_address($a)
    {
        $a = strtolower(trim((string) $a));
        if (strpos($a, '@') === false) {
            return null;
        }
        [$local, $domain] = explode('@', $a, 2);
        $domain = class_exists('rcube_utils') ? rcube_utils::idn_to_ascii($domain) : $domain;
        $a = $local . '@' . $domain;
        $ok = class_exists('rcube', false) ? rcube_utils::check_email($a, false) : (bool) filter_var($a, FILTER_VALIDATE_EMAIL);

        return $ok && strlen($a) <= 191 && $local !== '' && !preg_match('/[\x00-\x20\x7f]/', $a) ? $a : null;
    }

    /** The sign-in name for a mailbox added by address: the address itself */
    private static function login_for($address)
    {
        return (string) $address;
    }

    /**
     * Adds the mailboxes of users who signed in and are not in the list yet (included, route chosen automatically).
     * The address is the sign-in name when it is one, else the user's identity (shown as such in the admin list).
     *
     * @return int how many were added
     */
    public static function sync_users()
    {
        $users = self::t('users');
        $ids = self::t('identities');
        $rows = self::rows("SELECT u.`user_id`, u.`username`, (SELECT i.`email` FROM {$ids} i WHERE i.`user_id` = u.`user_id` AND i.`del` = 0"
            . " ORDER BY i.`standard` DESC, i.`identity_id` LIMIT 1) AS email FROM {$users} u");
        if (!$rows) {
            $rows = self::rows("SELECT `user_id`, `username`, '' AS email FROM {$users}");
        }
        $known = [];
        foreach (self::rows('SELECT `address`, `user_id` FROM ' . self::t('synapse_b2_mailboxes')) as $r) {
            $known[$r['address']] = (int) $r['user_id'];
        }
        $added = 0;
        foreach ($rows as $u) {
            if (($ua = self::user_address($u['username'], $u['email'])) === null) {
                continue;
            }
            [$address, $source] = $ua;
            if (!array_key_exists($address, $known)) {
                $added += self::add_mailbox($address, (string) $u['username'], $source, (int) $u['user_id']) ? 1 : 0;
                $known[$address] = (int) $u['user_id'];
            } elseif ($known[$address] === 0 && $source === 'user') {
                // added by hand before its user signed in with that very address: now R4 can serve it too. An address
                // from an identity never links a row (review b-R1).
                self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . ' SET `user_id` = ? WHERE `address` = ? AND `user_id` = 0', (int) $u['user_id'], $address);
                $known[$address] = (int) $u['user_id'];
            } elseif ($source === 'user' && $known[$address] !== (int) $u['user_id'] && ($mb = self::mailbox_by_address($address)) && self::take_back($mb, $u['user_id'], $u['username'])) {
                $known[$address] = (int) $u['user_id']; // b-R2: the real owner takes a row made from someone's identity
            }
        }

        return $added;
    }

    /**
     * @param string $source admin (added by hand), user (its sign-in name is the address), identity (address from the
     *                       user's identity; the login stays the real sign-in name)
     * @return int new id, 0 when it is already in the list or the address is not valid
     */
    public static function add_mailbox($address, $login = '', $source = 'admin', $user_id = 0)
    {
        if (($address = self::clean_address($address)) === null) {
            return 0;
        }
        $login = trim((string) $login);
        $tbl = self::t('synapse_b2_mailboxes');
        $n = self::exec("INSERT INTO {$tbl} (`address`, `login`, `user_id`, `source`, `included`, `password`, `password_by`, `route`, `tested_at`, `test_result`, `last_run`, `last_result`, `created_at`)"
            . " VALUES (?, ?, ?, ?, 1, '', '', '', 0, '', 0, '', ?)", $address, $login !== '' ? mb_substr($login, 0, 255) : $address, (int) $user_id,
            in_array($source, ['user', 'identity'], true) ? $source : 'admin', time());
        $row = $n > 0 ? self::rows("SELECT `id` FROM {$tbl} WHERE `address` = ?", $address) : [];

        return $row ? (int) $row[0]['id'] : 0;
    }

    public static function mailbox($id)
    {
        $r = self::rows('SELECT * FROM ' . self::t('synapse_b2_mailboxes') . ' WHERE `id` = ?', (int) $id);

        return $r ? self::typed($r[0]) : null;
    }

    public static function mailbox_by_address($address)
    {
        $address = self::clean_address($address);
        $r = $address !== null ? self::rows('SELECT * FROM ' . self::t('synapse_b2_mailboxes') . ' WHERE `address` = ?', $address) : [];

        return $r ? self::typed($r[0]) : null;
    }

    private static function typed(array $r)
    {
        foreach (['id', 'user_id', 'included', 'tested_at', 'last_run', 'created_at'] as $k) {
            $r[$k] = (int) $r[$k];
        }

        return $r;
    }

    /**
     * The list for the admin page: every mailbox (or one user's) with its route (R1 to R4, or '' when none fits) and its
     * server. Sealed passwords are not returned, only whether one is stored.
     */
    public static function mailboxes($user_id = null)
    {
        $servers = self::servers();
        $out = [];
        $rows = $user_id === null ? self::rows('SELECT * FROM ' . self::t('synapse_b2_mailboxes') . ' ORDER BY `address`')
            : self::rows('SELECT * FROM ' . self::t('synapse_b2_mailboxes') . ' WHERE `user_id` = ? ORDER BY `address`', (int) $user_id);
        foreach ($rows as $r) {
            $r = self::typed($r);
            $route = self::route($r, $servers);
            $r['has_password'] = $r['password'] !== '';
            unset($r['password']);
            $out[$r['id']] = $r + ['effective' => $route['route'], 'server' => $route['server'], 'why' => $route['why']];
        }

        return $out;
    }

    /**
     * Which route reads this mailbox now: R1 when its files are here, else R2 when its server has a master login,
     * else R3 when a password is stored, else R4 when its user signs in to SynapseMail.
     *
     * @return array ['route', 'server' => row or null, 'why' => what is missing when there is no route]
     */
    public static function route(array $mb, array $servers)
    {
        if (self::maildir($mb['address']) !== null) {
            return ['route' => 'R1', 'server' => null, 'why' => ''];
        }
        $s = self::server_for($mb['address'], $servers);
        if ($s && $s['master_mode'] !== '' && $s['master_password'] !== '') {
            return ['route' => 'R2', 'server' => $s, 'why' => ''];
        }
        if ($s && (string) ($mb['password'] ?? '') !== '') {
            return ['route' => 'R3', 'server' => $s, 'why' => ''];
        }
        if ((int) $mb['user_id'] > 0) {
            return ['route' => 'R4', 'server' => $s, 'why' => ''];
        }

        return ['route' => '', 'server' => $s, 'why' => $s
            ? 'Enter its password, or add a master login to ' . $s['name'] . '.'
            : 'Add the mail server of ' . substr(strrchr($mb['address'], '@'), 1) . ', or wait until the user signs in.'];
    }

    /** The included flag of every mailbox, from the list's checkboxes: ids not given are excluded */
    /**
     * The ticks of the Mailboxes tab: only the mailboxes the page showed change, so one added after the page loaded (a
     * user who signed in meanwhile) keeps its state (review W-R5)
     */
    public static function set_included(array $included_ids, array $shown_ids)
    {
        $on = array_flip(array_map('intval', $included_ids));
        $shown = array_flip(array_map('intval', $shown_ids));
        $changed = ['on' => 0, 'off' => 0];
        foreach (self::rows('SELECT `id`, `included` FROM ' . self::t('synapse_b2_mailboxes')) as $r) {
            if (!isset($shown[(int) $r['id']])) {
                continue;
            }
            $want = isset($on[(int) $r['id']]) ? 1 : 0;
            if ((int) $r['included'] !== $want && self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . ' SET `included` = ? WHERE `id` = ?', $want, (int) $r['id']) > 0) {
                $changed[$want ? 'on' : 'off']++;
            }
        }

        return $changed;
    }

    public static function mailbox_password(array $mb)
    {
        $sealed = $mb['password'] ?? null;
        if ($sealed === null) {
            $full = self::mailbox($mb['id']);
            $sealed = $full['password'] ?? '';
        }

        return self::open($sealed, 'b2:mbox:' . $mb['id']);
    }

    /**
     * Stores a mailbox password after a sign-in with it passed on the mailbox's server (R3).
     *
     * @return array ['ok', 'text']
     */
    public static function set_password(array $mb, $password, $by = 'admin')
    {
        $s = self::server_for($mb['address'], self::servers());
        if (!$s) {
            return ['ok' => false, 'text' => 'Add the mail server of this mailbox first.'];
        }
        if ($password === '' || strlen($password) > 1024 || preg_match('/[\x00\r\n]/', $password)) {
            return ['ok' => false, 'text' => 'Enter the mailbox password (one line).'];
        }
        $t = self::test_signin($s, $mb['login'] !== '' ? $mb['login'] : $mb['address'], ['password' => $password]);
        if (!$t['ok']) {
            return $t;
        }
        self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . ' SET `password` = ?, `password_by` = ?, `route` = ?, `tested_at` = ?, `test_result` = ? WHERE `id` = ?',
            self::seal($password, 'b2:mbox:' . $mb['id']), $by === 'user' ? 'user' : 'admin', 'R3', time(), json_encode(['ok' => true, 'text' => $t['text']]), $mb['id']);

        return $t;
    }

    public static function forget_password($id)
    {
        return self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . " SET `password` = '', `password_by` = '' WHERE `id` = ?", (int) $id) > 0;
    }

    /** Only mailboxes the admin added are removed; those of users who sign in are excluded instead */
    public static function remove_mailbox($id)
    {
        return self::exec('DELETE FROM ' . self::t('synapse_b2_mailboxes') . " WHERE `id` = ? AND `source` = 'admin'", (int) $id) > 0;
    }

    /**
     * Tests the route that reads the mailbox now and records the result. R4 has nothing to test while the user is
     * signed out.
     *
     * @return array ['ok', 'text', 'route']
     */
    public static function test_mailbox($id)
    {
        $mb = self::mailbox($id);
        if (!$mb) {
            return ['ok' => false, 'text' => 'This mailbox is no longer in the list.', 'route' => ''];
        }
        $r = self::route($mb, self::servers());
        $login = $mb['login'] !== '' ? $mb['login'] : $mb['address'];
        switch ($r['route']) {
            case 'R1':
                $t = self::maildir_test(self::maildir($mb['address']));
                break;
            case 'R2':
                $pw = self::master_password($r['server']);
                $t = $pw === null ? ['ok' => false, 'text' => 'The master password of ' . $r['server']['name'] . ' cannot be read on this server. Enter it again.']
                    : self::test_signin($r['server'], $login, ['master' => $pw]);
                break;
            case 'R3':
                $pw = self::mailbox_password($mb);
                $t = $pw === null ? ['ok' => false, 'text' => 'The stored password cannot be read on this server. Enter it again.']
                    : self::test_signin($r['server'], $login, ['password' => $pw]);
                break;
            case 'R4':
                $t = ['ok' => true, 'text' => 'Backed up while its user is signed in. Nothing to test now.'];
                break;
            default:
                $t = ['ok' => false, 'text' => 'No route: ' . $r['why']];
        }
        self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . ' SET `route` = ?, `tested_at` = ?, `test_result` = ? WHERE `id` = ?',
            $r['route'], time(), json_encode(['ok' => $t['ok'], 'text' => $t['text']]), $mb['id']);

        return $t + ['route' => $r['route']];
    }

    /* ---------------- the user's own choice (R3 by the user) ---------------- */

    /**
     * The address a signed-in user's mailbox is listed under, and where it came from: 'user' when the sign-in name is
     * that address, 'identity' when the sign-in name is not an address and the user's identity (which the user can
     * edit) gave it. Null when neither is an address.
     *
     * @return array|null [address, source]
     */
    public static function user_address($login, $identity_email)
    {
        if (($a = self::clean_address($login)) !== null) {
            return [$a, 'user'];
        }
        $a = self::clean_address($identity_email);

        return $a !== null ? [$a, 'identity'] : null;
    }

    /**
     * May this signed-in user change this row (review b-R1)? Only a row of the user's own, or a row nobody owns yet
     * (added by hand) when the sign-in name itself is that address. An address taken from an identity never claims or
     * changes a row of someone else.
     */
    public static function owns(array $mb, $user_id, $login)
    {
        if ((int) $user_id > 0 && (int) $mb['user_id'] === (int) $user_id) {
            return true;
        }

        return (int) $mb['user_id'] === 0 && ($a = self::clean_address($login)) !== null && $a === $mb['address'];
    }

    /** A row nobody owned becomes this user's (owns() decided it may) */
    private static function claim(array $mb, $user_id)
    {
        if ($mb['user_id'] === 0) {
            self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . ' SET `user_id` = ? WHERE `id` = ? AND `user_id` = 0', (int) $user_id, $mb['id']);
        }
    }

    /**
     * What the user's Settings show: 'offer' a switch (backups run, the admin allows it, and no route without a
     * password reads this mailbox), whether it is 'on', or that the admin set it up ('admin'). A row of someone else
     * shows nothing.
     */
    public static function user_state($address, $user_id, $login)
    {
        $c = synapse_mailbackup::config();
        $mb = self::mailbox_by_address($address);
        $out = ['offer' => false, 'on' => false, 'admin' => false];
        if ($mb && !self::owns($mb, $user_id, $login)) {
            return $out;
        }
        if ($mb) {
            $out['on'] = $mb['password'] !== '' && $mb['password_by'] === 'user';
            $out['admin'] = $mb['password'] !== '' && $mb['password_by'] === 'admin';
        }
        if ($c['mode'] !== 'writer' || !$c['user_optin'] || $out['admin'] || ($mb && !$mb['included'])) {
            return $out;
        }
        $servers = self::servers();
        $r = $mb ? self::route(['password' => ''] + $mb, $servers) : ['route' => self::maildir($address) !== null ? 'R1' : '', 'server' => self::server_for($address, $servers)];
        $out['offer'] = $r['server'] !== null && !in_array($r['route'], ['R1', 'R2'], true);

        return $out;
    }

    /**
     * The user turns "Include my mailbox in backups" on (stores the password of this session after a test sign-in)
     * or off (deletes the password the user stored). Only on the user's own row (owns()).
     *
     * @return array ['ok', 'text']
     */
    public static function user_optin($user_id, $address, $login, $password, $on)
    {
        $mb = self::mailbox_by_address($address);
        if ($mb && !self::owns($mb, $user_id, $login)) {
            return ['ok' => true, 'text' => '']; // someone else's row: nothing changes
        }
        if (!$on) {
            if ($mb && $mb['password_by'] === 'user') {
                self::forget_password($mb['id']);
            }

            return ['ok' => true, 'text' => ''];
        }
        $state = self::user_state($address, $user_id, $login);
        if ($state['on'] || !$state['offer']) {
            return ['ok' => true, 'text' => ''];
        }
        if (!$mb) {
            self::add_mailbox($address, $login, self::user_address($login, $address)[1] ?? 'identity', $user_id);
        } else {
            self::claim($mb, $user_id);
        }
        $mb = self::mailbox_by_address($address);
        if (!$mb || $mb['user_id'] !== (int) $user_id) {
            return ['ok' => false, 'text' => 'The mailbox could not be added.'];
        }

        return self::set_password($mb, (string) $password, 'user');
    }

    /**
     * After a sign-in: the mailbox joins the list (when backups are connected), and a password the user stored is
     * replaced by the one that just worked, so a password changed elsewhere does not stop the backups. Only the
     * user's own row changes (owns()); an address another user owns is left alone.
     */
    public static function user_signed_in($user_id, $address, $login, $password)
    {
        if (!in_array(synapse_mailbackup::mode(), ['writer', 'reader'], true) || ($address = self::clean_address($address)) === null) {
            return;
        }
        $mb = self::mailbox_by_address($address);
        if (!$mb) {
            self::add_mailbox($address, $login, self::user_address($login, $address)[1] ?? 'identity', $user_id);

            return;
        }
        if (!self::owns($mb, $user_id, $login)) {
            self::take_back($mb, $user_id, $login); // b-R2: only a row made from someone's identity, for the real owner

            return;
        }
        self::claim($mb, $user_id);
        if ($mb['password_by'] === 'user' && $password !== '' && self::mailbox_password($mb) !== $password) {
            self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . ' SET `password` = ? WHERE `id` = ? AND `password_by` = ? AND `user_id` = ?',
                self::seal($password, 'b2:mbox:' . $mb['id']), $mb['id'], 'user', (int) $user_id);
        }
    }

    /**
     * Review b-R2: a row another user made from their identity goes to the user whose sign-in name is that address.
     * The password stored there was the other user's and is deleted. Returns true when the row moved.
     */
    private static function take_back(array $mb, $user_id, $login)
    {
        if ($mb['source'] !== 'identity' || (int) $user_id <= 0 || self::clean_address($login) !== $mb['address']) {
            return false;
        }
        $n = self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . " SET `user_id` = ?, `login` = ?, `source` = 'user',"
            . " `password` = CASE WHEN `password_by` = 'user' THEN '' ELSE `password` END, `password_by` = CASE WHEN `password_by` = 'user' THEN '' ELSE `password_by` END"
            . " WHERE `id` = ? AND `source` = 'identity' AND `user_id` = ?", (int) $user_id, mb_substr(trim((string) $login), 0, 255), $mb['id'], $mb['user_id']);
        if ($n > 0 && class_exists('synapse_core', false) && defined('RCUBE_INSTALL_PATH')) {
            synapse_core::security_log('mailbox backups: ' . $mb['address'] . ' moved to the user who signs in with it (it came from the identity of user '
                . $mb['user_id'] . ($mb['password_by'] === 'user' ? '; that user\'s stored password was deleted' : '') . ')');
        }

        return $n > 0;
    }

    /** The admin no longer lets users store their password: every password a user stored is deleted */
    public static function optin_off_all()
    {
        return max(0, self::exec('UPDATE ' . self::t('synapse_b2_mailboxes') . " SET `password` = '', `password_by` = '' WHERE `password_by` = 'user'"));
    }
}
