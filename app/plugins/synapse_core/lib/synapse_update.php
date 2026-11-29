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
 * Updates: a signed release manifest on the update server (release.json + release.json.sig) says which version is
 * newest, and every release zip carries a signed list of its files (SYNAPSEMAIL-RELEASE.json + .sig, Ed25519 via
 * libsodium). An update, downloaded or uploaded by the admin, is installed only when that signature is valid, the
 * version is newer and every file matches its hash. Everything is fetched over https only, redirects included.
 */
class synapse_update
{
    // release signing public key; the private key never leaves the release machine. The build signs with this one.
    public const PUBLIC_KEY = 'xOVkjBQXNYQw8ER4+vako4ed+cDYrj0LJPYfMqaTyxM=';
    // further keys accepted while the signing key changes (CORE-009): during the change both keys are listed for at
    // least one release, so installs that update in between accept releases signed with either
    public const PUBLIC_KEYS_EXTRA = [];
    public const PACKAGE_MANIFEST = 'SYNAPSEMAIL-RELEASE.json';
    public const PACKAGE_SIG = 'SYNAPSEMAIL-RELEASE.sig';
    public const MAX_ZIP = 64 * 1048576;
    public const MAX_FILE = 24 * 1048576;
    public const MAX_TOTAL = 256 * 1048576;
    public const MAX_FILES = 20000;
    // what a signed document is (CORE-009): a signature over one kind of document is never taken for another
    public const TYPE_RELEASE = 'synapsemail-release';
    public const TYPE_PACKAGE = 'synapsemail-package';
    // an update never removes anything under these folders, whatever the file lists say (CORE-016)
    public const NEVER_REMOVE = '#^(config|db|logs|temp)/#';
    // written before the first file changes and removed when all are done; held locked meanwhile (CORE-007)
    public const JOURNAL = 'db/update-journal.json';
    // per-install files and data: an update never writes them
    public const KEEP = '#^(config/(synapse\.inc\.php|config\.local\.inc\.php|installed\.lock|ADMIN-URL\.txt)|setup\.key|db/(?!\.htaccess$).+|logs/(?!\.htaccess$).+|temp/(?!\.htaccess$).+)$#';

    /**
     * @param string|null $seen highest version this install has seen on the update server: an older list is refused
     * @return array ['latest' => manifest, 'newer' => bool, 'stale' => bool] or ['error' => text]
     */
    public static function check($url, $current, $seen = null)
    {
        if (!preg_match('#^https://[^/\s]+/#i', (string) $url)) {
            return ['error' => 'Update server not set.'];
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return ['error' => 'PHP sodium extension missing: signatures cannot be checked.'];
        }
        $json = self::fetch($url);
        $sig = self::fetch($url . '.sig');
        if ($json === null || $sig === null) {
            return ['error' => 'Could not reach the update server.'];
        }

        return self::judge(self::verify($json, $sig, self::accepted_keys()), $current, $seen);
    }

    /** The answer of check() for a verified manifest (null: not valid) */
    public static function judge(?array $m, $current, $seen = null)
    {
        if ($m === null) {
            return ['error' => 'The release manifest is not correctly signed or not a SynapseMail release list: ignored.'];
        }
        if ($seen !== null && version_compare($m['version'], (string) $seen, '<')) {
            return ['error' => "The update server offers {$m['version']}, older than {$seen} seen before: ignored."];
        }

        return ['latest' => $m, 'newer' => version_compare($m['version'], (string) $current, '>'), 'stale' => self::stale($m)];
    }

    /** A release list past its signed expiry: the update server may be holding back a newer release */
    public static function stale(array $m, $now = null)
    {
        $exp = isset($m['expires']) ? strtotime((string) $m['expires']) : false;

        return $exp !== false && $exp < ($now ?? time());
    }

    /** Parsed manifest when the signature and the fields are valid, else null */
    public static function verify($json, $sig_b64, $public_b64)
    {
        if (!self::signed($json, $sig_b64, $public_b64)) {
            return null;
        }
        $m = json_decode((string) $json, true);
        if (!is_array($m) || ($m['product'] ?? '') !== 'SynapseMail' || ($m['type'] ?? '') !== self::TYPE_RELEASE
            || strtotime((string) ($m['expires'] ?? '')) === false
            || !preg_match('/^\d+\.\d+(\.\d+)?$/', (string) ($m['version'] ?? ''))
            || !preg_match('#^https://#', (string) ($m['url'] ?? '')) || !preg_match('/^[0-9a-f]{64}$/', (string) ($m['sha256'] ?? ''))) {
            return null;
        }

        return $m;
    }

    /** @return string[] every release key this version accepts, the signing key first */
    public static function accepted_keys()
    {
        return array_values(array_unique(array_merge([self::PUBLIC_KEY], self::PUBLIC_KEYS_EXTRA)));
    }

    /** @param string|string[] $public_b64 one key, or several of which any may have signed */
    private static function signed($data, $sig_b64, $public_b64)
    {
        $sig = base64_decode(trim((string) $sig_b64), true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        foreach ((array) $public_b64 as $key) {
            $pub = base64_decode((string) $key, true);
            if (strlen((string) $pub) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($sig, (string) $data, (string) $pub)) {
                return true;
            }
        }

        return false;
    }

    /** Small GET with certificate checks; https only, and redirects are followed here so none can lead to http */
    private static function fetch($url, $max = 65536, $timeout = 6, $to = null)
    {
        $ctx = stream_context_create([
            'http' => ['timeout' => $timeout, 'follow_location' => 0, 'header' => "User-Agent: SynapseMail-update\r\n", 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        for ($hop = 0, $in = false; $hop <= 3; $hop++) {
            if (!preg_match('#^https://#i', (string) $url) || !($in = @fopen($url, 'rb', false, $ctx))) {
                return null;
            }
            $head = stream_get_meta_data($in)['wrapper_data'] ?? [];
            $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($head[0] ?? ''), $m) ? (int) $m[1] : 0;
            if ($status === 200) {
                break;
            }
            fclose($in);
            $in = false;
            $next = preg_grep('/^Location:/i', $head);
            if (!in_array($status, [301, 302, 303, 307, 308], true) || !$next) {
                return null;
            }
            $url = trim(substr((string) reset($next), 9));
        }
        if (!$in) {
            return null;
        }
        if ($to === null) {
            $data = stream_get_contents($in, $max);
            fclose($in);

            return $data === false ? null : $data;
        }
        $out = $in ? @fopen($to, 'wb') : false;
        $n = $in && $out ? stream_copy_to_stream($in, $out, $max + 1) : false;
        $in && fclose($in);
        $out && fclose($out);

        return $n === false || $n > $max ? null : $to;
    }

    /** Download the release named by a verified manifest into $dir; the file must match the signed sha256 */
    public static function download(array $m, $dir)
    {
        $file = rtrim($dir, '/') . '/sm-update-' . bin2hex(random_bytes(6)) . '.zip';
        if (self::fetch($m['url'], self::MAX_ZIP, 120, $file) === null) {
            @unlink($file);
            throw new RuntimeException('Could not download the update. Try again later or upload the zip.');
        }
        if (!hash_equals($m['sha256'], hash_file('sha256', $file))) {
            @unlink($file);
            throw new RuntimeException('The downloaded file does not match the signed release: not installed.');
        }

        return $file;
    }

    /**
     * Open a release zip and check it completely before anything is written.
     *
     * @return array ['zip' => ZipArchive, 'version' => string, 'files' => [path => sha256], 'notes' => string]
     */
    public static function open($file, $current, $public_b64 = null)
    {
        $public_b64 = $public_b64 ?? self::accepted_keys();
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP zip extension is missing: install updates by extracting the zip in File Manager.');
        }
        if (!is_file($file) || filesize($file) > self::MAX_ZIP) {
            throw new RuntimeException('Not a SynapseMail update (missing or larger than 64 MB).');
        }
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Not a zip file.');
        }
        $json = $zip->getFromName(self::PACKAGE_MANIFEST, 4 * 1048576);
        $sig = $zip->getFromName(self::PACKAGE_SIG, 1024);
        if ($json === false || $sig === false) {
            throw new RuntimeException('This zip has no SynapseMail signature. Use the zip from GitHub Releases or the update server.');
        }
        if (!self::signed($json, $sig, $public_b64)) {
            throw new RuntimeException('The signature of this zip is not valid: it was changed or not made by SynapseCyber.');
        }
        $m = json_decode($json, true);
        if (!is_array($m) || ($m['product'] ?? '') !== 'SynapseMail' || ($m['type'] ?? '') !== self::TYPE_PACKAGE
            || !preg_match('/^\d+\.\d+(\.\d+)?$/', (string) ($m['version'] ?? ''))
            || !is_array($m['files'] ?? null) || count($m['files']) > self::MAX_FILES) {
            throw new RuntimeException('The release list in this zip is not valid.');
        }
        if (!version_compare($m['version'], $current, '>')) {
            throw new RuntimeException("This is version {$m['version']}; version {$current} is installed. Only newer versions can be installed.");
        }
        foreach ($m['files'] as $path => $sha) {
            if (!self::safe_path($path) || !preg_match('/^[0-9a-f]{64}$/', (string) $sha)) {
                throw new RuntimeException('The release list contains an unsafe path: ' . substr((string) $path, 0, 80));
            }
        }
        // every entry must be listed (or be a folder or the signature itself) and be a plain file of sane size
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $name = $st['name'];
            if (substr($name, -1) === '/' || $name === self::PACKAGE_MANIFEST || $name === self::PACKAGE_SIG) {
                continue;
            }
            if (!isset($m['files'][$name])) {
                throw new RuntimeException('The zip contains a file that is not in the signed list: ' . substr($name, 0, 80));
            }
            if ($zip->getExternalAttributesIndex($i, $os, $attr) && $os === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                throw new RuntimeException('The zip contains a link: ' . substr($name, 0, 80));
            }
            $total += $st['size'];
            if ($st['size'] > self::MAX_FILE || $total > self::MAX_TOTAL) {
                throw new RuntimeException('The zip unpacks to more data than a SynapseMail release.');
            }
        }

        return ['zip' => $zip, 'version' => $m['version'], 'files' => $m['files'], 'notes' => (string) ($m['notes'] ?? ''), 'json' => $json, 'sig' => $sig];
    }

    public static function safe_path($path)
    {
        $path = (string) $path;

        return $path !== '' && strlen($path) < 400 && $path[0] !== '/' && strpos($path, '\\') === false && strpos($path, "\0") === false
            && !preg_match('#(^|/)\.\.?(/|$)#', $path) && !preg_match('#//#', $path) && !preg_match('/[\x00-\x1f]/', $path);
    }

    /**
     * Install an opened package into $root. Writes only files that differ, never per-install files, keeps
     * cPanel's PHP handler block in .htaccess files and saves the replaced files to $rollback_zip first.
     * Files of the previous release that this one no longer has are removed (CORE-016): only those listed in the
     * installed, correctly signed release list, unchanged since, and never under config/, db/, logs/ or temp/.
     * The new signed list is written into the install, so the next update knows what this one installed.
     * On a write error the replaced and removed files are put back.
     *
     * @return array ['changed' => n, 'added' => n, 'removed' => n, 'rollback' => path]
     */
    public static function apply(array $pkg, $root, $rollback_zip, $public_b64 = null, array $meta = [])
    {
        $root = rtrim($root, '/') . '/';
        $zip = $pkg['zip'];
        $plan = [];
        foreach ($pkg['files'] as $path => $sha) {
            if (preg_match(self::KEEP, $path)) {
                continue;
            }
            $data = $zip->getFromName($path);
            if ($data === false || !hash_equals($sha, hash('sha256', $data))) {
                throw new RuntimeException('A file in the zip does not match the signed list: ' . $path);
            }
            $target = $root . $path;
            $old = is_file($target) ? (string) file_get_contents($target) : null;
            if ($old !== null && basename($path) === '.htaccess') {
                $data = self::keep_handler($data, $old);
            }
            if ($old !== null && hash_equals(hash('sha256', $old), hash('sha256', $data))) {
                continue;
            }
            $plan[$path] = [$data, $old];
        }
        // the signed list itself goes into the install (not part of its own list)
        if (isset($pkg['json'], $pkg['sig'])) {
            foreach ([self::PACKAGE_MANIFEST => $pkg['json'], self::PACKAGE_SIG => $pkg['sig']] as $path => $data) {
                $old = is_file($root . $path) ? (string) file_get_contents($root . $path) : null;
                if ($old !== $data) {
                    $plan[$path] = [$data, $old];
                }
            }
        }
        $remove = self::dropped($root, $pkg['files'], $public_b64);
        // every target must be writable before the first write
        $blocked = [];
        foreach (array_merge(array_keys($plan), array_keys($remove)) as $path) {
            $target = $root . $path;
            $dir = dirname($target);
            while (!is_dir($dir) && $dir !== dirname($dir)) {
                $dir = dirname($dir);
            }
            if (is_file($target) ? !is_writable($target) || (isset($remove[$path]) && !is_writable($dir)) : !is_writable($dir)) {
                $blocked[] = $path;
            }
        }
        if ($blocked) {
            throw new RuntimeException('PHP cannot write ' . count($blocked) . ' file(s), e.g. ' . implode(', ', array_slice($blocked, 0, 3))
                . '. Fix the file owner/permissions or extract the zip in File Manager. Nothing was changed.');
        }
        if (!$plan && !$remove) {
            return ['changed' => 0, 'added' => 0, 'removed' => 0, 'rollback' => null];
        }
        // rollback copy of what is replaced or removed, plus the list of new files
        $rb = new ZipArchive();
        if ($rb->open($rollback_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot write the rollback copy (' . basename($rollback_zip) . '). Nothing was changed.');
        }
        $added = [];
        foreach ($plan as $path => [, $old]) {
            if ($old === null) {
                $added[] = $path;
            } else {
                $rb->addFromString($path, $old);
            }
        }
        foreach ($remove as $path => $old) {
            $rb->addFromString($path, $old);
        }
        $rb->addFromString('ROLLBACK-NEW-FILES.txt', implode("\n", $added) . "\n");
        $rb->addFromString('ROLLBACK-REMOVED-FILES.txt', implode("\n", array_keys($remove)) . "\n");
        if (!$rb->close()) {
            throw new RuntimeException('Cannot write the rollback copy. Nothing was changed.');
        }
        @chmod($rollback_zip, 0600);

        // journal: if this process dies before the end (time limit, crash), the next request finds it unlocked and
        // puts the previous files back (recover)
        $jh = @fopen($root . self::JOURNAL, 'c+');
        if (!$jh || !flock($jh, LOCK_EX)) {
            throw new RuntimeException('Cannot write db/' . basename(self::JOURNAL) . '. Nothing was changed.');
        }
        ftruncate($jh, 0);
        fwrite($jh, json_encode(['rollback' => basename($rollback_zip), 'sha256' => hash_file('sha256', $rollback_zip), 'to' => $pkg['version'] ?? '',
            'started' => time()] + $meta));
        fflush($jh);
        $journal_done = static function () use ($jh, $root) {
            // emptied first: a recover() that opened the file before the unlink then finds nothing to do (A5)
            ftruncate($jh, 0);
            fflush($jh);
            @unlink($root . self::JOURNAL);
            flock($jh, LOCK_UN);
            fclose($jh);
        };

        $done = [];
        $undo = static function () use (&$done, $root) {
            foreach ($done as $p => $prev) {
                if ($prev === null) {
                    @unlink($root . $p);
                } else {
                    (is_dir(dirname($root . $p)) || @mkdir(dirname($root . $p), 0755, true)) && @file_put_contents($root . $p, $prev);
                }
            }
        };
        foreach ($plan as $path => [$data, $old]) {
            $target = $root . $path;
            $tmp = $target . '.sm-' . bin2hex(random_bytes(4));
            $ok = (is_dir(dirname($target)) || @mkdir(dirname($target), 0755, true))
                && @file_put_contents($tmp, $data) === strlen($data) && @chmod($tmp, 0644) && @rename($tmp, $target);
            if (!$ok) {
                @unlink($tmp);
                $undo();
                $journal_done();
                throw new RuntimeException("Writing {$path} failed. The previous files were put back.");
            }
            $done[$path] = $old;
        }
        foreach ($remove as $path => $old) {
            if (!@unlink($root . $path)) {
                $undo();
                $journal_done();
                throw new RuntimeException("Removing {$path} failed. The previous files were put back.");
            }
            $done[$path] = $old;
            // folders the removed files leave empty go too (rmdir refuses folders that still hold anything)
            for ($dir = dirname($path); $dir !== '.' && $dir !== '' && !preg_match(self::NEVER_REMOVE, $dir . '/'); $dir = dirname($dir)) {
                if (!@rmdir($root . $dir)) {
                    break;
                }
            }
        }
        $journal_done();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        // the signed list itself is not counted as a changed or new file
        $meta = array_intersect_key($plan, [self::PACKAGE_MANIFEST => 1, self::PACKAGE_SIG => 1]);
        $meta_new = count(array_intersect($added, [self::PACKAGE_MANIFEST, self::PACKAGE_SIG]));

        return ['changed' => count($plan) - count($added) - (count($meta) - $meta_new), 'added' => count($added) - $meta_new, 'removed' => count($remove),
            'rollback' => $rollback_zip];
    }

    /**
     * Files of the installed release that the new list no longer has: path => current content. Only from a release
     * list in $root with a valid signature, only files unchanged since (same SHA-256), never per-install files and
     * never anything under config/, db/, logs/ or temp/.
     */
    public static function dropped($root, array $new_files, $public_b64 = null)
    {
        $public_b64 = $public_b64 ?? self::accepted_keys();
        $root = rtrim($root, '/') . '/';
        $json = @file_get_contents($root . self::PACKAGE_MANIFEST, false, null, 0, 4 * 1048576);
        $sig = @file_get_contents($root . self::PACKAGE_SIG, false, null, 0, 1024);
        if ($json === false || $sig === false || !self::signed($json, $sig, $public_b64)) {
            return [];
        }
        $old = json_decode($json, true);
        if (!is_array($old) || ($old['product'] ?? '') !== 'SynapseMail' || !is_array($old['files'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($old['files'] as $path => $sha) {
            $path = (string) $path;
            if (isset($new_files[$path]) || !self::safe_path($path) || preg_match(self::KEEP, $path) || preg_match(self::NEVER_REMOVE, $path)
                || in_array($path, [self::PACKAGE_MANIFEST, self::PACKAGE_SIG], true) || !is_file($root . $path) || is_link($root . $path)
                || strpos((string) realpath(dirname($root . $path)) . '/', (string) realpath($root) . '/') !== 0) {
                // a link anywhere on the path (a folder that points elsewhere) never leads a removal out of the install
                continue;
            }
            $data = (string) file_get_contents($root . $path);
            if (hash_equals((string) $sha, hash('sha256', $data))) {
                $out[$path] = $data;
            }
        }

        return $out;
    }

    /**
     * An update that stopped half way (CORE-007): when the journal is there and no process holds its lock, the
     * previous files are put back from the rollback copy it names. Returns what was done, or null when there was
     * nothing to recover (or an update is still running).
     */
    public static function recover($root, $schema_now = null, $rc_schema_now = null)
    {
        $root = rtrim($root, '/') . '/';
        $file = $root . self::JOURNAL;
        if (!is_file($file) || !($jh = @fopen($file, 'r+'))) {
            return null;
        }
        if (!flock($jh, LOCK_EX | LOCK_NB)) {
            fclose($jh); // an update is writing files right now

            return null;
        }
        $release = static function () use ($jh) {
            flock($jh, LOCK_UN);
            fclose($jh);
        };
        // the lock may be on a journal that a finished update removed after this request opened it: only the file
        // that is still at that path counts (A5)
        clearstatcache(true, $file);
        $now = @stat($file);
        if (!$now || $now['ino'] !== fstat($jh)['ino'] || $now['dev'] !== fstat($jh)['dev']) {
            $release();

            return null;
        }
        $job = json_decode((string) stream_get_contents($jh), true);
        // empty: the journal was just created and not written yet (or is damaged); a failed try waits 5 minutes
        if (!is_array($job) || (int) ($job['failed'] ?? 0) > time() - 300) {
            $release();

            return null;
        }
        $out = ['to' => (string) ($job['to'] ?? ''), 'restored' => 0, 'failed' => 0, 'error' => null];
        $zip = basename((string) ($job['rollback'] ?? ''));
        if (!preg_match('/^rollback-v[0-9.]+-\d{8}-\d{6}\.zip$/', $zip) || !is_file($root . 'db/' . $zip)
            || (isset($job['sha256']) && !hash_equals((string) $job['sha256'], (string) hash_file('sha256', $root . 'db/' . $zip)))) {
            $out['error'] = 'the update journal names no valid rollback copy';
        } elseif (($schema_now !== null && isset($job['schema_before']) && (int) $schema_now > (int) $job['schema_before'])
            || ($rc_schema_now !== null && isset($job['rc_schema_before']) && (int) $rc_schema_now > (int) $job['rc_schema_before'])) {
            // the database (SynapseMail's or Roundcube's tables) was already updated for the new version: old files on
            // it would be wrong (U1, A4)
            $out['error'] = 'the database is already updated, so the previous files cannot be put back';
        } else {
            try {
                $rb = self::rollback($root, $root . 'db/' . $zip);
                $out['restored'] = $rb['restored'];
                $out['failed'] = count($rb['failed']);
                if ($rb['failed']) {
                    $out['error'] = count($rb['failed']) . ' files could not be put back (e.g. ' . implode(', ', array_slice($rb['failed'], 0, 3)) . ')';
                }
            } catch (RuntimeException $e) {
                $out['error'] = $e->getMessage();
            }
        }
        if ($out['error'] !== null) {
            // kept, so the next try (after 5 minutes) and the admin panel know the install is mixed
            ftruncate($jh, 0);
            rewind($jh);
            fwrite($jh, json_encode($job + ['failed' => time(), 'error' => $out['error']], JSON_UNESCAPED_SLASHES));
            $job['failed'] = time();
            fflush($jh);
        } else {
            @unlink($file);
        }
        $release();

        return $out;
    }

    /** The update journal (for the admin panel), or null when there is none */
    public static function journal($root)
    {
        $file = rtrim($root, '/') . '/' . self::JOURNAL;
        if (!is_file($file)) {
            return null;
        }
        $job = json_decode((string) @file_get_contents($file, false, null, 0, 65536), true);

        return is_array($job) ? $job : [];
    }

    /**
     * Removes the update journal (A3): only when no update holds its lock. True when it is gone.
     */
    public static function clear_journal($root)
    {
        $file = rtrim($root, '/') . '/' . self::JOURNAL;
        if (!is_file($file)) {
            return true;
        }
        if (!($jh = @fopen($file, 'r+'))) {
            return false;
        }
        if (!flock($jh, LOCK_EX | LOCK_NB)) {
            fclose($jh); // an update is writing files right now

            return false;
        }
        ftruncate($jh, 0); // a process that opened it before the unlink finds it empty (A5)
        $ok = @unlink($file);
        flock($jh, LOCK_UN);
        fclose($jh);

        return $ok;
    }

    /**
     * Whether the files of the install are exactly those of the signed release list it holds for $version (A3): the
     * list's signature is valid, it is for $version, and every listed file is there with its SHA-256 (.htaccess files
     * may carry the cPanel PHP handler block). Per-install files are not compared.
     *
     * @return array ok, checked (files compared), bad (the first 5 files missing or different)
     */
    public static function installed_intact($root, $version, $public_b64 = null)
    {
        $public_b64 = $public_b64 ?? self::accepted_keys();
        $root = rtrim($root, '/') . '/';
        $out = ['ok' => false, 'checked' => 0, 'bad' => []];
        $json = @file_get_contents($root . self::PACKAGE_MANIFEST, false, null, 0, 4 * 1048576);
        $sig = @file_get_contents($root . self::PACKAGE_SIG, false, null, 0, 1024);
        $m = $json !== false && $sig !== false && self::signed($json, $sig, $public_b64) ? json_decode($json, true) : null;
        if (!is_array($m) || ($m['product'] ?? '') !== 'SynapseMail' || (string) ($m['version'] ?? '') !== (string) $version || !is_array($m['files'] ?? null)) {
            $out['bad'][] = self::PACKAGE_MANIFEST;

            return $out;
        }
        $failed = 0;
        foreach ($m['files'] as $path => $sha) {
            $path = (string) $path;
            if (!self::safe_path($path) || preg_match(self::KEEP, $path)) {
                continue;
            }
            $out['checked']++;
            $data = is_file($root . $path) ? @file_get_contents($root . $path) : false;
            if ($data !== false && basename($path) === '.htaccess') {
                $data = preg_replace('/\n*# php -- BEGIN cPanel-generated handler.*?# php -- END cPanel-generated handler[^\n]*\n?/s', "\n", $data);
                $ok = hash_equals((string) $sha, hash('sha256', $data)) || hash_equals((string) $sha, hash('sha256', rtrim($data, "\n") . "\n"));
            } else {
                $ok = $data !== false && hash_equals((string) $sha, hash('sha256', $data));
            }
            if (!$ok) {
                $failed++;
                if (count($out['bad']) < 5) {
                    $out['bad'][] = $path;
                }
            }
        }
        $out['ok'] = $failed === 0 && $out['checked'] > 0;

        return $out;
    }

    /**
     * Puts an install back as it was before an update, from the rollback copy: replaced and removed files are
     * written back (through a temporary file and a rename), files the update added are removed. Returns the number
     * restored and the files that could not be written or removed.
     */
    public static function rollback($root, $rollback_zip)
    {
        $root = rtrim($root, '/') . '/';
        $zip = new ZipArchive();
        if (!is_file($rollback_zip) || $zip->open($rollback_zip, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The rollback copy ' . basename($rollback_zip) . ' cannot be opened.');
        }
        $n = 0;
        $failed = [];
        $new = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === 'ROLLBACK-NEW-FILES.txt') {
                $new = array_filter(explode("\n", (string) $zip->getFromIndex($i)));
                continue;
            }
            if ($name === 'ROLLBACK-REMOVED-FILES.txt' || substr($name, -1) === '/' || !self::safe_path($name) || preg_match(self::KEEP, $name)) {
                continue;
            }
            // written next to the file, then renamed: PHP never runs a half-written file
            $target = $root . $name;
            $data = (string) $zip->getFromIndex($i);
            $tmp = $target . '.sm-' . bin2hex(random_bytes(4));
            if ((is_dir(dirname($target)) || @mkdir(dirname($target), 0755, true)) && @file_put_contents($tmp, $data) === strlen($data)
                && @chmod($tmp, 0644) && @rename($tmp, $target)) {
                $n++;
            } else {
                @unlink($tmp);
                $failed[] = $name;
            }
        }
        $zip->close();
        foreach ($new as $path) {
            if (self::safe_path($path) && !preg_match(self::KEEP, $path) && is_file($root . $path) && !@unlink($root . $path)) {
                $failed[] = $path;
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return ['restored' => $n, 'failed' => $failed];
    }

    /** cPanel MultiPHP writes its PHP version handler into .htaccess: keep it when the file is replaced */
    public static function keep_handler($new, $old)
    {
        if (preg_match('/\n?# php -- BEGIN cPanel-generated handler.*?# php -- END cPanel-generated handler[^\n]*\n?/s', $old, $m)
            && strpos($new, '# php -- BEGIN cPanel-generated handler') === false) {
            return rtrim($new, "\n") . "\n\n" . trim($m[0], "\n") . "\n";
        }

        return $new;
    }
}
