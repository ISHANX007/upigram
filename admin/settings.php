<?php
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $sec = (string) ($_POST['section'] ?? '');
    $P = function ($k, $d = '') {
        return trim((string) ($_POST[$k] ?? $d));
    };
    $errors = [];
    $save = [];

    if ($sec === 'telegram') {
        $tok = $P('bot_token');
        if ($tok !== '') {
            if (!preg_match('/^\d{5,16}:[A-Za-z0-9_\-]{30,}$/', $tok)) {
                $errors[] = 'Bot token format looks wrong.';
            } else {
                if ($tok !== (string) setting('bot_token')) {
                    $save['webhook_set'] = '0';
                }
                $save['bot_token'] = $tok;
                $r = tg_call('getMe', [], [], $tok, 15);
                if (!empty($r['ok'])) {
                    $save['bot_username'] = (string) ($r['result']['username'] ?? '');
                    $save['bot_name'] = (string) ($r['result']['first_name'] ?? '');
                } else {
                    $errors[] = 'Token saved, but Telegram did not accept it: ' . ($r['description'] ?? 'error');
                }
            }
        }
        $ids = csv_list($P('admin_chat_ids'));
        foreach ($ids as $id) {
            if (!preg_match('/^-?\d{3,20}$/', $id)) {
                $errors[] = 'Admin chat IDs must be numbers (e.g. 123456789).';
                break;
            }
        }
        $save['admin_chat_ids'] = implode(', ', $ids);
        $save['support_contact'] = $P('support_contact');
        $save['brand_name'] = $P('brand_name') !== '' ? mb_substr_safe($P('brand_name'), 0, 40) : 'UPI Pay';
        $save['admin_2fa'] = isset($_POST['admin_2fa']) ? '1' : '0';
        if ($save['admin_2fa'] === '1' && (!$ids || !setting_has('bot_token'))) {
            $save['admin_2fa'] = '0';
            $errors[] = 'Login code needs a working bot token and your Telegram ID in Admin alerts.';
        }
        $save['effects_enabled'] = isset($_POST['effects_enabled']) ? '1' : '0';
    } elseif ($sec === 'deposit') {
        $min = parse_amount($P('min_amount'));
        $max = parse_amount($P('max_amount'));
        if ($min === null || $max === null || $min < 100 || $max < $min) {
            $errors[] = 'Minimum must be at least ₹1 and maximum must be more than minimum.';
        } else {
            $save['min_amount'] = $min;
            $save['max_amount'] = $max;
        }
        $qa = [];
        foreach (csv_list($P('quick_amounts')) as $q) {
            if (parse_amount($q) !== null) {
                $qa[] = $q;
            }
        }
        $save['quick_amounts'] = implode(',', array_slice($qa, 0, 9));
        $save['order_expiry_min'] = max(2, min(1440, (int) $P('order_expiry_min', '30')));
        $save['max_pending_per_user'] = max(1, min(20, (int) $P('max_pending_per_user', '3')));
        $save['qr_per_hour'] = max(1, min(200, (int) $P('qr_per_hour', '10')));
        $save['auto_match'] = isset($_POST['auto_match']) ? '1' : '0';
        $mode = in_array($P('amount_mode'), ['unique', 'exact', 'choice'], true) ? $P('amount_mode') : 'unique';
        $save['amount_mode'] = $mode;
        $save['unique_paise'] = $mode === 'exact' ? '0' : '1';
        $save['qr_card'] = isset($_POST['qr_card']) ? '1' : '0';
        $save['auto_credit_known_payer'] = isset($_POST['auto_credit_known_payer']) ? '1' : '0';
        $save['late_grace_min'] = max(0, min(1440, (int) $P('late_grace_min', '60')));
        $save['auto_wait_seconds'] = max(5, min(45, (int) $P('auto_wait_seconds', '20')));
        $save['txn_note'] = mb_substr_safe($P('txn_note'), 0, 40);
    } elseif ($sec === 'withdraw') {
        $save['withdraw_enabled'] = isset($_POST['withdraw_enabled']) ? '1' : '0';
        $fee = str_replace(',', '.', $P('withdraw_fee_percent', '0'));
        if (!is_numeric($fee) || (float) $fee < 0 || (float) $fee >= 100) {
            $errors[] = 'Fee must be a percent from 0 to 99.';
        } else {
            $save['withdraw_fee_percent'] = (string) round((float) $fee, 2);
        }
        $wmin = parse_amount($P('withdraw_min'));
        $wmax = $P('withdraw_max') === '' ? 0 : parse_amount($P('withdraw_max'));
        if ($wmin === null || $wmin < 100 || $wmax === null || ($wmax > 0 && $wmax < $wmin)) {
            $errors[] = 'Withdraw minimum must be at least ₹1, and maximum (if set) more than minimum.';
        } else {
            $save['withdraw_min'] = $wmin;
            $save['withdraw_max'] = $wmax;
        }
        $save['withdraw_max_pending'] = max(1, min(10, (int) $P('withdraw_max_pending', '1')));
        $save['withdraw_cooldown_hours'] = max(0, min(720, (int) $P('withdraw_cooldown_hours', '0')));
        $save['payout_time_text'] = mb_substr_safe($P('payout_time_text') !== '' ? $P('payout_time_text') : '24 hours', 0, 40);
    } elseif ($sec === 'mail') {
        $save['imap_lookback_hours'] = max(1, min(720, (int) $P('imap_lookback_hours', '48')));
        $senders = csv_list(strtolower($P('allowed_senders')));
        $public = [];
        foreach ($senders as $s) {
            $d = strpos($s, '@') !== false ? email_domain($s) : $s;
            if (in_array($d, public_mail_domains(), true)) {
                $public[] = $s;
            }
        }
        if (!$senders) {
            $errors[] = 'Add at least one allowed sender domain (like famapp.in).';
        } elseif ($public) {
            $errors[] = 'Never trust a public mail service as the sender (' . implode(', ', $public) . '): anyone can send from it.';
        } else {
            $save['allowed_senders'] = implode(', ', $senders);
            $save['mail_preset'] = '';
        }
        $save['require_auth'] = isset($_POST['require_auth']) ? '1' : '0';
        $save['trusted_authserv'] = implode(', ', csv_list(strtolower($P('trusted_authserv'))));
        if ($save['require_auth'] === '1' && $save['trusted_authserv'] === '') {
            $errors[] = 'Trusted mail server is needed when the security check is on.';
        }
    } elseif ($sec === 'preset') {
        $slug = $P('preset');
        if (preset_apply($slug)) {
            flash('Mail format "' . (presets_list()[$slug]['name'] ?? $slug) . '" loaded. Now check one real mail in Mails > Test a mail.');
            app_log('audit', $me['username'] . ' loaded mail preset: ' . $slug);
        } else {
            flash('That preset could not be loaded (missing or not valid).', 'err');
        }
        redirect('settings.php#mail');
    } elseif ($sec === 'messages') {
        $save['welcome_text'] = mb_substr_safe((string) ($_POST['welcome_text'] ?? ''), 0, 3500);
        $save['help_text'] = mb_substr_safe((string) ($_POST['help_text'] ?? ''), 0, 3500);
    } elseif ($sec === 'advanced') {
        $url = rtrim($P('site_url'), '/');
        if ($url !== '' && !preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $url)) {
            $errors[] = 'Site URL must start with https://';
        } else {
            $save['site_url'] = $url;
        }
        if (in_array($P('timezone'), timezone_identifiers_list(), true)) {
            $save['timezone'] = $P('timezone');
        }
        foreach (['regex_must', 'regex_amount', 'regex_utr', 'regex_payer', 'regex_txn'] as $rk) {
            $v = (string) ($_POST[$rk] ?? '');
            if ($v === '' && $rk !== 'regex_must') {
                $save[$rk] = settings_defaults()[$rk];
            } elseif ($v === '' || regex_valid($v)) {
                if ($v !== (string) setting($rk)) {
                    $save['mail_preset'] = '';
                }
                $save[$rk] = $v;
            } else {
                $errors[] = "Pattern \"$rk\" is not a valid regular expression.";
            }
        }
        $tol = parse_amount($P('amount_tolerance', '0'));
        $save['amount_tolerance'] = $tol === null ? 0 : $tol;
        $save['time_skew_min'] = max(0, min(1440, (int) $P('time_skew_min', '10')));
        $save['max_utr_tries'] = max(1, min(50, (int) $P('max_utr_tries', '8')));
        $save['flood_per_min'] = max(5, min(200, (int) $P('flood_per_min', '25')));
        $save['utr_tries_per_hour'] = max(1, min(200, (int) $P('utr_tries_per_hour', '20')));
        $nurl = $P('notify_url');
        if ($nurl !== '' && !preg_match('#^https?://#i', $nurl)) {
            $errors[] = 'Notify URL must start with https://';
        } else {
            $save['notify_url'] = $nurl;
        }
        if ($P('notify_secret') !== '') {
            $save['notify_secret'] = $P('notify_secret');
        }
        $api = rtrim($P('tg_api_base'), '/');
        $save['tg_api_base'] = $api === '' ? 'https://api.telegram.org' : $api;
    } elseif ($sec === 'security') {
        $cur = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $row = db_one('SELECT * FROM admins WHERE id = ?', [$me['id']]);
        if (!password_verify($cur, $row['pass_hash'])) {
            $errors[] = 'Current password is wrong.';
        } elseif (strlen($new) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        } elseif ($new !== (string) ($_POST['new_password2'] ?? '')) {
            $errors[] = 'New passwords do not match.';
        } else {
            db_exec('UPDATE admins SET pass_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            session_regenerate_id(true);
            app_log('info', 'Admin password changed');
            flash('Password changed.');
        }
        if ($errors) {
            foreach ($errors as $e) {
                flash($e, 'err');
            }
        }
        redirect('settings.php#security');
    } elseif ($sec === 'rotate_cron') {
        $save['cron_key'] = rand_token(16);
    }

    if ($save) {
        set_settings($save);
    }
    foreach ($errors as $e) {
        flash($e, 'err');
    }
    if (!$errors) {
        flash('Saved.');
    }
    app_log('audit', $me['username'] . ' saved settings: ' . $sec);
    redirect('settings.php#' . preg_replace('/[^a-z_]/', '', $sec === 'rotate_cron' ? 'advanced' : $sec));
}

if (setting('cron_key') === '') {
    set_setting('cron_key', rand_token(16));
}
$S = function ($k) {
    return h((string) setting($k));
};
$rupee = function ($k) {
    return h(number_format(setting_int($k) / 100, 2, '.', ''));
};
$welcome = isset($_GET['welcome']);
$phpBin = '/usr/local/bin/php';
$root = UPIGRAM_ROOT;

admin_header('Settings', 'settings');
?>
<?php if ($welcome): ?>
<div class="alert alert-ok">Setup done. Add your bot token below, then add your UPI IDs on the <a href="accounts.php">UPI accounts</a> page. Each section has its own Save button.</div>
<?php endif; ?>
<nav class="pills sticky-tabs">
  <a class="pill" href="accounts.php">UPI accounts</a><a class="pill" href="#telegram">Telegram</a><a class="pill" href="#deposit">Add money</a><a class="pill" href="#withdraw">Withdrawals</a><a class="pill" href="#mail">Mail check</a>
  <a class="pill" href="#messages">Messages</a><a class="pill" href="#advanced">Advanced</a><a class="pill" href="#security">Password</a><a class="pill" href="mails.php">Payment mails</a><a class="pill" href="logs.php">Activity log</a>
</nav>

<section class="card" id="telegram">
  <h2><?= icon('bot') ?> Telegram bot</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="telegram">
    <label>Bot token <small>from @BotFather</small>
      <div class="input-group"><input type="password" name="bot_token" id="bot_token" autocomplete="off" placeholder="<?= setting_has('bot_token') ? 'Saved for @' . $S('bot_username') . ' (leave empty to keep)' : '123456789:AA...' ?>">
      <button type="button" class="btn btn-ghost" data-toggle-pass="bot_token">Show</button></div></label>
    <div class="btn-row"><button type="button" class="btn btn-primary" data-action="test_token" data-field-token="bot_token"><?= icon('check') ?> Test &amp; save token</button></div>
    <?php if (setting_has('bot_username')): ?><p class="ok-line">Connected bot: <a href="https://t.me/<?= $S('bot_username') ?>" target="_blank" rel="noopener">@<?= $S('bot_username') ?></a></p><?php endif; ?>

    <div class="sub">
      <b>Webhook</b> <?= setting('webhook_set') === '1' ? '<span class="badge b-green">Connected</span>' : '<span class="badge b-amber">Not connected</span>' ?>
      <p class="muted">Telegram sends messages to: <code class="wrap-code"><?= h(webhook_url()) ?></code></p>
      <?php if (stripos(webhook_url(), 'https://') !== 0): ?><div class="alert alert-err">This page is open over http. Telegram needs https. Turn on SSL in cPanel and open the panel with https://</div><?php endif; ?>
      <div class="btn-row">
        <button type="button" class="btn btn-primary" data-action="set_webhook"><?= icon('refresh') ?> Connect webhook</button>
        <button type="button" class="btn btn-ghost" data-action="webhook_info">Check status</button>
        <button type="button" class="btn btn-ghost" data-action="delete_webhook" data-confirm="Remove the webhook? The bot will stop answering.">Remove</button>
      </div>
    </div>

    <label>Brand name <small>shown in the bot and panel</small><input name="brand_name" value="<?= $S('brand_name') ?>" maxlength="40"></label>
    <label>Admin alerts: your Telegram ID(s) <small>get a message for every payment. Find your ID with @userinfobot. Comma separated.</small>
      <input name="admin_chat_ids" value="<?= $S('admin_chat_ids') ?>" placeholder="123456789" inputmode="numeric"></label>
    <label>Support contact <small>@username or https link, shown as a Support button</small><input name="support_contact" value="<?= $S('support_contact') ?>" placeholder="@yourname"></label>
    <label class="switch"><input type="checkbox" name="effects_enabled" value="1" <?= setting('effects_enabled') === '1' ? 'checked' : '' ?>><span></span> Party animation on successful payments</label>
    <label class="switch"><input type="checkbox" name="admin_2fa" value="1" <?= setting('admin_2fa') === '1' ? 'checked' : '' ?>><span></span> Login code: send a code to my Telegram when I log in to this panel</label>
    <div class="btn-row"><button class="btn btn-primary" type="submit">Save</button>
      <button type="button" class="btn btn-ghost" data-action="test_admin_msg">Send test alert</button></div>
  </form>
</section>

<section class="card" id="deposit">
  <h2><?= icon('rupee') ?> Add money</h2>
  <p class="muted">Your UPI IDs and their mailboxes are on the <a href="accounts.php">UPI accounts</a> page (<?= (int) db_val('SELECT COUNT(*) FROM upi_accounts WHERE enabled = 1') ?> active).</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="deposit">
    <div class="grid2">
      <label>Minimum ₹<input name="min_amount" value="<?= $rupee('min_amount') ?>" inputmode="decimal"></label>
      <label>Maximum ₹<input name="max_amount" value="<?= $rupee('max_amount') ?>" inputmode="decimal"></label>
    </div>
    <label>Quick amount buttons ₹ <small>up to 9, comma separated</small><input name="quick_amounts" value="<?= $S('quick_amounts') ?>"></label>
    <div class="grid2">
      <label>QR valid for (minutes)<input name="order_expiry_min" value="<?= $S('order_expiry_min') ?>" inputmode="numeric"></label>
      <label>Unpaid QR per user<input name="max_pending_per_user" value="<?= $S('max_pending_per_user') ?>" inputmode="numeric"></label>
      <label>QR per user per hour<input name="qr_per_hour" value="<?= $S('qr_per_hour') ?>" inputmode="numeric"></label>
      <label>Payment note <small>{id} = QR number</small><input name="txn_note" value="<?= $S('txn_note') ?>"></label>
    </div>
    <div class="sub">
      <b>Automatic payment capture (no UTR)</b>
      <p class="muted">Each QR gets a few random paise (₹799 becomes ₹799.37) that no other open QR on that UPI ID has. When the payment arrives, the bot finds the QR by that exact amount, the time and the receiving UPI ID, and remembers the payer's UPI ID to settle clashes. The user only taps "I have paid". UTR still works as a backup.</p>
      <label class="switch"><input type="checkbox" name="auto_match" value="1" <?= setting('auto_match') === '1' ? 'checked' : '' ?>><span></span> Capture payments automatically</label>
      <label>QR amount
        <select name="amount_mode">
          <?php foreach (['unique' => 'Unique paise - auto verify, no UTR (₹799 → ₹799.37)', 'exact' => 'Exact amount - user sends the UTR (₹799 → ₹799.00)', 'choice' => 'Let the user choose each time'] as $k => $v): ?>
            <option value="<?= $k ?>" <?= amount_mode() === $k ? 'selected' : '' ?>><?= h($v) ?></option>
          <?php endforeach; ?>
        </select></label>
      <p class="muted small">Exact-amount QR are confirmed by UTR (used once, amount and time checked). They are also captured without UTR when the payer's UPI ID is already known for that user.</p>
      <label class="switch"><input type="checkbox" name="qr_card" value="1" <?= setting('qr_card') === '1' ? 'checked' : '' ?>><span></span> QR picture with brand and amount (needs the GD extension, else plain QR)</label>
      <label class="switch"><input type="checkbox" name="auto_credit_known_payer" value="1" <?= setting('auto_credit_known_payer') === '1' ? 'checked' : '' ?>><span></span> If a payment has no QR but comes from a UPI ID only one user has paid from before, add it to that user</label>
      <div class="grid2">
        <label>Late payments accepted for (minutes after QR expiry)<input name="late_grace_min" value="<?= $S('late_grace_min') ?>" inputmode="numeric"></label>
        <label>Seconds to wait after "I have paid"<input name="auto_wait_seconds" value="<?= $S('auto_wait_seconds') ?>" inputmode="numeric"></label>
      </div>
    </div>
    <div class="btn-row"><button class="btn btn-primary" type="submit">Save</button></div>
  </form>
</section>

<section class="card" id="withdraw">
  <h2><?= icon('download') ?> Withdrawals</h2>
  <p class="muted">Users ask in the bot, the amount leaves their balance at once, and you pay them by hand from the <a href="withdrawals.php">Payouts</a> page. The bot never sends money by itself.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="withdraw">
    <label class="switch"><input type="checkbox" name="withdraw_enabled" value="1" <?= setting('withdraw_enabled') === '1' ? 'checked' : '' ?>><span></span> Allow withdrawals</label>
    <div class="grid2">
      <label>Fee %<input name="withdraw_fee_percent" value="<?= $S('withdraw_fee_percent') ?>" inputmode="decimal"></label>
      <label>Paid within <small>text the user sees</small><input name="payout_time_text" value="<?= $S('payout_time_text') ?>"></label>
      <label>Minimum ₹<input name="withdraw_min" value="<?= $rupee('withdraw_min') ?>" inputmode="decimal"></label>
      <label>Maximum ₹ <small>empty = no limit</small><input name="withdraw_max" value="<?= setting_int('withdraw_max') > 0 ? $rupee('withdraw_max') : '' ?>" inputmode="decimal"></label>
      <label>Requests in process per user<input name="withdraw_max_pending" value="<?= $S('withdraw_max_pending') ?>" inputmode="numeric"></label>
      <label>Hours between withdrawals <small>0 = no wait</small><input name="withdraw_cooldown_hours" value="<?= $S('withdraw_cooldown_hours') ?>" inputmode="numeric"></label>
    </div>
    <div class="btn-row"><button class="btn btn-primary" type="submit">Save</button></div>
  </form>
</section>

<section class="card" id="mail">
  <h2><?= icon('mail') ?> Mail check (all accounts)</h2>
  <p class="muted">The bot reads the "payment received" mail that your UPI app or bank sends for every payment. Each UPI ID's mailbox is set on the <a href="accounts.php">UPI accounts</a> page. These rules apply to all of them.</p>
  <?php $presets = presets_list(); $curPreset = (string) setting('mail_preset', ''); ?>
  <form method="post" class="sub">
    <?= csrf_field() ?><input type="hidden" name="section" value="preset">
    <label>Mail format <small>which app's mails to read. Now: <b><?= $curPreset !== '' && isset($presets[$curPreset]) ? h($presets[$curPreset]['name']) : 'Custom' ?></b>. Your app missing? Add a preset (see presets/README.md).</small>
      <select name="preset">
        <?php foreach ($presets as $slug => $p): ?><option value="<?= h($slug) ?>" <?= $slug === $curPreset ? 'selected' : '' ?>><?= h($p['name']) ?><?= $p['verified'] ? '' : ' (community, test it)' ?></option><?php endforeach; ?>
      </select></label>
    <div class="btn-row"><button class="btn btn-ghost" type="submit" data-confirm="Load this mail format? It replaces the sender list and reading patterns.">Load format</button></div>
  </form>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="mail">
    <label>Allowed sender domains <small>only mails from these are trusted. Check the sender of one payment mail and put its domain here. Never add gmail.com or a mail service.</small>
      <input name="allowed_senders" value="<?= $S('allowed_senders') ?>" autocapitalize="off"></label>
    <label class="switch"><input type="checkbox" name="require_auth" value="1" <?= setting('require_auth') === '1' ? 'checked' : '' ?>><span></span> Security check: mail must pass DKIM/DMARC (keep this on)</label>
    <div class="grid2">
      <label>Trusted mail server <small>Gmail: mx.google.com</small><input name="trusted_authserv" value="<?= $S('trusted_authserv') ?>" autocapitalize="off"></label>
      <label>Look back (hours)<input name="imap_lookback_hours" value="<?= $S('imap_lookback_hours') ?>" inputmode="numeric"></label>
    </div>
    <div class="btn-row">
      <button class="btn btn-primary" type="submit">Save</button>
      <button type="button" class="btn btn-ghost" data-action="fetch_mail">Check all mail now</button>
      <a class="btn btn-ghost" href="mails.php#test">Test a mail</a>
    </div>
  </form>
  <details class="sub"><summary><b>Recommended: cron job</b> (confirms payments even if the user doesn't tap Check again)</summary>
    <p class="muted">cPanel &gt; Cron Jobs &gt; Once per minute, command:</p>
    <div class="copybox"><code id="croncmd"><?= h($phpBin . ' -q ' . $root . '/cron.php >/dev/null 2>&1') ?></code><button type="button" class="btn btn-ghost btn-sm" data-copy="croncmd"><?= icon('copy') ?></button></div>
    <p class="muted">Or call this URL from any cron service:</p>
    <div class="copybox"><code id="cronurl"><?= h(base_url() . '/cron.php?key=' . setting('cron_key')) ?></code><button type="button" class="btn btn-ghost btn-sm" data-copy="cronurl"><?= icon('copy') ?></button></div>
  </details>
  <details class="sub"><summary><b>Optional: email piping</b> (instant, no app password stored)</summary>
    <p class="muted">Forward the payment mails to a cPanel mailbox, then in cPanel &gt; Forwarders add "Pipe to a Program" with the command below. Put that mailbox address as the account's email (IMAP off) so the bot knows which UPI ID it belongs to.</p>
    <div class="copybox"><code id="pipecmd"><?= h('|' . $phpBin . ' -q ' . $root . '/pipe.php') ?></code><button type="button" class="btn btn-ghost btn-sm" data-copy="pipecmd"><?= icon('copy') ?></button></div>
    <p class="muted">With piping, set Trusted mail server to your cPanel server's hostname (see the Test a mail result).</p>
  </details>
</section>

<section class="card" id="messages">
  <h2>Bot messages</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="messages">
    <label>Welcome message <small>{name}, {brand}. Telegram HTML: &lt;b&gt; &lt;i&gt; &lt;code&gt; &lt;a href&gt;</small><textarea name="welcome_text" rows="5"><?= $S('welcome_text') ?></textarea></label>
    <label>Help message<textarea name="help_text" rows="6"><?= $S('help_text') ?></textarea></label>
    <div class="btn-row"><button class="btn btn-primary" type="submit">Save</button></div>
  </form>
</section>

<section class="card" id="advanced">
  <h2>Advanced</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="advanced">
    <label>Site URL of this folder <small>leave empty to detect automatically (now: <?= h(detect_base_url()) ?>)</small><input name="site_url" value="<?= $S('site_url') ?>" placeholder="https://example.com/upigram"></label>
    <label>Time zone<input name="timezone" value="<?= $S('timezone') ?>"></label>
    <div class="grid2">
      <label>Amount tolerance ₹ <small>0 = exact match</small><input name="amount_tolerance" value="<?= $rupee('amount_tolerance') ?>" inputmode="decimal"></label>
      <label>Clock margin (minutes)<input name="time_skew_min" value="<?= $S('time_skew_min') ?>" inputmode="numeric"></label>
      <label>UTR tries per order<input name="max_utr_tries" value="<?= $S('max_utr_tries') ?>" inputmode="numeric"></label>
      <label>UTR tries per user per hour<input name="utr_tries_per_hour" value="<?= $S('utr_tries_per_hour') ?>" inputmode="numeric"></label>
      <label>Messages per user per minute <small>more = muted 2 min</small><input name="flood_per_min" value="<?= $S('flood_per_min') ?>" inputmode="numeric"></label>
    </div>
    <details><summary>Mail reading patterns (set by the mail format; change only if your app changes its mail)</summary>
      <label>Must contain<input name="regex_must" value="<?= $S('regex_must') ?>" class="mono"></label>
      <label>Amount<input name="regex_amount" value="<?= $S('regex_amount') ?>" class="mono"></label>
      <label>UTR<input name="regex_utr" value="<?= $S('regex_utr') ?>" class="mono"></label>
      <label>Payer UPI<input name="regex_payer" value="<?= $S('regex_payer') ?>" class="mono"></label>
      <label>Transaction ID<input name="regex_txn" value="<?= $S('regex_txn') ?>" class="mono"></label>
      <p class="muted">Leave a box empty to restore its default.</p>
    </details>
    <label>Payment callback URL <small>optional: your server gets a signed JSON POST for every payment</small><input name="notify_url" value="<?= $S('notify_url') ?>" placeholder="https://example.com/payment-hook.php"></label>
    <label>Callback secret <small>HMAC-SHA256 of the body in header X-Upigram-Signature</small><input type="password" name="notify_secret" placeholder="<?= setting_has('notify_secret') ? 'Saved (leave empty to keep)' : 'any long random text' ?>" autocomplete="off"></label>
    <label>Bot API server<input name="tg_api_base" value="<?= $S('tg_api_base') ?>"></label>
    <div class="btn-row"><button class="btn btn-primary" type="submit">Save</button></div>
  </form>
  <form method="post" class="sub"><?= csrf_field() ?><input type="hidden" name="section" value="rotate_cron">
    <button class="btn btn-ghost btn-sm" data-confirm="Make a new cron key? The old cron URL stops working.">New cron key</button></form>
</section>

<section class="card" id="security">
  <h2><?= icon('shield') ?> Admin password</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="security">
    <p class="muted">Logged in as <b><?= h($me['username']) ?></b></p>
    <label>Current password<input type="password" name="current_password" autocomplete="current-password" required></label>
    <label>New password <small>8+ characters</small><input type="password" name="new_password" autocomplete="new-password" minlength="8" required></label>
    <label>New password again<input type="password" name="new_password2" autocomplete="new-password" minlength="8" required></label>
    <div class="btn-row"><button class="btn btn-primary" type="submit">Change password</button></div>
  </form>
</section>
<?php admin_footer();
