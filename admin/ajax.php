<?php
/** JSON actions for the admin panel buttons. POST + CSRF header only. */
require __DIR__ . '/_inc.php';
$me = require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['ok' => false, 'message' => 'POST only'], 405);
}
csrf_check();
$act = (string) ($_POST['action'] ?? '');

switch ($act) {
    case 'test_token':
        $token = trim((string) ($_POST['token'] ?? ''));
        if ($token === '') {
            $token = (string) setting('bot_token');
        }
        if (!preg_match('/^\d{5,16}:[A-Za-z0-9_\-]{30,}$/', $token)) {
            json_out(['ok' => false, 'message' => 'This does not look like a bot token. Copy it again from @BotFather.']);
        }
        $r = tg_call('getMe', [], [], $token, 15);
        if (empty($r['ok'])) {
            json_out(['ok' => false, 'message' => 'Telegram said: ' . ($r['description'] ?? 'error')]);
        }
        $b = $r['result'];
        if ($token !== (string) setting('bot_token')) {
            set_setting('webhook_set', '0');
        }
        set_settings(['bot_token' => $token, 'bot_username' => (string) ($b['username'] ?? ''), 'bot_name' => (string) ($b['first_name'] ?? '')]);
        app_log('info', 'Bot token saved for @' . ($b['username'] ?? ''));
        json_out(['ok' => true, 'message' => 'Token works: @' . ($b['username'] ?? '') . ' (' . ($b['first_name'] ?? '') . '). Saved.', 'reload' => true]);
        break;

    case 'set_webhook':
        if (!setting_has('bot_token')) {
            json_out(['ok' => false, 'message' => 'Save and test the bot token first.']);
        }
        if (stripos(webhook_url(), 'https://') !== 0) {
            json_out(['ok' => false, 'message' => 'Webhook needs https. Turn on SSL for this domain in cPanel (AutoSSL), then open the admin panel with https://']);
        }
        $r = tg_setup_webhook();
        if (empty($r['ok'])) {
            set_setting('webhook_set', '0');
            json_out(['ok' => false, 'message' => 'Telegram said: ' . ($r['description'] ?? 'error')]);
        }
        set_setting('webhook_set', '1');
        app_log('info', 'Webhook set to ' . webhook_url());
        json_out(['ok' => true, 'message' => 'Webhook connected. Send /start to your bot to test.', 'reload' => true]);
        break;

    case 'webhook_info':
        $r = tg_call('getWebhookInfo');
        if (empty($r['ok'])) {
            json_out(['ok' => false, 'message' => 'Telegram said: ' . ($r['description'] ?? 'error')]);
        }
        $i = $r['result'];
        $msg = ($i['url'] ?? '') === '' ? 'No webhook is set.' : 'URL: ' . $i['url'] . ' · pending updates: ' . (int) ($i['pending_update_count'] ?? 0);
        if (!empty($i['last_error_message'])) {
            $msg .= ' · last error: ' . $i['last_error_message'] . ' (' . fmt_ago($i['last_error_date'] ?? 0) . ')';
        }
        json_out(['ok' => true, 'message' => $msg]);
        break;

    case 'delete_webhook':
        $r = tg_call('deleteWebhook');
        set_setting('webhook_set', '0');
        json_out(['ok' => !empty($r['ok']), 'message' => !empty($r['ok']) ? 'Webhook removed. The bot will not answer until you connect it again.' : ($r['description'] ?? 'error'), 'reload' => true]);
        break;

    case 'test_imap':
        $acc = account_get((int) ($_POST['id'] ?? 0));
        $pass = str_replace(' ', '', (string) ($_POST['pass'] ?? ''));
        if ($pass === '' && $acc) {
            $pass = account_pass($acc);
        }
        if ($pass === '') {
            json_out(['ok' => false, 'message' => 'Type the app password first.']);
        }
        json_out(imap_test(
            trim((string) ($_POST['host'] ?? 'imap.gmail.com')),
            (int) ($_POST['port'] ?? 993),
            (string) ($_POST['secure'] ?? 'ssl'),
            trim((string) ($_POST['user'] ?? '')),
            $pass,
            trim((string) ($_POST['folder'] ?? 'INBOX'))
        ));
        break;

    case 'test_account':
        $acc = account_get((int) ($_POST['id'] ?? 0));
        if (!$acc) {
            json_out(['ok' => false, 'message' => 'Account not found']);
        }
        json_out(imap_test((string) $acc['imap_host'], (int) $acc['imap_port'], (string) $acc['imap_secure'], (string) $acc['imap_user'], account_pass($acc), (string) $acc['imap_folder']));
        break;

    case 'fetch_account':
        $acc = account_get((int) ($_POST['id'] ?? 0));
        if (!$acc) {
            json_out(['ok' => false, 'message' => 'Account not found']);
        }
        $r = imap_sync_account($acc, true);
        json_out(['ok' => $r['ok'], 'message' => $r['message'], 'reload' => !empty($_POST['reload'])]);
        break;

    case 'fetch_mail':
        $r = imap_sync_all(true);
        json_out(['ok' => $r['ok'], 'message' => $r['message'], 'reload' => !empty($_POST['reload'])]);
        break;

    case 'test_admin_msg':
        $ids = csv_list((string) setting('admin_chat_ids'));
        if (!$ids) {
            json_out(['ok' => false, 'message' => 'Add your Telegram ID in "Admin alerts" and save first.']);
        }
        $sent = 0;
        $err = '';
        foreach ($ids as $id) {
            $r = tg_send((int) $id, "\u{2705} Test alert from " . h(setting('brand_name')) . ' admin panel.');
            if (!empty($r['ok'])) {
                $sent++;
            } else {
                $err = (string) ($r['description'] ?? '');
            }
        }
        json_out(['ok' => $sent > 0, 'message' => $sent > 0 ? "Sent to $sent chat(s)." : 'Could not send: ' . $err . '. Open the bot and press Start first.']);
        break;
}
json_out(['ok' => false, 'message' => 'Unknown action'], 400);
