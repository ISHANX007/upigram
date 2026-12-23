<?php
/** Small helpers used everywhere. PHP 7.4 compatible. */

function config_path(): string
{
    return UPIGRAM_APP . '/config.php';
}

function cfg(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = [];
        if (is_file(config_path())) {
            $c = include config_path();
            if (is_array($c)) {
                $cfg = $c;
            }
        }
    }
    return $cfg;
}

function db_path(): string
{
    $c = cfg();
    if (empty($c['data_dir']) || empty($c['db_file'])) {
        return '';
    }
    return rtrim($c['data_dir'], '/') . '/' . $c['db_file'];
}

function is_installed(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $p = db_path();
    if ($p === '' || !is_file($p)) {
        return $ok = false;
    }
    try {
        $n = (int) db()->query('SELECT COUNT(*) FROM admins')->fetchColumn();
        return $ok = $n > 0;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Paise (int) to "1,234.50" */
/** Paise to Indian grouping: 123456789 -> "12,34,567.89" */
function money_plain(int $paise): string
{
    $neg = $paise < 0;
    $paise = abs($paise);
    $r = (string) intdiv($paise, 100);
    $dec = str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
    if (strlen($r) > 3) {
        $last3 = substr($r, -3);
        $rest = substr($r, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $r = $rest . ',' . $last3;
    }
    return ($neg ? '-' : '') . $r . '.' . $dec;
}

function money(int $paise): string
{
    return "\u{20B9}" . money_plain($paise);
}

/** "₹1,234.5", "Rs 100", "100" -> paise int, or null if invalid */
function parse_amount($str): ?int
{
    $s = trim((string) $str);
    $s = str_replace(["\u{20B9}", ',', ' ', "\u{00A0}"], '', $s);
    $s = preg_replace('/^(rs\.?|inr)/i', '', $s);
    if (!preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/', $s, $m)) {
        return null;
    }
    $rupees = (int) $m[1];
    $p = isset($m[2]) ? str_pad($m[2], 2, '0') : '00';
    return $rupees * 100 + (int) $p;
}

function rand_token(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on') {
        return true;
    }
    return false;
}

/** Base URL of the upigram folder, detected from the current request. */
function detect_base_url(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host);
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
    $dir = str_replace('\\', '/', dirname($script));
    // strip /admin when called from admin pages
    $dir = preg_replace('#/admin$#', '', $dir);
    $dir = rtrim($dir, '/');
    return (is_https() ? 'https' : 'http') . '://' . $host . $dir;
}

function base_url(): string
{
    if (is_installed()) {
        $u = trim((string) setting('site_url', ''));
        if ($u !== '') {
            return rtrim($u, '/');
        }
    }
    return detect_base_url();
}

function app_log(string $level, string $msg): void
{
    try {
        $st = db()->prepare('INSERT INTO logs (ts, level, msg) VALUES (?, ?, ?)');
        $st->execute([time(), $level, mb_substr_safe($msg, 0, 2000)]);
        if (random_int(1, 50) === 1) {
            db()->exec('DELETE FROM logs WHERE id < (SELECT MAX(id) - 2000 FROM logs)');
        }
    } catch (Throwable $e) {
        // ignore
    }
}

function mb_substr_safe(string $s, int $start, int $len): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, $start, $len, 'UTF-8');
    }
    return substr($s, $start, $len);
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fmt_time($ts): string
{
    if (!$ts) {
        return '-';
    }
    return date('d M Y, h:i A', (int) $ts);
}

function fmt_ago($ts): string
{
    if (!$ts) {
        return 'never';
    }
    $d = time() - (int) $ts;
    if ($d < 60) {
        return 'just now';
    }
    if ($d < 3600) {
        return floor($d / 60) . ' min ago';
    }
    if ($d < 86400) {
        return floor($d / 3600) . ' hr ago';
    }
    return floor($d / 86400) . ' days ago';
}

function security_headers(bool $allowInlineData = true): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
}

/** Domain part of an email address, lower case. */
function email_domain(string $addr): string
{
    $p = strrpos($addr, '@');
    return $p === false ? '' : strtolower(trim(substr($addr, $p + 1), " >\t"));
}

/** true if $domain equals $allowed or is a subdomain of it */
function domain_matches(string $domain, string $allowed): bool
{
    $domain = strtolower(trim($domain, ". "));
    $allowed = strtolower(trim($allowed, ". @"));
    if ($domain === '' || $allowed === '') {
        return false;
    }
    if ($domain === $allowed) {
        return true;
    }
    $suffix = '.' . $allowed;
    return substr($domain, -strlen($suffix)) === $suffix;
}

function csv_list(string $s): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', $s) as $p) {
        $p = trim($p);
        if ($p !== '') {
            $out[] = $p;
        }
    }
    return $out;
}
