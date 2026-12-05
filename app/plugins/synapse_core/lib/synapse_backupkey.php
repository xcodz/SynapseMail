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
 * The recovery key of mailbox backups (CE-015) and what is made from it.
 *
 * The recovery key is 32 random bytes that only the admin keeps (the recovery kit). Three keys come from it
 * (libsodium KDF, context "SMbackup"):
 *   1. an X25519 key pair: the server keeps only the public half and seals every file key to it, so the server can
 *      write backups but never read them;
 *   2. the authentication key: the server keeps it (sealed). Every manifest and the backup set description carry a
 *      tag made with it, so a backup written by someone who only has the public key and bucket access is refused;
 *   3. the name key: mailbox names as a keyed hash (privacy option).
 * With the recovery key alone, a new install recreates all three: that is what makes a restore on another server
 * possible.
 *
 * Text form: 32 bytes plus 3 check bytes in base32, 56 characters in 14 groups of 4. A typing mistake is told apart
 * from a different key.
 */
class synapse_backupkey
{
    public const SET_FILE = 'SYNAPSEMAIL-BACKUP.json';
    public const README_FILE = 'README-RESTORE.txt';
    public const SET_FORMAT = 'synapsemail-backup-set';
    private const CONTEXT = 'SMbackup';
    private const CHECK = 3;

    /** libsodium with the calls the backups need (PHP's sodium extension) */
    public static function available()
    {
        return function_exists('sodium_crypto_kdf_derive_from_key') && function_exists('sodium_crypto_box_seal')
            && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') && function_exists('sodium_crypto_generichash');
    }

    public static function create()
    {
        return random_bytes(32);
    }

    /** @return array public (32 bytes), keypair (for restores), auth, names, fingerprint */
    public static function derive($secret)
    {
        if (strlen((string) $secret) !== 32) {
            throw new InvalidArgumentException('recovery key must be 32 bytes');
        }
        $keypair = sodium_crypto_box_seed_keypair(sodium_crypto_kdf_derive_from_key(32, 1, self::CONTEXT, $secret));
        $public = sodium_crypto_box_publickey($keypair);

        return [
            'public' => $public,
            'keypair' => $keypair,
            'auth' => sodium_crypto_kdf_derive_from_key(32, 2, self::CONTEXT, $secret),
            'names' => sodium_crypto_kdf_derive_from_key(32, 3, self::CONTEXT, $secret),
            'fingerprint' => self::fingerprint($public),
        ];
    }

    /** "7F3A-91C2-0B4D-E8A1": 8 bytes of the public key's hash, to match a kit to its backups */
    public static function fingerprint($public)
    {
        $h = strtoupper(bin2hex(substr(sodium_crypto_generichash('synapsemail-backup-key|' . $public, '', 32), 0, 8)));

        return implode('-', str_split($h, 4));
    }

    public static function to_text($secret)
    {
        return trim(chunk_split(synapse_totp::base32_encode($secret . self::check($secret)), 4, ' '));
    }

    /**
     * The recovery key from what the admin typed or pasted (spaces, dashes and case do not matter).
     *
     * @param string|null $why 'format' (not 56 letters A-Z and digits 2-7) or 'typo' (check characters do not fit)
     */
    public static function from_text($text, &$why = null)
    {
        $why = null;
        $b32 = strtoupper(preg_replace('/[\s-]+/', '', (string) $text));
        if (!preg_match('/^[A-Z2-7]{56}$/', $b32)) {
            $why = 'format';

            return null;
        }
        $raw = synapse_totp::base32_decode($b32);
        $secret = substr($raw, 0, 32);
        if (strlen($raw) !== 32 + self::CHECK || !hash_equals(self::check($secret), substr($raw, 32))) {
            $why = 'typo';

            return null;
        }

        return $secret;
    }

    /** A sentence for a key that could not be read */
    public static function why_text($why)
    {
        return $why === 'typo'
            ? 'One or more characters of the recovery key are wrong. Check it against your kit (letters A to Z and digits 2 to 7).'
            : 'That is not a recovery key: it has 56 letters and digits in 14 groups of 4.';
    }

    private static function check($secret)
    {
        return substr(hash('sha256', 'synapsemail-recovery-key|' . $secret, true), 0, self::CHECK);
    }

    /** Keyed BLAKE2b tag (hex) */
    public static function tag($auth, $data)
    {
        return bin2hex(sodium_crypto_generichash((string) $data, $auth, 32));
    }

    public static function tag_ok($auth, $data, $tag)
    {
        return is_string($tag) && strlen($tag) === 64 && hash_equals(self::tag($auth, $data), strtolower($tag));
    }

    /** Folder name of a mailbox in the privacy mode: "m-" and 26 base32 characters of a keyed hash */
    public static function hashed_name($names_key, $address)
    {
        return 'm-' . strtolower(synapse_totp::base32_encode(substr(sodium_crypto_generichash('mailbox|' . strtolower(trim((string) $address)), $names_key, 32), 0, 16)));
    }

    /* ---------------- backup set description (<path>/SYNAPSEMAIL-BACKUP.json) ---------------- */

    /**
     * The JSON written to the bucket. $set: created, keys [[fingerprint, public (base64), since]], current
     * (fingerprint), writer [install, since]. No secret and no address. The tag covers everything else.
     */
    public static function set_json(array $set, $auth)
    {
        $body = [
            'format' => self::SET_FORMAT,
            'version' => 1,
            'created' => (string) $set['created'],
            'updated' => gmdate('Y-m-d\TH:i:s\Z'),
            'current' => (string) $set['current'],
            'keys' => array_values(array_map(static function ($k) {
                return ['fingerprint' => (string) $k['fingerprint'], 'public' => (string) $k['public'], 'since' => (string) $k['since']];
            }, $set['keys'])),
            'writer' => ['install' => (string) $set['writer']['install'], 'since' => (string) $set['writer']['since']],
            'about' => 'Encrypted SynapseMail backups. They can be restored only with the recovery key from the recovery kit. See README-RESTORE.txt.',
        ];

        return self::body_json($body + ['tag' => self::tag($auth, self::body_json($body))]);
    }

    /** The description as read from the bucket: checked for shape only (not yet for the tag); null when unusable */
    public static function set_read($json)
    {
        $s = json_decode((string) $json, true);
        if (!is_array($s) || ($s['format'] ?? '') !== self::SET_FORMAT || (int) ($s['version'] ?? 0) !== 1 || !is_array($s['keys'] ?? null)
            || !$s['keys'] || !is_array($s['writer'] ?? null) || !is_string($s['tag'] ?? null)) {
            return null;
        }
        foreach ($s['keys'] as $k) {
            $pub = base64_decode((string) ($k['public'] ?? ''), true);
            if ($pub === false || strlen($pub) !== 32 || self::fingerprint($pub) !== ($k['fingerprint'] ?? null)) {
                return null;
            }
        }

        return $s;
    }

    /** True when the description's tag was made with $auth */
    public static function set_ok(array $set, $auth)
    {
        $tag = $set['tag'] ?? '';
        unset($set['tag']);

        return self::tag_ok($auth, self::body_json($set), $tag);
    }

    /** The key entry of a fingerprint in the description, or null */
    public static function set_key(array $set, $fingerprint)
    {
        foreach ($set['keys'] as $k) {
            if (($k['fingerprint'] ?? null) === $fingerprint) {
                return $k;
            }
        }

        return null;
    }

    private static function body_json(array $a)
    {
        return json_encode($a, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** Plain text next to the backups, for whoever finds the bucket later */
    public static function readme()
    {
        return "SynapseMail mailbox backups\n===========================\n\n"
            . "The folders here hold encrypted backups made by SynapseMail: one folder per day, one folder per mailbox inside.\n"
            . "SYNAPSEMAIL-BACKUP.json describes them. Nothing here can be read without the recovery key.\n\n"
            . "To restore, on this server or a new one:\n"
            . "1. Install SynapseMail and open Admin > Mailbox backup.\n"
            . "2. Connect to this bucket and path (the recovery kit fills in the details).\n"
            . "3. Enter the recovery key from the recovery kit.\n"
            . "4. Restore the app data and the mailboxes you need.\n\n"
            . "Without the recovery key nobody can restore these backups, not even SynapseCyber.\n"
            . "Do not delete or change files here by hand while SynapseMail still writes backups.\n";
    }

    /* ---------------- recovery kit ---------------- */

    /** The kit: a text file the admin keeps. $info: bucket_name, bucket_id, path, version, created (unix time) */
    public static function kit($secret, array $info)
    {
        $fp = self::derive($secret)['fingerprint'];
        $path = trim((string) $info['path'], '/');
        $line = static function ($label, $value) {
            return str_pad($label . ':', 20) . $value . "\n";
        };

        return "SynapseMail backup recovery kit\n===============================\n\n"
            . "Keep this file in a password manager, and a printed copy somewhere safe.\n"
            . "Do not keep it on the mail server or in the backup bucket.\n\n"
            . $line('Recovery key', self::to_text($secret))
            . $line('Fingerprint', $fp)
            . $line('Created', gmdate('Y-m-d H:i', (int) ($info['created'] ?? time())) . ' UTC, SynapseMail ' . $info['version'])
            . "\nBackblaze B2\n"
            . $line('Bucket name', $info['bucket_name'])
            . $line('Bucket ID', $info['bucket_id'])
            . $line('Path', $path)
            . $line('Application key', 'not in this kit. Keep it in your password manager, or create a new one.')
            . "\nWhat this key does\n"
            . "- Without it, nobody can restore these backups, not even SynapseCyber.\n"
            . "- With it and access to the bucket, someone can read every backed-up message, and the daily app data copy.\n"
            . "  That copy holds this server's stored passwords: master logins of your mail servers, saved mailbox\n"
            . "  passwords and the Backblaze application key. So this key opens your mail server too: keep it like the\n"
            . "  server's admin password.\n"
            . "- The fingerprint above is shown in Admin > Mailbox backup, so you can tell which kit belongs to which backups.\n\n"
            . "Restore on a new server\n"
            . "1. Install SynapseMail and open Admin > Mailbox backup.\n"
            . "2. Choose \"Fill from recovery kit\" and pick this file, or type the bucket name, bucket ID and path above.\n"
            . "3. Enter an application key ID and key for the bucket. Your saved one works, or create a new one in your\n"
            . "   Backblaze account under Application Keys: this bucket only, file name prefix \"" . $path . "/\", Read and Write.\n"
            . "4. Enter your authenticator code and choose \"Test and connect\". The backups are found and checked with this key.\n"
            . "5. Restore the app data and the mailboxes you need, then take over the backups.\n";
    }

    /** What a kit holds (fields that are missing stay out): key, bucket_name, bucket_id, path */
    public static function kit_parse($text)
    {
        $out = [];
        $map = ['Recovery key' => 'key', 'Bucket name' => 'bucket_name', 'Bucket ID' => 'bucket_id', 'Path' => 'path'];
        foreach (preg_split('/\R/', (string) $text) as $l) {
            if (preg_match('/^(Recovery key|Bucket name|Bucket ID|Path):\s*(\S.*?)\s*$/', $l, $m) && !isset($out[$map[$m[1]]])) {
                $out[$map[$m[1]]] = $m[2];
            }
        }

        return $out;
    }
}
