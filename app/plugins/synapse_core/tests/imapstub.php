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

// A tiny IMAP stand-in for the self test (mailbox backups): TLS from the start on one port, STARTTLS on the other,
// sign-in with a password, as "user*master", or with SASL PLAIN and an authorization id. With a mail file it also
// lists folders and serves messages read-only (LIST, EXAMINE, UID SEARCH, UID FETCH of flags, dates, sizes and bodies),
// and takes restored mail (NAMESPACE, CREATE, STATUS, APPEND), recorded in <mail json>.appended.json for the test.
//   php imapstub.php <tls port> <starttls port> <cert+key pem> <accounts json: {"user": "password"}> <master user> <master password> [mail json]
// mail json: {"folders": [{"name", "attrs": [..], "uidvalidity", "messages": [{"uid", "flags": [..], "date", "body"}]}]}
if (PHP_SAPI !== 'cli' || $argc < 7) {
    exit(1);
}
[, $tls_port, $plain_port, $pem, $accounts, $master, $master_pw] = $argv;
$accounts = json_decode((string) file_get_contents($accounts), true) ?: [];
$mailfile = $argv[7] ?? '';
$ctx = stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]);
$tls = stream_socket_server("tcp://127.0.0.1:{$tls_port}", $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
$plain = stream_socket_server("tcp://127.0.0.1:{$plain_port}", $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);

$login_ok = static function ($authz, $authc, $pw) use ($accounts, $master, $master_pw) {
    if ($authz !== '' && $authz !== $authc) {
        return $authc === $master && $pw === $master_pw && isset($accounts[$authz]);
    }
    if (substr($authc, -strlen('*' . $master)) === '*' . $master) {
        return $pw === $master_pw && isset($accounts[substr($authc, 0, -strlen('*' . $master))]);
    }

    return isset($accounts[$authc]) && $accounts[$authc] === $pw;
};
$mail = static function () use ($mailfile) {
    $m = $mailfile !== '' ? json_decode((string) @file_get_contents($mailfile), true) : null;
    $out = [];
    foreach ((array) ($m['folders'] ?? []) as $f) {
        $out[$f['name']] = $f;
    }

    return $out;
};
$in_set = static function ($uid, $set) {
    foreach (explode(',', $set) as $r) {
        [$a, $b] = array_pad(explode(':', $r, 2), 2, null);
        $b = $b ?? $a;
        $a = $a === '*' ? PHP_INT_MAX : (int) $a;
        $b = $b === '*' ? PHP_INT_MAX : (int) $b;
        if ($uid >= min($a, $b) && $uid <= max($a, $b)) {
            return true;
        }
    }

    return false;
};
$written = static function (?array $add = null) use ($mailfile) {
    $f = $mailfile . '.appended.json';
    $w = json_decode((string) @file_get_contents($f), true) ?: ['folders' => [], 'messages' => []];
    if ($add !== null) {
        isset($add['folder']) && !in_array($add['folder'], $w['folders'], true) && $w['folders'][] = $add['folder'];
        isset($add['message']) && $w['messages'][] = $add['message'];
        file_put_contents($f, json_encode($w));
    }

    return $w;
};
$unquote = static function ($a) {
    return preg_match('/^"(.*)"$/s', $a, $m) ? stripcslashes($m[1]) : $a;
};
$serve = static function ($c, $implicit) use ($login_ok, $mail, $in_set, $written, $unquote) {
    stream_set_timeout($c, 5);
    if ($implicit && !@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        return;
    }
    $secure = $implicit;
    $in = false;
    $sel = null;
    fwrite($c, "* OK stub ready\r\n");
    while (($line = fgets($c, 8192)) !== false) {
        $line = rtrim($line, "\r\n");
        if (!preg_match('/^(\S+) (\S+)(?: (.*))?$/', $line, $m)) {
            continue;
        }
        [$tag, $cmd, $arg] = [$m[1], strtoupper($m[2]), $m[3] ?? ''];
        switch ($cmd) {
            case 'CAPABILITY':
                fwrite($c, '* CAPABILITY IMAP4rev1 AUTH=PLAIN' . ($secure ? '' : ' STARTTLS') . "\r\n{$tag} OK done\r\n");
                break;
            case 'STARTTLS':
                fwrite($c, "{$tag} OK begin TLS\r\n");
                if (!@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                    return;
                }
                $secure = true;
                break;
            case 'LOGIN':
                preg_match('/^"((?:[^"\\\\]|\\\\.)*)" "((?:[^"\\\\]|\\\\.)*)"$|^(\S+) (\S+)$/', $arg, $p);
                $u = stripslashes($p[1] !== '' ? $p[1] : ($p[3] ?? ''));
                $pw = stripslashes($p[2] !== '' ? $p[2] : ($p[4] ?? ''));
                $in = $secure && $login_ok('', $u, $pw);
                fwrite($c, $in ? "{$tag} OK logged in\r\n" : "{$tag} NO [AUTHENTICATIONFAILED] Authentication failed.\r\n");
                break;
            case 'AUTHENTICATE':
                $ir = preg_match('/^PLAIN (\S+)$/i', $arg, $p) ? $p[1] : null;
                if ($ir === null) {
                    fwrite($c, "+ \r\n");
                    $ir = trim((string) fgets($c, 8192));
                }
                $parts = explode("\0", (string) base64_decode($ir));
                $in = $secure && count($parts) === 3 && $login_ok($parts[0], $parts[1], $parts[2]);
                fwrite($c, $in ? "{$tag} OK logged in\r\n" : "{$tag} NO [AUTHENTICATIONFAILED] Authentication failed.\r\n");
                break;
            case 'STATUS':
                $box = $unquote(preg_replace('/ \(.*$/', '', $arg));
                if ($in && $mail() && !isset($mail()[$box]) && !in_array($box, $written()['folders'], true)) {
                    fwrite($c, "{$tag} NO no such folder\r\n");
                    break;
                }
                fwrite($c, $in ? "* STATUS INBOX (MESSAGES 3)\r\n{$tag} OK done\r\n" : "{$tag} BAD not signed in\r\n");
                break;
            case 'NAMESPACE':
                fwrite($c, "* NAMESPACE ((\"\" \".\")) NIL NIL\r\n{$tag} OK done\r\n");
                break;
            case 'CREATE':
                $box = $unquote($arg);
                if (isset($mail()[$box]) || in_array($box, $written()['folders'], true)) {
                    fwrite($c, "{$tag} NO [ALREADYEXISTS] exists\r\n");
                    break;
                }
                $written(['folder' => $box]);
                fwrite($c, "{$tag} OK created\r\n");
                break;
            case 'APPEND':
                if (!$in || !preg_match('/^(".*?(?<!\\\\)"|\S+) \(([^)]*)\)(?: "([^"]+)")? \{(\d+)\}$/', $arg, $p)) {
                    fwrite($c, "{$tag} BAD append\r\n");
                    break;
                }
                fwrite($c, "+ go ahead\r\n");
                $body = '';
                while (strlen($body) < (int) $p[4] && !feof($c)) {
                    $body .= fread($c, (int) $p[4] - strlen($body));
                }
                fgets($c, 8192); // the line end after the literal
                $written(['message' => ['folder' => $unquote($p[1]), 'flags' => array_values(array_filter(explode(' ', $p[2]), 'strlen')), 'date' => $p[3] ?? '', 'md5' => md5($body), 'size' => strlen($body)]]);
                fwrite($c, "{$tag} OK [APPENDUID 1 " . count($written()['messages']) . "] done\r\n");
                break;
            case 'LIST':
                $folders = $mail();
                foreach ($folders as $f) {
                    fwrite($c, '* LIST (' . implode(' ', (array) ($f['attrs'] ?? [])) . ') "." ' . $f['name'] . "\r\n");
                }
                fwrite($c, $in ? "{$tag} OK done\r\n" : "{$tag} BAD not signed in\r\n");
                break;
            case 'EXAMINE':
            case 'SELECT':
                $folders = $mail();
                $box = trim($arg, '"');
                if ($folders && !isset($folders[$box])) {
                    fwrite($c, "{$tag} NO no such folder\r\n");
                    break;
                }
                $sel = $folders[$box] ?? ['uidvalidity' => 7, 'messages' => [1, 2, 3]];
                fwrite($c, $in ? '* ' . count($sel['messages']) . " EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY {$sel['uidvalidity']}] ok\r\n{$tag} OK [READ-ONLY] done\r\n" : "{$tag} BAD not signed in\r\n");
                break;
            case 'UID':
                $msgs = $sel['messages'] ?? [];
                if (preg_match('/^SEARCH ALL$/i', $arg)) {
                    fwrite($c, '* SEARCH ' . implode(' ', array_column($msgs, 'uid')) . "\r\n{$tag} OK done\r\n");
                } elseif (preg_match('/^FETCH (\S+) \((.*)\)$/i', $arg, $p)) {
                    $n = 0;
                    foreach ($msgs as $msg) {
                        $n++;
                        if (!$in_set((int) $msg['uid'], $p[1])) {
                            continue;
                        }
                        if (stripos($p[2], 'BODY.PEEK[]') !== false) {
                            fwrite($c, "* {$n} FETCH (UID {$msg['uid']} BODY[] {" . strlen($msg['body']) . "}\r\n" . $msg['body'] . ")\r\n");
                        } else {
                            fwrite($c, "* {$n} FETCH (UID {$msg['uid']} RFC822.SIZE " . strlen($msg['body']) . ' FLAGS (' . implode(' ', $msg['flags']) . ') INTERNALDATE "' . $msg['date'] . "\")\r\n");
                        }
                    }
                    fwrite($c, "{$tag} OK done\r\n");
                } else {
                    fwrite($c, "{$tag} BAD not known\r\n");
                }
                break;
            case 'LOGOUT':
                fwrite($c, "* BYE\r\n{$tag} OK bye\r\n");

                return;
            default:
                fwrite($c, "{$tag} OK done\r\n");
        }
    }
};
while (true) {
    $r = [$tls, $plain];
    $w = $e = null;
    if (@stream_select($r, $w, $e, 30) < 1) {
        continue;
    }
    foreach ($r as $sock) {
        if ($c = @stream_socket_accept($sock, 5)) {
            $serve($c, $sock === $tls);
            @fclose($c);
        }
    }
}
