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

require_once __DIR__ . '/synapse_backupkey.php';

/**
 * One encrypted backup file (CE-015 part c): a volume of messages, or a manifest.
 *
 * File: magic (5) | header length (2) | header JSON | sealed file key (80) | secretstream header (24) | chunks
 *   - the header names the file's own path in the bucket, the key fingerprint and the kind; it is not secret;
 *   - the random file key is sealed to the backup set's public key (crypto_box_seal), so this server cannot read it back;
 *   - each chunk is length (4) | crypto_secretstream_xchacha20poly1305 of up to 1 MiB, with the SHA-256 of everything
 *     before the chunks as additional data: a chunk cannot be moved to another file, and the file cannot be renamed;
 *   - the last chunk carries the FINAL tag; a file without it is incomplete.
 *
 * Plain text of a volume: records of type (1) | length (4) | payload:
 *   M  message: JSON {f: folder, u: uid or file name, fl: [flags], d: internal date, n: size}
 *   A  app data: JSON {kind, created, version}
 *   D  data: up to 1 MiB of the message or app data
 *   E  end of the message or app data
 *   X  the message that was begun is dropped (it was deleted while the backup read it)
 * A message is written in pieces, so no message is ever held whole in memory.
 *
 * Manifest: the same container (magic SMBM1) holding JSON {manifest, tag}. The tag is made with the authentication key
 * that comes from the recovery key, over the manifest's path and body: anyone with the public key can write a volume,
 * but only this install or the recovery key holder can write a manifest, and the manifest lists every volume's SHA-256.
 */
class synapse_backupvolume
{
    public const MAGIC = 'SMBV1';
    public const MAGIC_MANIFEST = 'SMBM1';
    public const CHUNK = 1048576;
    public const MANIFEST_FORMAT = 'synapsemail-backup-manifest';
    private const MAX_HEADER = 4096;
    private const MAX_META = 65536;
    private const MANIFEST_MAX = 16 * 1048576;

    private $fp;
    private $state;
    private $ad;
    private $hash;
    private $buf = '';
    private $size = 0;
    private $plain = 0;
    private $messages = 0;
    private $data_bytes = 0;
    private $open_message = false;
    private $closed = false;

    /* ---------------- writing ---------------- */

    /**
     * @param resource $fp an empty file opened for writing (a temp file, or php://memory for a manifest)
     * @param string $public the backup set's public key (32 bytes)
     * @param string $name the file's path in the bucket
     */
    public function __construct($fp, $public, $name, $magic = self::MAGIC, array $info = [])
    {
        $this->fp = $fp;
        $this->hash = hash_init('sha256');
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$this->state, $ss] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $sealed = sodium_crypto_box_seal($key, $public);
        sodium_memzero($key);
        $header = json_encode(['v' => 1, 'path' => (string) $name, 'fp' => synapse_backupkey::fingerprint($public), 'created' => gmdate('Y-m-d\TH:i:s\Z')] + $info,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $head = $magic . pack('n', strlen($header)) . $header . $sealed . $ss;
        $this->ad = hash('sha256', $head, true);
        $this->out($head);
    }

    private function out($bytes)
    {
        if (fwrite($this->fp, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('The backup file could not be written to temp/ (disk full?).');
        }
        hash_update($this->hash, $bytes);
        $this->size += strlen($bytes);
    }

    private function push($plain, $final)
    {
        $c = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, $this->ad,
            $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
        $this->out(pack('N', strlen($c)) . $c);
    }

    private function record($type, $payload)
    {
        $this->buf .= $type . pack('N', strlen($payload)) . $payload;
        $this->plain += 5 + strlen($payload);
        while (strlen($this->buf) >= self::CHUNK) {
            $this->push(substr($this->buf, 0, self::CHUNK), false);
            $this->buf = (string) substr($this->buf, self::CHUNK);
        }
    }

    /** Starts a message (or the app data with $type 'A'); its bytes follow with data(), then end() */
    public function begin(array $meta, $type = 'M')
    {
        if ($this->open_message) {
            throw new LogicException('A message is still open.');
        }
        $this->record($type, json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->open_message = true;
    }

    public function data($bytes)
    {
        $bytes = (string) $bytes;
        $this->data_bytes += strlen($bytes);
        for ($i = 0, $n = strlen($bytes); $i < $n; $i += self::CHUNK) {
            $this->record('D', substr($bytes, $i, self::CHUNK));
        }
    }

    public function end()
    {
        $this->record('E', '');
        $this->open_message = false;
        $this->messages++;
    }

    /** The message that was begun is dropped (deleted on the server while it was read) */
    public function cancel()
    {
        $this->record('X', '');
        $this->open_message = false;
    }

    /** Plain bytes written so far, and encrypted bytes (with what is still buffered) */
    public function plain_bytes()
    {
        return $this->plain;
    }

    public function size_estimate()
    {
        return $this->size + strlen($this->buf) + 64;
    }

    public function messages()
    {
        return $this->messages;
    }

    /** Bytes of message (or app) data written so far, without the record framing */
    public function data_bytes()
    {
        return $this->data_bytes;
    }

    /**
     * Writes the final chunk. $release closes the file handle too (a temp file that is uploaded next).
     *
     * @return array ['size', 'sha256', 'messages', 'plain']
     */
    public function close($release = false)
    {
        if ($this->open_message) {
            throw new LogicException('A message is still open.');
        }
        $this->push($this->buf, true);
        $this->buf = '';
        $this->closed = true;
        sodium_memzero($this->state);
        if ($release) {
            fclose($this->fp);
            $this->fp = null;
        }

        return ['size' => $this->size, 'sha256' => hash_final($this->hash), 'messages' => $this->messages, 'plain' => $this->plain];
    }

    /** Drops an unfinished volume: closes its file handle (the caller deletes the file) */
    public function abort()
    {
        if (is_resource($this->fp)) {
            fclose($this->fp);
        }
        $this->fp = null;
        $this->closed = true;
    }

    /**
     * A stream for code that writes a message into a file handle (Roundcube's IMAP client): every write becomes data()
     * of this volume. Close it before end().
     *
     * @return resource
     */
    public function sink()
    {
        if (!in_array('smbsink', stream_get_wrappers(), true)) {
            stream_wrapper_register('smbsink', 'synapse_backupsink');
        }
        $id = bin2hex(random_bytes(8));
        synapse_backupsink::$targets[$id] = [$this, 'data'];

        return fopen('smbsink://' . $id, 'wb');
    }

    /* ---------------- manifest ---------------- */

    /** The manifest file's bytes: encrypted like a volume, with the tag made with the authentication key */
    public static function manifest_bytes(array $manifest, $public, $auth, $name)
    {
        $manifest = ['format' => self::MANIFEST_FORMAT, 'version' => 1] + $manifest;
        $body = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $fp = fopen('php://memory', 'w+b');
        $v = new self($fp, $public, $name, self::MAGIC_MANIFEST, ['kind' => 'manifest']);
        $v->begin(['kind' => 'manifest'], 'A');
        $v->data(json_encode(['manifest' => $body, 'tag' => synapse_backupkey::tag($auth, $name . "\n" . $body)], JSON_UNESCAPED_SLASHES));
        $v->end();
        $v->close();
        rewind($fp);
        $data = stream_get_contents($fp);
        fclose($fp);

        return $data;
    }

    /**
     * Opens a manifest with the key pair and the authentication key made from the recovery key. Throws when it is not
     * for this key, was changed, was moved to another path, or its tag was not made with this key.
     */
    public static function manifest_read($data, $keypair, $auth, $name)
    {
        if (strlen((string) $data) > self::MANIFEST_MAX) {
            throw new RuntimeException('The manifest is larger than a SynapseMail manifest can be.');
        }
        $fp = fopen('php://memory', 'w+b');
        fwrite($fp, (string) $data);
        rewind($fp);
        $json = '';
        try {
            self::read($fp, $keypair, $name, static function ($type, $payload) use (&$json) {
                if ($type === 'D') {
                    $json .= $payload;
                }
            }, self::MAGIC_MANIFEST);
        } finally {
            fclose($fp);
        }
        $outer = json_decode($json, true);
        if (!is_array($outer) || !is_string($outer['manifest'] ?? null) || !synapse_backupkey::tag_ok($auth, $name . "\n" . $outer['manifest'], $outer['tag'] ?? null)) {
            throw new RuntimeException('The manifest of ' . $name . ' was not written by an install with this recovery key. It is not used.');
        }
        $m = json_decode($outer['manifest'], true);
        if (!is_array($m) || ($m['format'] ?? '') !== self::MANIFEST_FORMAT || (int) ($m['version'] ?? 0) !== 1) {
            throw new RuntimeException('The manifest of ' . $name . ' is in a form SynapseMail does not know.');
        }

        return $m;
    }

    /* ---------------- reading ---------------- */

    /**
     * Decrypts a volume and checks it on the way: magic, its own path, the key, every chunk's tag and binding, and the
     * final chunk. $on_record(type, payload) gets every record; a payload of type D is at most 1 MiB.
     *
     * @param resource $fp
     * @return array ['header' => array, 'sha256' => hex of the whole file, 'records' => count]
     */
    public static function read($fp, $keypair, $name, callable $on_record, $magic = self::MAGIC)
    {
        $hash = hash_init('sha256');
        $take = static function ($n) use ($fp, $hash) {
            $s = '';
            while (strlen($s) < $n && !feof($fp)) {
                $part = fread($fp, $n - strlen($s));
                if ($part === false || $part === '') {
                    break;
                }
                $s .= $part;
            }
            hash_update($hash, $s);

            return $s;
        };
        $m = $take(5);
        if ($m !== $magic) {
            throw new RuntimeException($name . ' is not a SynapseMail backup file.');
        }
        $hl = unpack('n', $take(2) . "\0\0")[1];
        $hjson = $hl > 0 && $hl <= self::MAX_HEADER ? $take($hl) : '';
        $header = json_decode($hjson, true);
        if (!is_array($header) || ($header['path'] ?? null) !== (string) $name) {
            throw new RuntimeException($name . ' was made for another place in the bucket (' . (is_array($header) ? (string) ($header['path'] ?? '?') : '?') . '). It is not used.');
        }
        $sealed = $take(SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
        $ss = $take(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $key = strlen($sealed) === SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES ? sodium_crypto_box_seal_open($sealed, $keypair) : false;
        if ($key === false) {
            throw new RuntimeException($name . ' was not encrypted for this recovery key.');
        }
        $ad = hash('sha256', $magic . pack('n', $hl) . $hjson . $sealed . $ss, true);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($ss, $key);
        sodium_memzero($key);
        $buf = '';
        $records = 0;
        $final = false;
        while (!$final) {
            $lb = $take(4);
            if ($lb === '') {
                throw new RuntimeException($name . ' is incomplete: its last part is missing.');
            }
            $len = strlen($lb) === 4 ? unpack('N', $lb)[1] : -1;
            if ($len < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $len > self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new RuntimeException($name . ' is damaged.');
            }
            $c = $take($len);
            $r = strlen($c) === $len ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $c, $ad) : false;
            if ($r === false) {
                throw new RuntimeException($name . ' is damaged or was changed.');
            }
            [$plain, $tag] = $r;
            $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            $buf .= $plain;
            while (strlen($buf) >= 5) {
                $type = $buf[0];
                $n = unpack('N', substr($buf, 1, 4))[1];
                if (!in_array($type, ['M', 'A', 'D', 'E', 'X'], true) || $n > ($type === 'D' ? self::CHUNK : self::MAX_META)) {
                    throw new RuntimeException($name . ' holds data SynapseMail does not know.');
                }
                if (strlen($buf) < 5 + $n) {
                    break;
                }
                $on_record($type, (string) substr($buf, 5, $n));
                $records++;
                $buf = (string) substr($buf, 5 + $n);
            }
        }
        if ($buf !== '' || $take(1) !== '') {
            throw new RuntimeException($name . ' has data after its end. It is not used.');
        }

        return ['header' => $header, 'sha256' => hash_final($hash), 'records' => $records];
    }
}

/** A write-only stream that hands every write to a volume (for the IMAP client's file argument) */
class synapse_backupsink
{
    /** @var array id => callable */
    public static $targets = [];
    public $context;
    private $id;

    public function stream_open($path, $mode, $options, &$opened)
    {
        $this->id = (string) parse_url($path, PHP_URL_HOST);

        return isset(self::$targets[$this->id]);
    }

    public function stream_write($data)
    {
        (self::$targets[$this->id])($data);

        return strlen($data);
    }

    public function stream_close()
    {
        unset(self::$targets[$this->id]);
    }

    public function stream_flush()
    {
        return true;
    }

    public function stream_eof()
    {
        return false;
    }

    public function stream_stat()
    {
        return [];
    }
}
