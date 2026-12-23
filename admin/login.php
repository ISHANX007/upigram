<?php
require __DIR__ . '/_inc.php';
admin_session_start();
if (admin_user()) {
    redirect('index.php');
}
$error = '';
$askCode = false;
$ip = client_ip();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    db_exec('DELETE FROM login_attempts WHERE ts < ?', [time() - 900]);
    $fails = (int) db_val('SELECT COUNT(*) FROM login_attempts WHERE ip = ?', [$ip]);
    if ($fails >= 5) {
        $error = 'Too many wrong tries. Please wait 15 minutes.';
    } else {
        $u = null;
        $passOk = false;
        if (isset($_POST['code']) && !empty($_SESSION['tfa'])) {
            // step 2: Telegram login code
            $t = $_SESSION['tfa'];
            if (time() > $t['exp'] || $t['tries'] >= 5) {
                unset($_SESSION['tfa']);
                $error = 'Login code expired. Log in again.';
            } elseif (hash_equals($t['hash'], hash('sha256', $t['salt'] . preg_replace('/\D/', '', (string) $_POST['code'])))) {
                $u = db_one('SELECT * FROM admins WHERE id = ?', [$t['id']]);
                $passOk = (bool) $u;
                unset($_SESSION['tfa']);
            } else {
                $_SESSION['tfa']['tries']++;
                $error = 'Wrong code.';
            }
        } else {
            $u = db_one('SELECT * FROM admins WHERE username = ?', [trim((string) ($_POST['username'] ?? ''))]);
            $passOk = $u && password_verify((string) ($_POST['password'] ?? ''), $u['pass_hash']);
            if ($passOk && setting('admin_2fa') === '1' && setting_has('bot_token') && csv_list((string) setting('admin_chat_ids'))) {
                $code = (string) random_int(100000, 999999);
                $salt = rand_token(8);
                $_SESSION['tfa'] = ['id' => (int) $u['id'], 'salt' => $salt, 'hash' => hash('sha256', $salt . $code), 'exp' => time() + 300, 'tries' => 0];
                $sent = 0;
                foreach (csv_list((string) setting('admin_chat_ids')) as $aid) {
                    $r = tg_send((int) $aid, "\u{1F510} Admin login code: <code>$code</code>\nValid 5 minutes. From IP " . h($ip) . "\nIf this was not you, change your password.");
                    $sent += !empty($r['ok']) ? 1 : 0;
                }
                if ($sent === 0) {
                    unset($_SESSION['tfa']);
                    app_log('warn', 'Login code could not be sent; password login used');
                } else {
                    $passOk = false;
                    $u = null;
                    $askCode = true;
                }
            }
        }
        if ($u && $passOk) {
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $u['id'];
            $_SESSION['seen'] = time();
            $_SESSION['ua'] = sha1((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $_SESSION['csrf'] = rand_token(16);
            db_exec('UPDATE admins SET last_login = ? WHERE id = ?', [time(), $u['id']]);
            db_exec('DELETE FROM login_attempts WHERE ip = ?', [$ip]);
            if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                db_exec('UPDATE admins SET pass_hash = ? WHERE id = ?', [password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $u['id']]);
            }
            app_log('info', 'Admin login: ' . $u['username'] . ' from ' . $ip);
            redirect('index.php');
        }
        if (empty($askCode)) {
            db_exec('INSERT INTO login_attempts (ip, ts) VALUES (?, ?)', [$ip, time()]);
            app_log('warn', 'Failed admin login from ' . $ip);
            if ($error === '') {
                $error = 'Wrong username or password.';
            }
        }
    }
}
security_headers();
$brand = h(setting('brand_name', 'UPI Pay'));
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#4f46e5">
<title>Log in · <?= $brand ?></title><link rel="stylesheet" href="../assets/style.css?v=<?= UPIGRAM_VERSION ?>"></head>
<body class="center-page">
<form class="card auth-card" method="post" autocomplete="on">
  <div class="auth-logo"><?= icon('qr') ?></div>
  <h1><?= $brand ?></h1>
  <p class="muted">Admin panel</p>
  <?php if ($error): ?><div class="alert alert-err"><?= h($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <?php if ($askCode || (!empty($_SESSION['tfa']) && $error === 'Wrong code.')): ?>
  <p class="muted">We sent a 6-digit code to your Telegram.</p>
  <label>Login code<input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="6" autofocus></label>
  <button class="btn btn-primary btn-block" type="submit">Verify</button>
  <?php else: ?>
  <label>Username<input name="username" required autocomplete="username" autofocus></label>
  <label>Password<input name="password" type="password" required autocomplete="current-password"></label>
  <button class="btn btn-primary btn-block" type="submit">Log in</button>
  <?php endif; ?>
</form>
</body></html>
