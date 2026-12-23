<?php
/** Minimal RFC 822 / MIME parser, enough for payment notification mails. */

/**
 * @return array{headers: array<int, array{0:string,1:string}>, text: string, html: string}
 */
function mime_parse(string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    // Strip an mbox "From " line if a pipe gave us one
    if (strncmp($raw, 'From ', 5) === 0) {
        $nl = strpos($raw, "\n");
        $raw = $nl === false ? '' : substr($raw, $nl + 1);
    }
    list($head, $body) = mime_split($raw);
    $headers = mime_headers($head);
    $parts = ['text' => '', 'html' => ''];
    mime_walk($headers, $body, $parts, 0);
    return ['headers' => $headers, 'text' => $parts['text'], 'html' => $parts['html']];
}

function mime_split(string $s): array
{
    $p = strpos($s, "\n\n");
    if ($p === false) {
        return [$s, ''];
    }
    return [substr($s, 0, $p), substr($s, $p + 2)];
}

/** @return array<int, array{0:string,1:string}> lower-case name, unfolded value, in order */
function mime_headers(string $head): array
{
    $out = [];
    $cur = null;
    foreach (explode("\n", $head) as $line) {
        if ($line === '') {
            continue;
        }
        if (($line[0] === ' ' || $line[0] === "\t") && $cur !== null) {
            $out[$cur][1] .= ' ' . trim($line);
            continue;
        }
        $c = strpos($line, ':');
        if ($c === false) {
            continue;
        }
        $out[] = [strtolower(trim(substr($line, 0, $c))), trim(substr($line, $c + 1))];
        $cur = count($out) - 1;
    }
    return $out;
}

function mime_header(array $headers, string $name): string
{
    foreach ($headers as $h) {
        if ($h[0] === $name) {
            return $h[1];
        }
    }
    return '';
}

/** @return string[] all values of a header, top to bottom */
function mime_header_all(array $headers, string $name): array
{
    $o = [];
    foreach ($headers as $h) {
        if ($h[0] === $name) {
            $o[] = $h[1];
        }
    }
    return $o;
}

function mime_param(string $value, string $param): string
{
    if (preg_match('/(?:^|;)\s*' . preg_quote($param, '/') . '\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $value, $m)) {
        return isset($m[2]) && $m[2] !== '' ? $m[2] : $m[1];
    }
    return '';
}

function mime_walk(array $headers, string $body, array &$parts, int $depth): void
{
    if ($depth > 8) {
        return;
    }
    $ct = mime_header($headers, 'content-type');
    $type = strtolower(trim(explode(';', $ct === '' ? 'text/plain' : $ct)[0]));
    if (strpos($type, 'multipart/') === 0) {
        $boundary = mime_param($ct, 'boundary');
        if ($boundary === '') {
            return;
        }
        $chunks = explode('--' . $boundary, $body);
        array_shift($chunks); // preamble
        foreach ($chunks as $chunk) {
            if (strncmp($chunk, '--', 2) === 0) {
                break; // closing boundary
            }
            $chunk = ltrim($chunk, "\n");
            list($h, $b) = mime_split($chunk);
            mime_walk(mime_headers($h), $b, $parts, $depth + 1);
        }
        return;
    }
    if ($type === 'message/rfc822') {
        list($h, $b) = mime_split(ltrim($body, "\n"));
        mime_walk(mime_headers($h), $b, $parts, $depth + 1);
        return;
    }
    if ($type !== 'text/plain' && $type !== 'text/html') {
        return;
    }
    $disp = strtolower(mime_header($headers, 'content-disposition'));
    if (strpos($disp, 'attachment') === 0) {
        return;
    }
    $enc = strtolower(trim(mime_header($headers, 'content-transfer-encoding')));
    if ($enc === 'base64') {
        $body = (string) base64_decode(preg_replace('/\s+/', '', $body));
    } elseif ($enc === 'quoted-printable') {
        $body = quoted_printable_decode(str_replace("\n", "\r\n", $body));
    }
    $charset = strtolower(mime_param($ct, 'charset'));
    $body = mime_to_utf8($body, $charset);
    if ($type === 'text/html') {
        $parts['html'] .= $body . "\n";
    } else {
        $parts['text'] .= $body . "\n";
    }
}

function mime_to_utf8(string $s, string $charset): string
{
    if ($charset === '' || $charset === 'utf-8' || $charset === 'us-ascii' || $charset === 'utf8') {
        return $s;
    }
    if (function_exists('mb_convert_encoding')) {
        $r = @mb_convert_encoding($s, 'UTF-8', $charset);
        if (is_string($r)) {
            return $r;
        }
    }
    if (function_exists('iconv')) {
        $r = @iconv($charset, 'UTF-8//IGNORE', $s);
        if (is_string($r)) {
            return $r;
        }
    }
    return $s;
}

/** Decode =?charset?B/Q?...?= words */
function mime_decode_words(string $s): string
{
    $s = preg_replace('/\?=\s+=\?/', '?==?', $s);
    return (string) preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', function ($m) {
        $cs = strtolower($m[1]);
        if (strtoupper($m[2]) === 'B') {
            $t = (string) base64_decode($m[3]);
        } else {
            $t = quoted_printable_decode(str_replace('_', ' ', $m[3]));
        }
        return mime_to_utf8($t, $cs);
    }, $s);
}

/** "Name <a@b.c>" -> a@b.c */
function mime_address(string $v): string
{
    $v = mime_decode_words($v);
    if (preg_match('/<([^<>@\s]+@[^<>\s]+)>/', $v, $m)) {
        return strtolower(trim($m[1]));
    }
    if (preg_match('/([A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+)/', $v, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

/** Readable single-line text from html + plain parts. */
function mime_body_text(array $mail): string
{
    $txt = '';
    if (trim($mail['html']) !== '') {
        $html = $mail['html'];
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = preg_replace('#<br\s*/?>|</(p|div|tr|td|th|li|h[1-6]|table)>#i', "\n", $html);
        $txt .= html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8') . "\n";
    }
    $txt .= $mail['text'];
    $txt = str_replace(["\u{00A0}", "\u{200B}", "\u{200C}", "\u{FEFF}"], ' ', $txt);
    $txt = preg_replace('/[ \t\r\n]+/u', ' ', $txt);
    return trim((string) $txt);
}
