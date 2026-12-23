<?php
/** All settings live in the SQLite `settings` table and are edited from Admin > Settings. */

function settings_defaults(): array
{
    return [
        'brand_name' => 'UPI Pay',
        'mail_preset' => 'famapp',
        'timezone' => 'Asia/Kolkata',
        'site_url' => '',

        // Telegram
        'bot_token' => '',
        'bot_username' => '',
        'bot_name' => '',
        'webhook_secret' => '',
        'tg_api_base' => 'https://api.telegram.org',
        'admin_chat_ids' => '',
        'support_contact' => '',
        'welcome_text' => "\u{1F44B} Welcome to <b>{brand}</b>, {name}!\n\nPay or add money to your wallet with any UPI app. Payments are checked automatically.",
        'help_text' => "<b>How to add money</b>\n1. Tap <b>Add Money</b> and choose an amount.\n2. Scan the QR in GPay, PhonePe, Paytm or any UPI app and pay the <b>exact</b> amount shown, paise included.\n3. Tap <b>I have paid</b>. Your payment is verified and added automatically.\n\nIf it takes long, tap <b>Send UTR</b> and send the 12-digit UPI Ref No. from your UPI app.",

        // UPI
        'upi_id' => '',
        'payee_name' => '',
        'min_amount' => '100',        // paise
        'max_amount' => '10000000',   // paise (1,00,000)
        'quick_amounts' => '50,100,200,500,1000',
        'order_expiry_min' => '15',
        'txn_note' => 'Order {id}',
        'max_pending_per_user' => '3',

        // Mail check
        'imap_enabled' => '1',
        'imap_host' => 'imap.gmail.com',
        'imap_port' => '993',
        'imap_secure' => 'ssl',
        'imap_user' => '',
        'imap_pass' => '',
        'imap_folder' => 'INBOX',
        'imap_lookback_hours' => '48',
        'imap_last_uid' => '0',
        'imap_uidvalidity' => '',
        'imap_last_run' => '0',
        'imap_last_ok' => '0',
        'imap_last_error' => '',
        'allowed_senders' => 'famapp.in, fampay.in',
        'require_auth' => '1',
        'trusted_authserv' => 'mx.google.com',
        'regex_must' => '/successfully\s+received/i',
        'regex_amount' => '/received\s*(?:\x{20B9}|Rs\.?|INR)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        'regex_utr' => '/\bUTR\b\s*(?:No\.?|Number)?\s*[:\-]?\s*([0-9]{12})\b/i',
        'regex_payer' => '/\bfrom\s+([a-z0-9._\-]+@[a-z0-9.\-]+)/i',
        'regex_txn' => '/Transaction\s*ID\s*[:\-]?\s*([A-Z0-9]{6,40})/i',
        'amount_tolerance' => '0',    // paise
        'time_skew_min' => '10',
        'max_utr_tries' => '8',
        'utr_tries_per_hour' => '20',

        // Automatic matching (no UTR needed)
        'auto_match' => '1',
        'unique_paise' => '1',
        'amount_mode' => '',          // unique | exact | choice ('' = from unique_paise)
        'qr_card' => '1',
        'late_grace_min' => '60',
        'auto_credit_known_payer' => '1',
        'auto_wait_seconds' => '20',

        // Wallet + withdrawals
        'withdraw_enabled' => '0',
        'withdraw_fee_percent' => '0',
        'withdraw_min' => '10000',      // paise
        'withdraw_max' => '0',          // paise, 0 = no limit
        'withdraw_max_pending' => '1',
        'withdraw_cooldown_hours' => '0',
        'payout_time_text' => '24 hours',

        // Anti-spam
        'flood_per_min' => '25',
        'qr_per_hour' => '10',
        'effects_enabled' => '1',
        'admin_2fa' => '0',

        // Notify
        'notify_url' => '',
        'notify_secret' => '',
        'cron_key' => '',
    ];
}

function secret_keys(): array
{
    return ['bot_token', 'imap_pass', 'notify_secret'];
}

function settings_cache(bool $reset = false): array
{
    static $cache = null;
    if ($reset) {
        $cache = null;
    }
    if ($cache === null) {
        $cache = [];
        try {
            foreach (db()->query('SELECT k, v FROM settings') as $r) {
                $cache[$r['k']] = $r['v'];
            }
        } catch (Throwable $e) {
            $cache = [];
        }
    }
    return $cache;
}

function setting(string $k, $default = null)
{
    $all = settings_cache();
    if (array_key_exists($k, $all)) {
        $v = (string) $all[$k];
        return in_array($k, secret_keys(), true) ? secret_decrypt($v) : $v;
    }
    $d = settings_defaults();
    if ($default === null && array_key_exists($k, $d)) {
        return $d[$k];
    }
    return $default;
}

function setting_int(string $k): int
{
    return (int) setting($k);
}

function set_setting(string $k, $v): void
{
    $v = (string) $v;
    if (in_array($k, secret_keys(), true)) {
        $v = secret_encrypt($v);
    }
    $st = db()->prepare('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)');
    $st->execute([$k, $v]);
    settings_cache(true);
}

function set_settings(array $kv): void
{
    foreach ($kv as $k => $v) {
        set_setting((string) $k, $v);
    }
}

/** How QR amounts work: unique (auto, no UTR), exact (user sends UTR), choice (user picks). */
function amount_mode(): string
{
    $m = (string) setting('amount_mode', '');
    if (in_array($m, ['unique', 'exact', 'choice'], true)) {
        return $m;
    }
    return setting('unique_paise') === '0' ? 'exact' : 'unique';
}

function setting_has(string $k): bool
{
    return (string) setting($k, '') !== '';
}
