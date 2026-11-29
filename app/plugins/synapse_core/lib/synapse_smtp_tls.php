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
 * Sign-in method for Send As servers: Net_SMTP quietly skips STARTTLS when a server does not offer it
 * (or an attacker removes it), and would then send the password in clear text. This method only signs in
 * when the connection is really encrypted, then uses the best method the server offers.
 * It extends Net_SMTP only to read the (protected) socket of the live connection.
 */
class synapse_smtp_tls extends \Net_SMTP
{
    public const METHOD = 'SYNAPSE-TLS';

    public function __construct()
    {
    }

    public function auth_tls($uid, $pwd, $authz, $conn)
    {
        $fp = $conn->socket->fp ?? null;
        $meta = is_resource($fp) ? stream_get_meta_data($fp) : [];
        if (empty($meta['crypto'])) {
            return PEAR::raiseError('synapse-notls: the connection is not encrypted');
        }
        unset($conn->auth_methods[self::METHOD]);

        return $conn->auth($uid, $pwd, '', false, $authz);
    }
}
