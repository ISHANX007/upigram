<?php
/** Shared admin code: session, login guard, CSRF, layout. */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!is_installed()) {
    header('Location: ../install.php');
    exit;
}

function admin_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $path = (string) parse_url(base_url(), PHP_URL_PATH);
    $path = rtrim($path, '/') . '/';
    session_name('upigram_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $path,
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = rand_token(16);
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $t = (string) ($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($t === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        http_response_code(400);
        if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            json_out(['ok' => false, 'message' => 'Session expired. Reload the page.'], 400);
        }
        exit('Security token expired. Go back, reload the page and try again.');
    }
}

function admin_user(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    if (time() - (int) ($_SESSION['seen'] ?? 0) > 12 * 3600 || ($_SESSION['ua'] ?? '') !== sha1((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['seen'] = time();
    return db_one('SELECT id, username, last_login FROM admins WHERE id = ?', [(int) $_SESSION['admin_id']]);
}

function require_admin(): array
{
    admin_session_start();
    $u = admin_user();
    if (!$u) {
        if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            json_out(['ok' => false, 'message' => 'Please log in again.'], 401);
        }
        header('Location: login.php');
        exit;
    }
    return $u;
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function flashes(): string
{
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $out .= '<div class="alert alert-' . h($f[0]) . '">' . h($f[1]) . '</div>';
    }
    unset($_SESSION['flash']);
    return $out;
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function icon(string $name): string
{
    $p = [
        'home' => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'orders' => '<path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/>',
        'mail' => '<path d="M3 6h18v12H3z"/><path d="m3 7 9 6 9-6"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'logs' => '<path d="M4 4h16v16H4z"/><path d="M8 8h3M8 12h8M8 16h6"/>',
        'logout' => '<path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4"/><path d="M10 17l5-5-5-5M15 12H3"/>',
        'check' => '<path d="m5 12 5 5 9-10"/>',
        'x' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'bot' => '<rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 4v4M9 13h.01M15 13h.01M9 17h6"/>',
        'qr' => '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/><path d="M14 14h2v2h-2zM18 14h2v2M14 18h2v2M18 18h2v2h-2"/>',
        'copy' => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>',
        'refresh' => '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/>',
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'rupee' => '<path d="M6 4h12M6 9h12M6 4c7 0 7 10 0 10h-.5L14 21"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'shield' => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/>',
    ];
    return '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
}

function admin_nav(bool $bottom): array
{
    static $pend = null;
    if ($pend === null) {
        $pend = (int) db_val("SELECT COUNT(*) FROM withdrawals WHERE status = 'pending'");
    }
    if ($bottom) {
        return [
            'index' => ['Home', 'home', 'index.php'],
            'orders' => ['Orders', 'orders', 'orders.php'],
            'withdrawals' => ['Payouts', 'rupee', 'withdrawals.php', $pend],
            'users' => ['Users', 'users', 'users.php'],
            'settings' => ['More', 'settings', 'settings.php'],
        ];
    }
    return [
        'index' => ['Home', 'home', 'index.php'],
        'orders' => ['Orders', 'orders', 'orders.php'],
        'withdrawals' => ['Payouts', 'rupee', 'withdrawals.php', $pend],
        'users' => ['Users', 'users', 'users.php'],
        'accounts' => ['UPI', 'qr', 'accounts.php'],
        'mails' => ['Mails', 'mail', 'mails.php'],
        'settings' => ['Settings', 'settings', 'settings.php'],
    ];
}

function admin_header(string $title, string $active): void
{
    $GLOBALS['ADMIN_ACTIVE'] = $active;
    security_headers();
    $brand = h(setting('brand_name', 'UPI Pay'));
    $nav = admin_nav(false);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="theme-color" content="#4f46e5"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . h($title) . ' · ' . $brand . '</title>'
        . '<link rel="stylesheet" href="../assets/style.css?v=' . UPIGRAM_VERSION . '">'
        . '</head><body class="admin" data-csrf="' . h(csrf_token()) . '">';
    echo '<header class="topbar"><div class="topbar-in"><a class="logo" href="index.php">' . icon('qr') . '<span>' . $brand . '</span></a><nav class="topnav">';
    foreach ($nav as $k => $n) {
        echo '<a href="' . $n[2] . '"' . ($k === $active ? ' class="on"' : '') . '>' . icon($n[1]) . '<span>' . $n[0] . '</span>' . (!empty($n[3]) ? '<i class="navbadge">' . (int) $n[3] . '</i>' : '') . '</a>';
    }
    echo '</nav><a class="logout" href="logout.php" title="Log out">' . icon('logout') . '</a></div></header>';
    echo '<main class="wrap"><h1 class="page-title">' . h($title) . '</h1>' . flashes();
}

function admin_footer(): void
{
    echo '</main><nav class="bottomnav">';
    $active = $GLOBALS['ADMIN_ACTIVE'] ?? '';
    $nav = admin_nav(true);
    foreach ($nav as $k => $n) {
        echo '<a href="' . $n[2] . '"' . ($k === $active ? ' class="on"' : '') . '>' . icon($n[1]) . '<span>' . $n[0] . '</span>' . (!empty($n[3]) ? '<i class="navbadge">' . (int) $n[3] . '</i>' : '') . '</a>';
    }
    echo '</nav><div id="toast" class="toast" role="status"></div>'
        . '<script src="../assets/app.js?v=' . UPIGRAM_VERSION . '"></script></body></html>';
}

function badge(string $status): string
{
    $cls = [
        'paid' => 'green', 'ok' => 'green', 'pending' => 'amber', 'expired' => 'gray',
        'cancelled' => 'red', 'rejected' => 'red', 'duplicate' => 'gray',
    ];
    $label = $status === 'ok' ? 'Valid' : ucfirst($status);
    return '<span class="badge b-' . ($cls[$status] ?? 'gray') . '">' . h($label) . '</span>';
}

function pager(int $page, int $pages, array $q): string
{
    if ($pages <= 1) {
        return '';
    }
    $o = '<div class="pager">';
    if ($page > 1) {
        $o .= '<a class="btn btn-ghost" href="?' . h(http_build_query(array_merge($q, ['p' => $page - 1]))) . '">Prev</a>';
    }
    $o .= '<span>Page ' . $page . ' of ' . $pages . '</span>';
    if ($page < $pages) {
        $o .= '<a class="btn btn-ghost" href="?' . h(http_build_query(array_merge($q, ['p' => $page + 1]))) . '">Next</a>';
    }
    return $o . '</div>';
}

function user_label(?array $u, $tgId): string
{
    if (!$u) {
        return '<span class="muted">' . h((string) $tgId) . '</span>';
    }
    $name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
    $s = h($name !== '' ? $name : (string) $tgId);
    if (!empty($u['username'])) {
        $s .= ' <span class="muted">@' . h($u['username']) . '</span>';
    }
    return $s;
}
