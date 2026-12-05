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

require_once __DIR__ . '/synapse_store.php';

/**
 * Backblaze B2 through its native API, version 4 (CE-015), with Roundcube's Guzzle client. No SDK.
 *
 * - One sign-in (b2_authorize_account) per run; an expired token is renewed once.
 * - 429 and 503 wait (Retry-After, else 1, 2, 4 ... s) and try again, never past the run's deadline.
 * - An upload that fails for a reason Backblaze lists (401, 408, 5xx, no answer) gets a new upload URL.
 * - The API, download and upload addresses come from Backblaze's answers; only https addresses of backblazeb2.com and
 *   Backblaze's upload pods (pod-<digits>.backblaze.com, where b2_get_upload_url points) are used, so a wrong answer
 *   cannot send the key or a file elsewhere.
 * - Names are sent percent-encoded with "/" kept ("+" becomes %2B).
 */
class synapse_b2 implements synapse_store
{
    public const AUTH_URL = 'https://api.backblazeb2.com';
    /** what a backup key must be allowed to do */
    public const NEEDS = ['listFiles', 'readFiles', 'writeFiles', 'deleteFiles'];
    private const HOSTS = '~^https://(([a-z0-9-]+\.)*backblazeb2\.com|pod-[0-9-]+\.backblaze\.com)(:443)?(/|$)~i';
    private const TRIES = 6;
    private const MAX_WAIT = 64;

    private $cfg;
    private $http;
    private $auth_url;
    private $hosts;
    private $deadline;
    private $hard;
    private $later;
    private $agent;
    private $session = null;
    private $upload = null;
    private $server_time = null;
    /** @var callable seconds => void (tests replace it) */
    public $sleep;
    /** @var callable => float, the current unix time (tests replace it) */
    public $clock;

    /**
     * @param array $cfg key_id, app_key, bucket_id, bucket_name, timeout (seconds per request)
     * @param \GuzzleHttp\Client|null $http a client to use (tests); else Roundcube's
     * @param array $opt deadline (unix time after which no retry starts), hard (the deadline also ends every request: for
     *                   admin pages, which must answer before PHP or the web server gives up), later (the sentence after
     *                   "busy" texts), agent, and for tests: auth_url, hosts, sleep, clock
     */
    public function __construct(array $cfg, $http = null, array $opt = [])
    {
        $this->cfg = $cfg + ['timeout' => 180];
        $this->http = $http;
        $this->auth_url = rtrim((string) ($opt['auth_url'] ?? self::AUTH_URL), '/');
        $this->hosts = (string) ($opt['hosts'] ?? self::HOSTS);
        $this->deadline = isset($opt['deadline']) ? (float) $opt['deadline'] : null;
        $this->hard = !empty($opt['hard']) && $this->deadline !== null;
        $this->later = (string) ($opt['later'] ?? 'It tries again on the next run.');
        $this->agent = (string) ($opt['agent'] ?? 'SynapseMail');
        $this->sleep = $opt['sleep'] ?? static function ($s) { usleep((int) round($s * 1000000)); };
        $this->clock = $opt['clock'] ?? static function () { return microtime(true); };
    }

    /** "+" as %2B, every other special byte encoded, "/" kept */
    public static function encode_name($name)
    {
        return str_replace('%2F', '/', rawurlencode((string) $name));
    }

    /** The sign-in answer's facts (after authorize()): allowed buckets, capabilities, name prefix, key expiry */
    public function allowed()
    {
        return $this->session['allowed'] ?? null;
    }

    public function authorize($fresh = false)
    {
        if ($this->session && !$fresh) {
            return $this->session;
        }
        $this->session = null;
        $this->upload = null;
        for ($try = 0; ; $try++) {
            [$st, $h, $j] = $this->send('GET', $this->auth_url . '/b2api/v4/b2_authorize_account', [
                'headers' => ['Authorization' => 'Basic ' . base64_encode($this->cfg['key_id'] . ':' . $this->cfg['app_key'])],
            ]);
            if ($st === 200) {
                break;
            }
            if ($this->retryable($st) && $this->wait($try, $h)) {
                continue;
            }
            throw $this->error($st, $j, 'authorize');
        }
        $s = is_array($j['apiInfo']['storageApi'] ?? null) ? $j['apiInfo']['storageApi'] : [];
        if (empty($j['authorizationToken']) || !$this->url_ok($s['apiUrl'] ?? '') || !$this->url_ok($s['downloadUrl'] ?? '')) {
            throw new synapse_store_error('Backblaze answered the sign-in in a form SynapseMail does not accept.', 200, 'bad_answer');
        }
        $a = is_array($s['allowed'] ?? null) ? $s['allowed'] : [];

        return $this->session = [
            'token' => (string) $j['authorizationToken'],
            'api' => rtrim($s['apiUrl'], '/'),
            'download' => rtrim($s['downloadUrl'], '/'),
            'allowed' => [
                'buckets' => is_array($a['buckets'] ?? null) ? array_values($a['buckets']) : null,
                'capabilities' => array_values(array_map('strval', (array) ($a['capabilities'] ?? []))),
                'prefix' => isset($a['namePrefix']) && $a['namePrefix'] !== '' ? (string) $a['namePrefix'] : null,
                'expires' => isset($j['applicationKeyExpirationTimestamp']) ? (int) floor($j['applicationKeyExpirationTimestamp'] / 1000) : null,
            ],
        ];
    }

    /** One API call (JSON in, JSON out), with one fresh sign-in for an expired token and waits for 429 and 503 */
    public function api($call, array $params)
    {
        $renewed = false;
        for ($try = 0; ; $try++) {
            $s = $this->authorize();
            [$st, $h, $j] = $this->send('POST', $s['api'] . '/b2api/v4/' . $call, [
                'headers' => ['Authorization' => $s['token'], 'Content-Type' => 'application/json'],
                'body' => json_encode($params, JSON_UNESCAPED_SLASHES),
            ]);
            if ($st === 200 && is_array($j)) {
                return $j;
            }
            if ($st === 401 && in_array($j['code'] ?? '', ['bad_auth_token', 'expired_auth_token'], true) && !$renewed) {
                $renewed = true;
                $this->authorize(true);
                continue;
            }
            if ($this->retryable($st) && $this->wait($try, $h)) {
                continue;
            }
            throw $this->error($st, $j, $call);
        }
    }

    public function put($name, $file)
    {
        $size = @filesize($file);
        $sha1 = @sha1_file($file);
        if ($size === false || $sha1 === false) {
            throw new synapse_store_error('The file to upload could not be read.', 0, 'local');
        }

        return $this->upload($name, static function () use ($file) { return fopen($file, 'rb'); }, $size, $sha1);
    }

    public function put_data($name, $data)
    {
        $data = (string) $data;

        return $this->upload($name, static function () use ($data) { return $data; }, strlen($data), sha1($data));
    }

    private function upload($name, callable $body, $size, $sha1)
    {
        for ($try = 0; ; $try++) {
            if ($this->upload === null) {
                $u = $this->api('b2_get_upload_url', ['bucketId' => $this->cfg['bucket_id']]);
                if (empty($u['authorizationToken']) || !$this->url_ok($u['uploadUrl'] ?? '')) {
                    throw new synapse_store_error('Backblaze gave an upload address SynapseMail does not accept.', 200, 'bad_answer');
                }
                $this->upload = ['url' => $u['uploadUrl'], 'token' => $u['authorizationToken']];
            }
            $b = $body();
            [$st, $h, $j] = $this->send('POST', $this->upload['url'], [
                'headers' => [
                    'Authorization' => $this->upload['token'],
                    'X-Bz-File-Name' => self::encode_name($name),
                    'Content-Type' => 'application/octet-stream',
                    'Content-Length' => (string) $size,
                    'X-Bz-Content-Sha1' => $sha1,
                ],
                'body' => $b,
            ]);
            if (is_resource($b)) {
                @fclose($b);
            }
            if ($st === 200 && is_array($j)) {
                if (($j['contentSha1'] ?? '') !== $sha1 || ($j['fileName'] ?? null) !== (string) $name) {
                    throw new synapse_store_error('Backblaze stored the file with a different name or hash.', 200, 'bad_answer');
                }

                return ['id' => (string) ($j['fileId'] ?? ''), 'size' => (int) ($j['contentLength'] ?? $size)];
            }
            $code = (string) ($j['code'] ?? '');
            // Backblaze: these mean "get a new upload URL and try again" (an expired account token is renewed by api())
            $new_url = $st === 0 || $st === 408 || $st >= 500 || ($st === 401 && in_array($code, ['bad_auth_token', 'expired_auth_token'], true))
                || ($st === 400 && $code === 'auth_token_limit');
            if ($new_url) {
                $this->upload = null;
            }
            if (($new_url || $st === 429) && $this->wait($try, $h)) {
                continue;
            }
            throw $this->error($st, $j, 'upload');
        }
    }

    public function get($name, $sink)
    {
        $renewed = false;
        for ($try = 0; ; $try++) {
            $s = $this->authorize();
            [$st, $h, $j] = $this->send('GET', $s['download'] . '/file/' . rawurlencode($this->cfg['bucket_name']) . '/' . self::encode_name($name), [
                'headers' => ['Authorization' => $s['token']],
                'sink' => $sink,
            ], true);
            if ($st === 200) {
                $want = strtolower((string) ($h['x-bz-content-sha1'][0] ?? ''));
                $want = strpos($want, 'unverified:') === 0 ? substr($want, 11) : $want;
                if (preg_match('/^[0-9a-f]{40}$/', $want) && !hash_equals($want, (string) sha1_file($sink))) {
                    @unlink($sink);
                    throw new synapse_store_error('The downloaded file does not match the hash Backblaze keeps for it.', 200, 'hash');
                }

                return (int) filesize($sink);
            }
            // an error answer was written to the sink: read it, then remove it
            $j = json_decode((string) @file_get_contents($sink, false, null, 0, 65536), true);
            @unlink($sink);
            if ($st === 401 && in_array($j['code'] ?? '', ['bad_auth_token', 'expired_auth_token'], true) && !$renewed) {
                $renewed = true;
                $this->authorize(true);
                continue;
            }
            if ($this->retryable($st) && $this->wait($try, $h)) {
                continue;
            }
            throw $this->error($st, $j, 'download');
        }
    }

    public function get_data($name, $max = 1048576)
    {
        // the app's temp folder (review W-R8): the system one may be outside open_basedir
        $tmp = tempnam(class_exists('synapse_backupengine', false) ? synapse_backupengine::tmp_dir() : sys_get_temp_dir(), 'smb2');
        if ($tmp === false) {
            throw new synapse_store_error('A temporary file cannot be made in temp/ (check that it is writable).', 0, 'tmp');
        }
        try {
            $this->get($name, $tmp);
            if (filesize($tmp) > $max) {
                throw new synapse_store_error('A file in the bucket is larger than expected.', 200, 'too_large');
            }

            return (string) file_get_contents($tmp);
        } catch (synapse_store_error $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        } finally {
            @unlink($tmp);
        }
    }

    public function list($prefix, $delimiter = null, $cursor = null, $max = 1000)
    {
        $p = ['bucketId' => $this->cfg['bucket_id'], 'prefix' => (string) $prefix, 'maxFileCount' => max(1, min(10000, (int) $max))];
        if ($delimiter !== null) {
            $p['delimiter'] = (string) $delimiter;
        }
        if ($cursor !== null && $cursor !== '') {
            $p['startFileName'] = (string) $cursor;
        }
        $j = $this->api('b2_list_file_names', $p);
        $files = [];
        foreach ((array) ($j['files'] ?? []) as $f) {
            $files[] = [
                'name' => (string) ($f['fileName'] ?? ''),
                'id' => (string) ($f['fileId'] ?? ''),
                'size' => (int) ($f['contentLength'] ?? 0),
                'time' => (int) floor(($f['uploadTimestamp'] ?? 0) / 1000),
                'folder' => ($f['action'] ?? '') === 'folder',
            ];
        }

        return ['files' => $files, 'next' => isset($j['nextFileName']) && $j['nextFileName'] !== '' ? (string) $j['nextFileName'] : null];
    }

    public function delete($name, $id = null)
    {
        if ($id !== null) {
            return $this->delete_version($name, $id) ? 1 : 0;
        }
        $n = 0;
        $start = (string) $name;
        $start_id = null;
        do {
            $p = ['bucketId' => $this->cfg['bucket_id'], 'prefix' => (string) $name, 'startFileName' => $start, 'maxFileCount' => 1000];
            if ($start_id !== null) {
                $p['startFileId'] = $start_id;
            }
            $j = $this->api('b2_list_file_versions', $p);
            foreach ((array) ($j['files'] ?? []) as $f) {
                if (($f['fileName'] ?? null) !== (string) $name || empty($f['fileId'])) {
                    continue;
                }
                if (($f['action'] ?? '') === 'start') {
                    $this->api('b2_cancel_large_file', ['fileId' => $f['fileId']]);
                    $n++;
                } elseif ($this->delete_version($name, $f['fileId'])) {
                    $n++;
                }
            }
            $start = $j['nextFileName'] ?? null;
            $start_id = $j['nextFileId'] ?? null;
        } while ($start === (string) $name && $start_id !== null);

        return $n;
    }

    public function server_time()
    {
        return $this->server_time;
    }

    public function versions($prefix, $max = 1000)
    {
        $j = $this->api('b2_list_file_versions', ['bucketId' => $this->cfg['bucket_id'], 'prefix' => (string) $prefix, 'maxFileCount' => max(1, min(10000, (int) $max))]);
        $out = [];
        foreach ((array) ($j['files'] ?? []) as $f) {
            if (!empty($f['fileId']) && ($f['action'] ?? '') !== 'folder') {
                $out[] = ['name' => (string) ($f['fileName'] ?? ''), 'id' => (string) $f['fileId'], 'action' => (string) ($f['action'] ?? '')];
            }
        }

        return $out;
    }

    private function delete_version($name, $id)
    {
        try {
            $this->api('b2_delete_file_version', ['fileName' => (string) $name, 'fileId' => (string) $id]);

            return true;
        } catch (synapse_store_error $e) {
            if ($e->status === 400 && $e->reason === 'file_not_present') {
                return false;
            }
            throw $e;
        }
    }

    public function test($path)
    {
        $facts = [];
        $fail = static function ($step, $text) use (&$facts) {
            return ['ok' => false, 'step' => $step, 'error' => $text, 'facts' => $facts];
        };
        try {
            $s = $this->authorize(true);
        } catch (synapse_store_error $e) {
            return $fail('authorize', $e->getMessage());
        }
        $a = $s['allowed'];
        $facts['bucket_limited'] = $a['buckets'] !== null;
        $facts['prefix'] = $a['prefix'];
        $facts['expires'] = $a['expires'];
        if ($a['buckets'] !== null) {
            $hit = null;
            foreach ($a['buckets'] as $b) {
                if ((string) ($b['id'] ?? '') === (string) $this->cfg['bucket_id']) {
                    $hit = $b;
                }
            }
            if ($hit === null) {
                return $fail('bucket', 'This key is not allowed to use the bucket ID you entered. Check the bucket ID, or use a key made for this bucket.');
            }
            if (isset($hit['name']) && $hit['name'] !== null && (string) $hit['name'] !== (string) $this->cfg['bucket_name']) {
                return $fail('bucket', 'The bucket ID belongs to the bucket "' . $hit['name'] . '", not "' . $this->cfg['bucket_name'] . '".');
            }
        }
        $missing = array_values(array_diff(self::NEEDS, $a['capabilities']));
        if ($missing) {
            return $fail('capabilities', 'The key is missing these rights: ' . implode(', ', $missing) . '. Create a key with "Read and Write" access.');
        }
        $folder = trim((string) $path, '/') . '/';
        if ($a['prefix'] !== null && strpos($folder, $a['prefix']) !== 0) {
            return $fail('prefix', 'The key only allows file names that start with "' . $a['prefix'] . '". Make the path start with it, or use another key.');
        }
        try {
            $this->list($folder, null, null, 1);
        } catch (synapse_store_error $e) {
            return $fail('list', $e->reason === 'bad_bucket_id' ? 'Backblaze does not know this bucket ID.' : $e->getMessage());
        }
        $probe = $folder . '.synapsemail-probe-' . bin2hex(random_bytes(6)) . '.bin';
        $data = random_bytes(16);
        try {
            $up = $this->put_data($probe, $data);
        } catch (synapse_store_error $e) {
            return $fail('write', 'A test file could not be written: ' . $e->getMessage());
        }
        try {
            $back = $this->get_data($probe, 1024);
        } catch (synapse_store_error $e) {
            $back = false;
        }
        try {
            $this->delete($probe, $up['id']);
        } catch (synapse_store_error $e) {
            $facts['probe_left'] = $probe;
        }
        if ($back !== $data) {
            return $fail('read', 'A test file was written but could not be read back by the bucket name "' . $this->cfg['bucket_name'] . '". Check that the name belongs to the bucket ID.');
        }
        if (isset($facts['probe_left'])) {
            return $fail('delete', 'A test file was written and read, but could not be deleted (' . $probe . '). Check that the key may delete files.');
        }

        return ['ok' => true, 'step' => '', 'error' => '', 'facts' => $facts];
    }

    /* ---------------- transport ---------------- */

    /** @return array [status (0 = no answer), headers (lowercase name => values), decoded JSON or null] */
    private function send($method, $url, array $o, $to_sink = false)
    {
        $http = $this->http ?: rcube::get_instance()->get_http_client();
        $o += ['headers' => []];
        $o['headers'] += ['User-Agent' => $this->agent];
        $timeout = (float) $this->cfg['timeout'];
        if ($this->hard) {
            // an admin page: no request may run past the deadline, so the page always answers in time
            $left = $this->deadline - ($this->clock)();
            if ($left < 1) {
                return [0, ['x-error' => ['out of time']], null];
            }
            $timeout = min($timeout, $left);
        }
        $o += ['http_errors' => false, 'allow_redirects' => false, 'timeout' => $timeout, 'connect_timeout' => min(10.0, $timeout)];
        try {
            $r = $http->request($method, $url, $o);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            $msg = preg_match('/cURL error (\d+): ([^(]+)/', $e->getMessage(), $m) ? trim($m[2]) . ' (cURL ' . $m[1] . ')' : 'no answer';

            return [0, ['x-error' => [$msg]], null];
        }
        $h = array_change_key_case($r->getHeaders(), CASE_LOWER);
        $date = isset($h['date'][0]) ? strtotime((string) $h['date'][0]) : false;
        if ($date !== false && $date > 0) {
            $this->server_time = $date;
        }

        return [$r->getStatusCode(), $h, $to_sink ? null : json_decode((string) $r->getBody(), true)];
    }

    private function retryable($status)
    {
        return $status === 0 || $status === 429 || $status === 408 || $status >= 500;
    }

    /** Waits before try $try + 1; false when the tries or the run's time are used up */
    private function wait($try, array $headers)
    {
        if ($try + 1 >= self::TRIES) {
            return false;
        }
        $after = trim((string) ($headers['retry-after'][0] ?? ''));
        $s = ctype_digit($after) ? min(self::MAX_WAIT, (int) $after) : min(self::MAX_WAIT, 2 ** $try);
        if ($this->deadline !== null && ($this->clock)() + $s > $this->deadline) {
            return false;
        }
        ($this->sleep)($s);

        return true;
    }

    private function url_ok($url)
    {
        return is_string($url) && preg_match($this->hosts, $url) && strpos($url, '@') === false;
    }

    /** A failed call as an error with a sentence for the admin (never the key or a token) */
    private function error($status, $j, $call)
    {
        $code = is_array($j) ? (string) ($j['code'] ?? '') : '';
        $known = [
            'unauthorized' => $call === 'authorize' ? 'The application key ID or key is wrong.' : 'The key is not allowed to do this.',
            'unsupported' => 'This key cannot be used with version 4 of the B2 API.',
            'bad_bucket_id' => 'Backblaze does not know this bucket ID.',
            'transaction_cap_exceeded' => 'The Backblaze account reached a transaction cap (Caps & Alerts in your Backblaze account).',
            'storage_cap_exceeded' => 'The Backblaze account reached its storage cap (Caps & Alerts in your Backblaze account).',
            'cap_exceeded' => 'The Backblaze account reached a cap (Caps & Alerts in your Backblaze account).',
            'access_denied' => 'Backblaze refused it: the file is locked (Object Lock) or the key may not do this.',
            'not_found' => 'The file is not in the bucket.',
            'file_not_present' => 'The file is not in the bucket.',
            'too_many_requests' => 'Backblaze asked SynapseMail to slow down. ' . $this->later,
            'service_unavailable' => 'Backblaze is busy right now. ' . $this->later,
        ];
        if ($status === 0) {
            $text = 'Backblaze did not answer in time. ' . $this->later;
        } else {
            $text = $known[$code] ?? ('Backblaze answered ' . $status . ($code !== '' ? ' (' . $code . ')' : '') . '.');
        }
        if ($status === 404 && $code === '') {
            $code = 'not_found';
            $text = $known['not_found'];
        }

        return new synapse_store_error($text, $status, $code);
    }
}
