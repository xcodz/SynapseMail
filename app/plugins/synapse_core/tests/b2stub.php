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

// A small stand-in for the Backblaze B2 native API (v4) for the self test, run by PHP's built-in server:
//   B2STUB_DIR=/tmp/x php -S 127.0.0.1:8899 plugins/synapse_core/tests/b2stub.php
// State lives in B2STUB_DIR: files/ (stored bytes) and state.json. ctl.json (written by the test) sets the key's
// restrictions and injects answers: {"faults": {"<call>": [429, 503, "expired", ...]}, "allowed": {...}, "date": "<the
// Date header to send, Backblaze's clock>", ...}.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

const KEY_ID = '00stubkeyid0000000000001';
const APP_KEY = 'K00stubApplicationKey00000000';
const BUCKET_ID = 'b2stubbucket000000000001';
const BUCKET = 'synapse-stub-bucket';

$dir = rtrim((string) getenv('B2STUB_DIR'), '/');
if ($dir === '' || !is_dir($dir)) {
    http_response_code(500);
    exit('B2STUB_DIR missing');
}
@mkdir("$dir/files");
$base = 'http://' . $_SERVER['HTTP_HOST'];
$ctl = json_decode((string) @file_get_contents("$dir/ctl.json"), true) ?: [];
$state = json_decode((string) @file_get_contents("$dir/state.json"), true) ?: ['seq' => 0, 'files' => [], 'calls' => [], 'tokens' => []];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = array_change_key_case(getallheaders(), CASE_LOWER);

$save = static function () use (&$state, $dir) {
    file_put_contents("$dir/state.json", json_encode($state));
};
$answer = static function ($status, $body, array $h = []) use ($save, &$ctl) {
    $save();
    http_response_code($status);
    if (!empty($ctl['date'])) {
        header('Date: ' . gmdate('D, d M Y H:i:s', strtotime($ctl['date'])) . ' GMT'); // Backblaze's clock, as the test sets it
    }
    foreach ($h as $k => $v) {
        header("$k: $v");
    }
    if (is_array($body)) {
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
    } else {
        echo $body;
    }
    exit;
};
$fail = static function ($status, $code, $h = []) use ($answer) {
    $answer($status, ['status' => $status, 'code' => $code, 'message' => "stub $code"], $h);
};
// one injected answer per call, in order: a status, "expired" (401 expired_auth_token), "slow" (429 with Retry-After: 7),
// "busy" (503 with Retry-After: 20), "limit" (400 auth_token_limit), "locked" (401 access_denied, Object Lock), or "ok"
// (this call goes through)
$fault = static function ($call) use (&$ctl, $dir, $fail) {
    if (empty($ctl['faults'][$call])) {
        return;
    }
    $f = array_shift($ctl['faults'][$call]);
    file_put_contents("$dir/ctl.json", json_encode($ctl));
    if ($f === 'ok') {
        return; // this call goes through; the next entries apply to later calls
    }
    if ($f === 'expired') {
        $fail(401, 'expired_auth_token');
    }
    if ($f === 'slow') {
        $fail(429, 'too_many_requests', ['Retry-After' => '7']);
    }
    if ($f === 'busy') {
        $fail(503, 'service_unavailable', ['Retry-After' => '20']);
    }
    if ($f === 'limit') {
        $fail(400, 'auth_token_limit');
    }
    if ($f === 'locked') {
        $fail(401, 'access_denied'); // a file under Object Lock
    }
    $fail((int) $f, (int) $f === 429 ? 'too_many_requests' : ((int) $f === 503 ? 'service_unavailable' : 'internal_error'));
};
$token_ok = static function ($kind) use (&$state, $headers) {
    return in_array($headers['authorization'] ?? '', $state['tokens'][$kind] ?? [], true);
};
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$call = basename($path);
$state['calls'][] = strpos($path, '/upload/') === 0 ? 'b2_upload_file' : (strpos($path, '/file/') === 0 ? 'download' : $call);

if ($path === '/b2api/v4/b2_authorize_account') {
    $fault($call);
    if (($headers['authorization'] ?? '') !== 'Basic ' . base64_encode(KEY_ID . ':' . APP_KEY)) {
        $fail(401, 'unauthorized');
    }
    $tok = 'acct-' . (++$state['seq']);
    $state['tokens']['account'][] = $tok;
    $allowed = ($ctl['allowed'] ?? []) + ['buckets' => [['id' => BUCKET_ID, 'name' => BUCKET]], 'capabilities' => ['listFiles', 'readFiles', 'writeFiles', 'deleteFiles', 'listBuckets'], 'namePrefix' => null];
    $api = $ctl['api_url'] ?? $base;
    $answer(200, ['accountId' => 'stubaccount', 'authorizationToken' => $tok, 'applicationKeyExpirationTimestamp' => null,
        'apiInfo' => ['storageApi' => ['apiUrl' => $api, 'downloadUrl' => $base, 's3ApiUrl' => 'https://s3.example.invalid', 'absoluteMinimumPartSize' => 5000000,
            'recommendedPartSize' => 100000000, 'allowed' => $allowed]]]);
}

if (strpos($path, '/b2api/v4/') === 0) {
    $fault($call);
    if (!$token_ok('account')) {
        $fail(401, 'bad_auth_token');
    }
    if (isset($body['bucketId']) && $body['bucketId'] !== BUCKET_ID) {
        $fail(400, 'bad_bucket_id');
    }
    $list = static function ($versions) use (&$state, $body) {
        $prefix = (string) ($body['prefix'] ?? '');
        $delim = $body['delimiter'] ?? null;
        $start = (string) ($body['startFileName'] ?? '');
        $max = (int) ($body['maxFileCount'] ?? 100);
        $out = [];
        $seen = [];
        $names = array_keys($state['files']);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if (strncmp($name, $prefix, strlen($prefix)) !== 0 || strcmp($name, $start) < 0) {
                continue;
            }
            if ($delim !== null && ($p = strpos($name, $delim, strlen($prefix))) !== false) {
                $folder = substr($name, 0, $p + 1);
                if (!isset($seen[$folder])) {
                    $seen[$folder] = true;
                    $out[] = ['fileName' => $folder, 'fileId' => null, 'action' => 'folder', 'contentLength' => 0, 'uploadTimestamp' => 0];
                }
                continue;
            }
            $vers = $versions ? array_reverse($state['files'][$name]) : [end($state['files'][$name])];
            foreach ($vers as $v) {
                $out[] = ['fileName' => $name, 'fileId' => $v['id'], 'action' => 'upload', 'contentLength' => $v['size'], 'contentSha1' => $v['sha1'], 'uploadTimestamp' => $v['time'] * 1000];
            }
        }
        $next = null;
        if (count($out) > $max) {
            $next = $out[$max]['fileName'];
            $out = array_slice($out, 0, $max);
        }

        return ['files' => $out, 'nextFileName' => $next, 'nextFileId' => $versions && $next !== null ? 'x' : null];
    };
    switch ($call) {
        case 'b2_get_upload_url':
            $tok = 'up-' . (++$state['seq']);
            $state['tokens']['upload'][] = $tok;
            $answer(200, ['bucketId' => BUCKET_ID, 'uploadUrl' => ($ctl['upload_url'] ?? $base) . '/upload/' . BUCKET_ID . '?n=' . $state['seq'], 'authorizationToken' => $tok]);
            // no break: answer() exits
        case 'b2_list_file_names':
            $answer(200, $list(false));
        case 'b2_list_file_versions':
            $answer(200, $list(true));
        case 'b2_delete_file_version':
            $name = (string) ($body['fileName'] ?? '');
            foreach ($state['files'][$name] ?? [] as $i => $v) {
                if ($v['id'] === ($body['fileId'] ?? '')) {
                    array_splice($state['files'][$name], $i, 1);
                    if (!$state['files'][$name]) {
                        unset($state['files'][$name]);
                    }
                    @unlink("$dir/files/{$v['id']}");
                    $answer(200, ['fileId' => $v['id'], 'fileName' => $name]);
                }
            }
            $fail(400, 'file_not_present');
    }
    $fail(400, 'bad_request');
}

if (strpos($path, '/upload/') === 0) {
    $fault('b2_upload_file');
    if (!$token_ok('upload')) {
        $fail(401, 'bad_auth_token');
    }
    $data = (string) file_get_contents('php://input');
    $name = rawurldecode((string) ($headers['x-bz-file-name'] ?? ''));
    if ($name === '' || sha1($data) !== ($headers['x-bz-content-sha1'] ?? '') || strlen($data) !== (int) ($headers['content-length'] ?? -1)) {
        $fail(400, 'bad_request');
    }
    $id = 'f' . (++$state['seq']);
    file_put_contents("$dir/files/$id", $data);
    $state['files'][$name][] = ['id' => $id, 'size' => strlen($data), 'sha1' => sha1($data), 'time' => time()];
    $answer(200, ['fileId' => $id, 'fileName' => $name, 'contentLength' => strlen($data), 'contentSha1' => sha1($data), 'action' => 'upload']);
}

if (strpos($path, '/file/') === 0) {
    $fault('download');
    if (!$token_ok('account')) {
        $fail(401, 'bad_auth_token');
    }
    [$bucket, $name] = array_pad(explode('/', substr($path, 6), 2), 2, '');
    $name = rawurldecode($name);
    if ($bucket !== BUCKET || empty($state['files'][$name])) {
        $fail(404, 'not_found');
    }
    $v = end($state['files'][$name]);
    $sha = !empty($ctl['bad_sha']) ? str_repeat('0', 40) : $v['sha1'];
    $answer(200, (string) file_get_contents("$dir/files/{$v['id']}"), ['X-Bz-Content-Sha1' => $sha, 'Content-Type' => 'application/octet-stream']);
}

$fail(404, 'not_found');
