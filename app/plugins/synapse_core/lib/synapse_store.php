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
 * Where mailbox backups are stored (CE-015): the backup engine only uses these calls. Names are relative to the
 * bucket, with "/" between folders; every file is already encrypted before it reaches the store.
 */
interface synapse_store
{
    /** Uploads the local file $file as $name; returns ['id' => stored file id, 'size' => bytes] */
    public function put($name, $file);

    /** Uploads a small string (descriptions, probes) as $name; returns ['id' => ..., 'size' => ...] */
    public function put_data($name, $data);

    /** Downloads $name into the local file $sink, checked against the hash the store keeps; returns the size */
    public function get($name, $sink);

    /** Downloads a small file as a string, refused when larger than $max bytes; null when it does not exist */
    public function get_data($name, $max = 1048576);

    /**
     * One page of names under $prefix (with $delimiter "/": the next level only, folders end in "/").
     *
     * @return array ['files' => [['name', 'id', 'size', 'time', 'folder'], ...], 'next' => cursor for the next page or null]
     */
    public function list($prefix, $delimiter = null, $cursor = null, $max = 1000);

    /** Deletes every stored version of $name, or only the version $id */
    public function delete($name, $id = null);

    /**
     * Every version of every file under a prefix (oldest name first), for deleting a whole folder.
     *
     * @return array [['name', 'id', 'action'], ...] at most $max
     */
    public function versions($prefix, $max = 1000);

    /** The store's own time (unix) from its last answer, or null when none was read yet: a check of this server's clock */
    public function server_time();

    /**
     * Checks that the store can be used for backups under $path: sign-in, rights, listing, then a tiny probe file
     * that is written, read back and deleted.
     *
     * @return array ['ok' => bool, 'step' => step that failed, 'error' => text for the admin, 'facts' => [...]]
     */
    public function test($path);
}

/** A store call that failed: $status is the HTTP status (0 = no answer), $reason the store's own error code */
class synapse_store_error extends RuntimeException
{
    public $status;
    public $reason;

    public function __construct($message, $status = 0, $reason = '')
    {
        parent::__construct($message);
        $this->status = (int) $status;
        $this->reason = (string) $reason;
    }
}
