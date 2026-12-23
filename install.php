<?php
/** First-run setup: checks the server, creates the SQLite database and the admin login. */
require __DIR__ . '/app/bootstrap.php';
security_headers();

session_name('upigram_admin');
$cookiePath = rtrim((string) parse_url(detect_base_url(), PHP_URL_PATH), '/') . '/';
session_set_cookie_params(['lifetime' => 0, 'path' => $cookiePath, 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
session_start();
if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = rand_token(16);
}

function req_checks(): array
{
    $c = [];
    $c[] = ['PHP 7.3 or newer', version_compare(PHP_VERSION, '7.3.0', '>='), 'You have PHP ' . PHP_VERSION . '. In cPanel open "MultiPHP Manager" or "Select PHP Version" and pick 7.3 or newer (8.1+ is best).', true];
    $c[] = ['SQLite (pdo_sqlite)', extension_loaded('pdo_sqlite'), 'Turn on the pdo_sqlite extension in cPanel > Select PHP Version > Extensions.', true];
    $c[] = ['OpenSSL', extension_loaded('openssl'), 'Turn on the openssl extension.', true];
    $c[] = ['JSON', function_exists('json_encode'), 'Turn on the json extension.', true];
    $c[] = ['cURL or allow_url_fopen', function_exists('curl_init') || ini_get('allow_url_fopen'), 'Turn on the curl extension.', true];
    $c[] = ['Socket connections (for mail check)', function_exists('stream_socket_client'), 'Your host disabled stream_socket_client. Mail check by IMAP will not work; use email piping instead.', false];
    $c[] = ['mbstring', extension_loaded('mbstring'), 'Optional. Turn on mbstring for best text handling.', false];
    $c[] = ['HTTPS (needed for the Telegram webhook)', is_https(), 'Turn on SSL for this domain (cPanel > SSL/TLS Status > Run AutoSSL), then open this page with https://', false];
    $c[] = ['This folder is writable', is_writable(UPIGRAM_APP), 'Give the upigram/app folder 755 permission in File Manager.', true];
    return $c;
}

/** Prefer a folder outside the website so the database can never be downloaded. */
function pick_data_dir(): array
{
    $tag = substr(sha1(UPIGRAM_ROOT), 0, 8);
    $cands = [];
    $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    if ($docRoot !== '' && strpos(str_replace('\\', '/', UPIGRAM_ROOT), $docRoot) === 0) {
        $base = dirname($docRoot);
        // subdomain inside public_html? then go above public_html, which is never served
        if (preg_match('#^(.+?)/(public_html|www|htdocs|httpdocs)(/|$)#', $docRoot, $m)) {
            $base = $m[1];
        }
        $cands[] = [$base . '/upigram-data-' . $tag, true];
    }
    $cands[] = [UPIGRAM_ROOT . '/data', false];
    foreach ($cands as $cand) {
        list($dir, $outside) = $cand;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $probe = $dir . '/.probe';
            if (@file_put_contents($probe, 'x') !== false) {
                @unlink($probe);
                return [$dir, $outside];
            }
        }
    }
    return ['', false];
}

$installed = is_installed();
$checks = req_checks();
$critical = false;
foreach ($checks as $ch) {
    if (!$ch[1] && $ch[3]) {
        $critical = true;
    }
}
$error = '';

if (!$installed && !$critical && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals($_SESSION['install_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'Security token expired. Reload the page.';
    } else {
        $user = trim((string) ($_POST['username'] ?? ''));
        $pass = (string) ($_POST['password'] ?? '');
        $pass2 = (string) ($_POST['password2'] ?? '');
        $brand = trim((string) ($_POST['brand'] ?? '')) ?: 'UPI Pay';
        if (!preg_match('/^[A-Za-z0-9_.\-]{3,32}$/', $user)) {
            $error = 'Username: 3-32 letters, numbers, dot, dash or underscore.';
        } elseif (strlen($pass) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif ($pass !== $pass2) {
            $error = 'Passwords do not match.';
        } else {
            list($dir, $outside) = pick_data_dir();
            if ($dir === '') {
                $error = 'Could not create a data folder. Make the upigram/data folder writable (755) and try again.';
            } else {
                {
                    // lock the data folder in every case (harmless when it is outside the website)
                    @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
                    if (!is_file($dir . '/index.php')) {
                        @file_put_contents($dir . '/index.php', '<?php http_response_code(404);');
                    }
                }
                $dbFile = 'upigram-' . rand_token(6) . '.sqlite';
                $config = [
                    'data_dir' => $dir,
                    'db_file' => $dbFile,
                    'app_key' => base64_encode(random_bytes(32)),
                    'installed_at' => time(),
                ];
                $php = "<?php\n// Upigram config. Keep this file private.\nreturn " . var_export($config, true) . ";\n";
                $tmp = config_path() . '.tmp';
                if (@file_put_contents($tmp, $php) === false || !@rename($tmp, config_path())) {
                    $error = 'Could not write app/config.php. Make the upigram/app folder writable (755).';
                } else {
                    @chmod(config_path(), 0640);
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate(config_path(), true);
                    }
                    try {
                        $pdo = db_open($dir . '/' . $dbFile);
                        @chmod($dir . '/' . $dbFile, 0600);
                        $st = $pdo->prepare('INSERT INTO admins (username, pass_hash, created_at) VALUES (?, ?, ?)');
                        $st->execute([$user, password_hash($pass, PASSWORD_DEFAULT), time()]);
                        $adminId = (int) $pdo->lastInsertId();
                        $ins = $pdo->prepare('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)');
                        $site = detect_base_url();
                        foreach ([
                            'brand_name' => mb_substr_safe($brand, 0, 40),
                            'site_url' => $site,
                            'webhook_secret' => rand_token(24),
                            'cron_key' => rand_token(16),
                            'data_outside_web' => $outside ? '1' : '0',
                        ] as $k => $v) {
                            $ins->execute([$k, $v]);
                        }
                        // check that the local data folder is not downloadable
                        if (!$outside) {
                            @file_put_contents($dir . '/probe.txt', 'upigram-probe');
                            $r = http_request('GET', $site . '/data/probe.txt', '', [], 6);
                            @unlink($dir . '/probe.txt');
                            $exposed = $r['code'] === 200 && strpos($r['body'], 'upigram-probe') !== false;
                            $ins->execute(['data_exposed', $exposed ? '1' : '0']);
                        }
                        $pdo->prepare('INSERT INTO logs (ts, level, msg) VALUES (?, ?, ?)')->execute([time(), 'info', 'Installed. Data folder: ' . ($outside ? 'outside website' : 'upigram/data')]);
                        session_regenerate_id(true);
                        $_SESSION['admin_id'] = $adminId;
                        $_SESSION['seen'] = time();
                        $_SESSION['ua'] = sha1((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
                        $_SESSION['csrf'] = rand_token(16);
                        unset($_SESSION['install_csrf']);
                        header('Location: admin/settings.php?welcome=1');
                        exit;
                    } catch (Throwable $e) {
                        @unlink(config_path());
                        $error = 'Database error: ' . $e->getMessage();
                    }
                }
            }
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#4f46e5">
<title>Upigram setup</title><link rel="stylesheet" href="assets/style.css?v=<?= UPIGRAM_VERSION ?>"></head>
<body class="center-page">
<div class="card install-card">
  <div class="auth-logo"><svg class="ic" viewBox="0 0 24 24"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/><path d="M14 14h2v2h-2zM18 14h2v2M14 18h2v2M18 18h2v2h-2"/></svg></div>
  <h1>Upigram setup</h1>
<?php if ($installed): ?>
  <div class="alert alert-ok">Already installed. Setup is locked.</div>
  <a class="btn btn-primary btn-block" href="admin/">Open admin panel</a>
<?php else: ?>
  <ol class="stepper"><li class="on">Check server</li><li class="<?= $critical ? '' : 'on' ?>">Admin login</li><li>Settings</li></ol>
  <ul class="reqs">
    <?php foreach ($checks as $ch): ?>
      <li class="<?= $ch[1] ? 'ok' : ($ch[3] ? 'bad' : 'warn') ?>"><span class="dot"></span><div><b><?= h($ch[0]) ?></b><?php if (!$ch[1]): ?><small><?= h($ch[2]) ?></small><?php endif; ?></div></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($critical): ?>
    <div class="alert alert-err">Fix the red items above, then reload this page.</div>
    <a class="btn btn-primary btn-block" href="install.php">Check again</a>
  <?php else: ?>
    <?php if ($error): ?><div class="alert alert-err"><?= h($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['install_csrf']) ?>">
      <label>Brand name <small>shown in the bot</small><input name="brand" value="<?= h((string) ($_POST['brand'] ?? 'UPI Pay')) ?>" maxlength="40"></label>
      <label>Admin username<input name="username" required value="<?= h((string) ($_POST['username'] ?? 'admin')) ?>" autocapitalize="off"></label>
      <label>Admin password <small>8+ characters</small><input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
      <label>Password again<input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>
      <button class="btn btn-primary btn-block btn-lg" type="submit">Install</button>
      <p class="muted small">The database is created automatically, outside your website folder when the host allows it.</p>
    </form>
  <?php endif; ?>
<?php endif; ?>
</div>
</body></html>
