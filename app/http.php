<?php
/** Tiny HTTP client: uses cURL when present, otherwise PHP streams. */

/**
 * @return array{code:int, body:string, error:string}
 */
function http_request(string $method, string $url, string $body = '', array $headers = [], int $timeout = 20): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'Upigram/' . UPIGRAM_VERSION,
        ]);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $resp === false ? '' : (string) $resp, 'error' => $resp === false ? $err : ''];
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", array_merge($headers, ['User-Agent: Upigram/' . UPIGRAM_VERSION])),
            'content' => $method === 'GET' ? '' : $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0] . ' ', $m)) {
        $code = (int) $m[1];
    }
    $e = error_get_last();
    return ['code' => $code, 'body' => $resp === false ? '' : (string) $resp, 'error' => $resp === false ? (string) ($e['message'] ?? 'request failed') : ''];
}

/** Build a multipart/form-data body. $files: name => [filename, mime, bytes] */
function http_multipart(array $fields, array $files, string &$contentType): string
{
    $b = '----upigram' . bin2hex(random_bytes(8));
    $contentType = 'multipart/form-data; boundary=' . $b;
    $out = '';
    foreach ($fields as $k => $v) {
        if ($v === null) {
            continue;
        }
        $out .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n" . $v . "\r\n";
    }
    foreach ($files as $k => $f) {
        $out .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"; filename=\"{$f[0]}\"\r\nContent-Type: {$f[1]}\r\n\r\n" . $f[2] . "\r\n";
    }
    $out .= "--$b--\r\n";
    return $out;
}
