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
 * The two designs of the skin: Cyber (the HUD themes) and Lumen (glass). A theme's design is its "lumen-" prefix;
 * ui.js and the page head script (templates/includes/layout.html) use the same lists.
 */
class synapse_look
{
    public const CYBER = ['warfare', 'blackops', 'night', 'agency', 'soft', 'auto'];
    public const LUMEN = ['lumen-blush', 'lumen-lagoon', 'lumen-dusk', 'lumen-auto'];

    /**
     * An all-upper-case HUD text in Lumen's sentence case: "01 // VERIFYING ACCOUNT" gives "Verifying account",
     * "PASSWORD ACCEPTED // SECOND FACTOR" gives "Password accepted · Second factor". Names and acronyms keep their
     * case. Texts with lower-case letters are returned unchanged; scripts without case (Arabic, Persian) only lose
     * the HUD prefix and get "·" for "//".
     */
    public static function text(string $text): string
    {
        if (!preg_match('/\p{Lu}.*\p{Lu}/su', $text) || preg_match('/\p{Ll}/u', preg_replace('/\$\w+/', '', $text))) {
            return $text;
        }
        $text = preg_replace('~^(?:\d+|XX|SYNAPSEMAIL)\s*//?\s+~u', '', $text);
        if (preg_match('/\p{Lo}/u', $text)) {
            return preg_replace('~\s+//\s+~u', ' · ', $text); // Arabic, Persian: no case to change, the Latin names stay as written
        }
        $parts = array_map(static function ($part) {
            $part = mb_strtolower($part, 'UTF-8');

            return mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($part, 1, null, 'UTF-8');
        }, preg_split('~\s+//\s+~u', $text));
        $text = implode(' · ', $parts);
        $keep = ['SynapseMail', 'SynapseCyber', 'IMAP', 'SMTP', '2FA', 'TOTP', 'PIN', 'IP', 'URL', 'DNS', 'SSL', 'TLS', 'HTML', 'PDF', 'OK', 'ID', 'QR', 'UTC', 'MB', 'GB', 'KB', 'CC', 'BCC', 'VIP', 'API',
            'STARTTLS', 'POP3', 'Roundcube', 'GitHub', 'EML', 'LTR', 'RTL', 'CSF', 'TCP_OUT'];
        $map = array_combine(array_map('strtolower', $keep), $keep);
        uksort($map, static function ($a, $b) { return strlen($b) - strlen($a); }); // longest first

        return preg_replace_callback('/(?<![\p{L}\$])(' . implode('|', array_map('preg_quote', array_keys($map))) . ')(?![\p{L}])/iu', static function ($m) use ($map) {
            return $map[strtolower($m[1])];
        }, $text);
    }
}
