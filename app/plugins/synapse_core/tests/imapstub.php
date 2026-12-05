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

// A tiny IMAP stand-in for the self test (mailbox backup routes): TLS from the start on one port, STARTTLS on the
// other, sign-in with a password, as "user*master", or with SASL PLAIN and an authorization id.
//   php imapstub.php <tls port> <starttls port> <cert+key pem> <accounts json: {"user": "password"}> <master user> <master password>
if (PHP_SAPI !== 'cli' || $argc < 7) {
    exit(1);
}
[, $tls_port, $plain_port, $pem, $accounts, $master, $master_pw] = $argv;
$accounts = json_decode((string) file_get_contents($accounts), true) ?: [];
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
$serve = static function ($c, $implicit) use ($login_ok) {
    stream_set_timeout($c, 5);
    if ($implicit && !@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        return;
    }
    $secure = $implicit;
    $in = false;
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
                fwrite($c, $in ? "* STATUS INBOX (MESSAGES 3)\r\n{$tag} OK done\r\n" : "{$tag} BAD not signed in\r\n");
                break;
            case 'EXAMINE':
            case 'SELECT':
                fwrite($c, $in ? "* 3 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 7] ok\r\n{$tag} OK [READ-ONLY] done\r\n" : "{$tag} BAD not signed in\r\n");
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
