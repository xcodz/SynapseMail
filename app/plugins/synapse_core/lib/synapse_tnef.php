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
 * Outlook TNEF (winmail.dat) mail whose body is RTF: since 3.6.2 SynapseMail does not ship Roundcube's RTF to HTML
 * converter (rtf-html-php, GPL-2.0-only), so Roundcube shows the files inside the winmail.dat but not that body.
 * The body is offered as a download instead (message.rtf, opened by any word processor), so nothing is lost.
 */
class synapse_tnef
{
    /** Hook message_load: adds the RTF body of each winmail.dat part that Roundcube left without a shown body */
    public static function message_load($args)
    {
        $msg = $args['object'] ?? null;
        if (!$msg instanceof rcube_message || !$msg->mime_parts || !rcube::get_instance()->config->get('tnef_decode', true)) {
            return $args;
        }
        foreach (self::tnef_ids($msg->mime_parts) as $id) {
            $rtf = self::rtf_body((string) $msg->get_part_body($id));
            if ($rtf !== null) {
                $part = self::part($id, $rtf);
                $msg->mime_parts[$part->mime_id] = $part;
                $msg->attachments[] = $part;
            }
        }

        return $args;
    }

    /** Ids of winmail.dat parts with no body part from Roundcube (no HTML body, and no RTF part added yet) */
    public static function tnef_ids(array $mime_parts)
    {
        $out = [];
        foreach ($mime_parts as $id => $part) {
            $id = (string) $id;
            if (strpos($id, 'winmail.') !== 0 && ($part->ctype_primary ?? '') === 'application' && str_contains((string) ($part->ctype_secondary ?? ''), 'ms-tnef')
                && !isset($mime_parts['winmail.' . $id . '.html']) && !isset($mime_parts['winmail.' . $id . '.rtf'])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** The RTF body of a TNEF stream, or null when it has none */
    public static function rtf_body($data)
    {
        if ($data === '') {
            return null;
        }
        $res = (new rcube_tnef_decoder())->decompress($data, false);
        $m = is_array($res['message'] ?? null) ? $res['message'] : [];

        // the decoder keeps the padding to 4 bytes after an uncompressed RTF body
        return ($m['subtype'] ?? '') === 'rtf' && !empty($m['size']) && is_string($m['stream'] ?? null) ? rtrim($m['stream'], "\0") : null;
    }

    /** The download part: winmail.<id>.rtf, like Roundcube's ids for the files inside the TNEF part */
    public static function part($id, $rtf)
    {
        $part = new rcube_message_part();
        $part->filename = 'message.rtf';
        $part->encoding = 'stream';
        $part->ctype_primary = 'application';
        $part->ctype_secondary = 'rtf';
        $part->mimetype = 'application/rtf';
        $part->mime_id = 'winmail.' . $id . '.rtf';
        $part->size = strlen($rtf);
        $part->body = $rtf;
        $part->disposition = 'attachment';

        return $part;
    }
}
