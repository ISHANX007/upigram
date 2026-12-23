<?php
/** Telegram bot: wallet, add money by UPI QR + UTR, withdrawals, history. */

const EFFECT_PARTY = '5046509860389126442'; // 🎉 message effect (private chats)

function bot_brand(): string
{
    return (string) setting('brand_name', 'UPI Pay');
}

function bot_t(string $tpl, array $user = []): string
{
    return str_replace(
        ['{brand}', '{name}'],
        [h(bot_brand()), h($user['first_name'] ?? 'there')],
        $tpl
    );
}

/* ------------------------------------------------------------- sending */

/**
 * sendMessage with fallbacks: drops a message effect Telegram refuses, and
 * sends plain text if admin-written HTML is broken.
 * $kb: inline keyboard rows, or null. $opts: effect (bool), reply_markup (raw array)
 */
function bot_send(int $chatId, string $text, ?array $kb = null, array $opts = []): array
{
    $extra = [];
    if (isset($opts['reply_markup'])) {
        $extra['reply_markup'] = $opts['reply_markup'];
    }
    if (!empty($opts['effect']) && setting('effects_enabled') === '1') {
        $extra['message_effect_id'] = EFFECT_PARTY;
    }
    $r = tg_send($chatId, $text, $kb, $extra);
    $d = (string) ($r['description'] ?? '');
    if (empty($r['ok']) && isset($extra['message_effect_id']) && stripos($d, 'effect') !== false) {
        unset($extra['message_effect_id']);
        $r = tg_send($chatId, $text, $kb, $extra);
        $d = (string) ($r['description'] ?? '');
    }
    if (empty($r['ok']) && stripos($d, 'parse') !== false) {
        unset($extra['message_effect_id']);
        $p = array_merge(['chat_id' => $chatId, 'text' => html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8')], $extra);
        if ($kb !== null) {
            $p['reply_markup'] = ['inline_keyboard' => $kb];
        }
        $r = tg_call('sendMessage', $p);
    }
    return $r;
}

function bot_action(int $chatId, string $action): void
{
    tg_call('sendChatAction', ['chat_id' => $chatId, 'action' => $action], [], null, 5);
}

/** Inline button helper. $style: success (green), danger (red), primary (blue) */
function btn(string $text, string $data, string $style = ''): array
{
    $b = ['text' => $text, 'callback_data' => $data];
    if ($style !== '') {
        $b['style'] = $style;
    }
    return $b;
}

function btn_url(string $text, string $url, string $style = ''): array
{
    $b = ['text' => $text, 'url' => $url];
    if ($style !== '') {
        $b['style'] = $style;
    }
    return $b;
}

/* ----------------------------------------------------------- keyboards */

/** The buttons that stay at the bottom of the chat. */
function bot_reply_kb(): array
{
    $rows = [
        [['text' => "\u{1F4B0} Add Money", 'style' => 'success'], ['text' => "\u{1F4B8} Withdraw", 'style' => 'primary']],
        [['text' => "\u{1F45B} Balance"], ['text' => "\u{1F4DC} History"]],
        [['text' => "\u{2753} Help"], ['text' => "\u{1F4AC} Support"]],
    ];
    if (setting('withdraw_enabled') !== '1') {
        $rows[0] = [['text' => "\u{1F4B0} Add Money", 'style' => 'success']];
    }
    return ['keyboard' => $rows, 'resize_keyboard' => true, 'is_persistent' => true, 'input_field_placeholder' => 'Choose an option or type an amount'];
}

function bot_menu_kb(): array
{
    $row1 = [btn("\u{1F4B0} Add Money", 'gen', 'success')];
    if (setting('withdraw_enabled') === '1') {
        $row1[] = btn("\u{1F4B8} Withdraw", 'wd', 'primary');
    }
    $kb = [$row1, [btn("\u{1F45B} Balance", 'bal'), btn("\u{1F4DC} History", 'hist:0')]];
    $sup = bot_support_url();
    $last = [btn("\u{2753} Help", 'help')];
    if ($sup !== '') {
        $last[] = btn_url("\u{1F4AC} Support", $sup);
    }
    $kb[] = $last;
    return $kb;
}

function bot_back_kb(): array
{
    return [[btn("\u{2B05}\u{FE0F} Menu", 'menu')]];
}

function bot_support_url(): string
{
    $s = trim((string) setting('support_contact'));
    if ($s === '') {
        return '';
    }
    if (preg_match('/^@?([A-Za-z0-9_]{4,32})$/', $s, $m)) {
        return 'https://t.me/' . $m[1];
    }
    if (preg_match('#^https://#i', $s)) {
        return $s;
    }
    return '';
}

/* --------------------------------------------------------------- users */

function bot_user_upsert(array $from): array
{
    $id = (int) $from['id'];
    $now = time();
    $u = db_one('SELECT tg_id FROM users WHERE tg_id = ?', [$id]);
    $un = isset($from['username']) ? (string) $from['username'] : null;
    $fn = mb_substr_safe((string) ($from['first_name'] ?? ''), 0, 64);
    $ln = mb_substr_safe((string) ($from['last_name'] ?? ''), 0, 64);
    if ($u) {
        db_exec('UPDATE users SET username = ?, first_name = ?, last_name = ?, last_seen = ? WHERE tg_id = ?', [$un, $fn, $ln, $now, $id]);
    } else {
        db_exec('INSERT INTO users (tg_id, username, first_name, last_name, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?)', [$id, $un, $fn, $ln, $now, $now]);
    }
    return db_one('SELECT * FROM users WHERE tg_id = ?', [$id]);
}

function bot_set_state(int $tgId, ?string $state, ?string $data = null): void
{
    db_exec('UPDATE users SET state = ?, state_data = ? WHERE tg_id = ?', [$state, $data, $tgId]);
}

function bot_ready(): bool
{
    return (int) db_val("SELECT COUNT(*) FROM upi_accounts WHERE enabled = 1 AND upi_id != ''") > 0;
}

/**
 * Flood control: more than N updates a minute mutes the user for 2 minutes.
 * @return bool true = handle this update
 */
function bot_flood_ok(array $user, int $chat): bool
{
    $now = time();
    if ((int) $user['mute_until'] > $now) {
        return false;
    }
    $limit = max(5, setting_int('flood_per_min'));
    if ($now - (int) $user['msg_window'] >= 60) {
        db_exec('UPDATE users SET msg_window = ?, msg_count = 1 WHERE tg_id = ?', [$now, $user['tg_id']]);
        return true;
    }
    $count = (int) $user['msg_count'] + 1;
    db_exec('UPDATE users SET msg_count = ? WHERE tg_id = ?', [$count, $user['tg_id']]);
    if ($count > $limit) {
        db_exec('UPDATE users SET mute_until = ? WHERE tg_id = ?', [$now + 120, $user['tg_id']]);
        app_log('warn', 'Flood: user ' . $user['tg_id'] . ' muted for 2 minutes');
        tg_send($chat, "\u{1F6A6} Too many messages. Please wait 2 minutes.");
        return false;
    }
    return true;
}

/* ------------------------------------------------------------ dispatcher */

function bot_handle_update(array $up): void
{
    if (!isset($up['update_id'])) {
        return;
    }
    $st = db()->prepare('INSERT OR IGNORE INTO tg_updates (update_id, ts) VALUES (?, ?)');
    $st->execute([(int) $up['update_id'], time()]);
    if ($st->rowCount() === 0) {
        return; // Telegram re-sent an update we already handled
    }
    if (random_int(1, 100) === 1) {
        db_exec('DELETE FROM tg_updates WHERE ts < ?', [time() - 3 * 86400]);
        orders_expire();
    }
    if (isset($up['callback_query'])) {
        bot_on_callback($up['callback_query']);
    } elseif (isset($up['message'])) {
        bot_on_message($up['message']);
    }
}

function bot_blocked_text(array $user): string
{
    $t = "\u{1F6AB} Your account is blocked.";
    if (!empty($user['ban_reason'])) {
        $t .= "\nReason: " . h($user['ban_reason']);
    }
    $sup = trim((string) setting('support_contact'));
    if ($sup !== '') {
        $t .= "\nSupport: " . h($sup);
    }
    return $t;
}

function bot_on_message(array $msg): void
{
    if (($msg['chat']['type'] ?? '') !== 'private' || empty($msg['from']['id']) || !empty($msg['from']['is_bot'])) {
        return;
    }
    $chat = (int) $msg['chat']['id'];
    $user = bot_user_upsert($msg['from']);
    if (!bot_flood_ok($user, $chat)) {
        return;
    }
    if ((int) $user['blocked'] === 1) {
        bot_send($chat, bot_blocked_text($user));
        return;
    }
    $text = trim((string) ($msg['text'] ?? ''));
    if ($text === '') {
        bot_send($chat, 'Please use the buttons below.', bot_menu_kb());
        return;
    }
    if (strlen($text) > 300) {
        bot_send($chat, 'Message is too long. Please use the buttons.', bot_menu_kb());
        return;
    }
    $tg = (int) $user['tg_id'];

    if ($text[0] === '/') {
        $parts = preg_split('/\s+/', $text, 2);
        $cmd = strtolower(preg_replace('/@.*$/', '', $parts[0]));
        $arg = $parts[1] ?? '';
        switch ($cmd) {
            case '/start':
                bot_set_state($tg, null);
                if (preg_match('/^qr_([a-f0-9]{24})$/', $arg, $m)) {
                    bot_open_shared($chat, $user, $m[1]);
                    return;
                }
                if (preg_match('/^pay_(\d{1,7})(?:_(\d{1,2}))?$/', $arg, $m)) {
                    $paise = (int) $m[1] * 100 + (isset($m[2]) ? (int) str_pad($m[2], 2, '0') : 0);
                    bot_create_order($chat, $user, $paise);
                    return;
                }
                bot_welcome($chat, $user);
                return;
            case '/pay':
            case '/add':
                $a = parse_amount($arg);
                $a !== null ? bot_create_order($chat, $user, $a) : bot_ask_amount($chat, $user);
                return;
            case '/balance':
                bot_balance($chat, $user);
                return;
            case '/withdraw':
                bot_withdraw_home($chat, $user);
                return;
            case '/history':
                bot_history($chat, $user, 0);
                return;
            case '/help':
                bot_help($chat, $user);
                return;
            case '/cancel':
                bot_set_state($tg, null);
                bot_send($chat, 'Cancelled.', bot_menu_kb());
                return;
        }
        bot_send($chat, 'Unknown command. Use the buttons below.', bot_menu_kb());
        return;
    }

    // bottom keyboard buttons
    $low = strtolower($text);
    $map = ['add money' => 'gen', 'withdraw' => 'wd', 'balance' => 'bal', 'history' => 'hist', 'help' => 'help', 'support' => 'support'];
    foreach ($map as $word => $act) {
        if (strpos($low, $word) !== false && preg_match('/^[^a-z0-9]*' . $word . '$/u', $low)) {
            bot_set_state($tg, null);
            bot_route($act, $chat, $user);
            return;
        }
    }

    $state = (string) $user['state'];

    if ($state === 'await_payout_upi') {
        $upi = strtolower(trim($text));
        if (!upi_id_valid($upi)) {
            bot_send($chat, "That UPI ID looks wrong. Send it like <code>name@okaxis</code> or <code>9876543210@ybl</code>.", [[btn('Cancel', 'menu', 'danger')]]);
            return;
        }
        db_exec('UPDATE users SET payout_upi = ? WHERE tg_id = ?', [$upi, $tg]);
        app_log('info', 'User ' . $tg . ' set payout UPI ' . $upi);
        bot_set_state($tg, null);
        bot_send($chat, "\u{2705} Payout UPI saved: <code>" . h($upi) . "</code>");
        bot_withdraw_home($chat, db_one('SELECT * FROM users WHERE tg_id = ?', [$tg]));
        return;
    }

    if ($state === 'await_withdraw_amount') {
        $a = parse_amount($text);
        if ($a === null) {
            bot_send($chat, 'Send only the amount, like <code>500</code>.', [[btn('Cancel', 'menu', 'danger')]]);
            return;
        }
        bot_withdraw_confirm($chat, $user, $a);
        return;
    }

    // a 12-digit number is a UTR
    $digits = preg_replace('/[\s\-]/', '', $text);
    if (preg_match('/^\d{12}$/', $digits)) {
        $oid = $state === 'await_utr' ? (int) $user['state_data'] : 0;
        if ($oid === 0) {
            $o = db_one("SELECT id FROM orders WHERE tg_id = ? AND status IN ('pending','expired') AND created_at > ? ORDER BY id DESC LIMIT 1", [$tg, time() - 86400]);
            $oid = $o ? (int) $o['id'] : 0;
        }
        if ($oid === 0) {
            bot_send($chat, 'You have no unpaid QR. Tap <b>Add Money</b> first, pay, then send the UTR.', bot_menu_kb());
            return;
        }
        bot_check_utr($chat, $user, $oid, $digits);
        return;
    }

    if ($state === 'await_amount') {
        $a = parse_amount($text);
        if ($a === null) {
            bot_send($chat, 'Send only the amount as a number, like <code>250</code> or <code>99.50</code>.', [[btn('Cancel', 'menu', 'danger')]]);
            return;
        }
        bot_create_order($chat, $user, $a);
        return;
    }

    if ($state === 'await_utr') {
        bot_send($chat, 'That is not a UTR. A UTR has exactly <b>12 digits</b>, like <code>123456789012</code>. Find it in your UPI app under transaction details.', [[btn('Cancel', 'menu', 'danger')]]);
        return;
    }

    $a = parse_amount($text);
    if ($a !== null && bot_ready()) {
        bot_create_order($chat, $user, $a);
        return;
    }
    bot_send($chat, "\u{1F447} Choose an option below.", bot_menu_kb());
}

function bot_route(string $act, int $chat, array $user): void
{
    switch ($act) {
        case 'gen':
            bot_ask_amount($chat, $user);
            return;
        case 'wd':
            bot_withdraw_home($chat, $user);
            return;
        case 'bal':
            bot_balance($chat, $user);
            return;
        case 'hist':
            bot_history($chat, $user, 0);
            return;
        case 'help':
            bot_help($chat, $user);
            return;
        case 'support':
            $sup = bot_support_url();
            if ($sup === '') {
                bot_help($chat, $user);
            } else {
                bot_send($chat, "\u{1F4AC} Need help? Message our support team.", [[btn_url('Open support chat', $sup, 'primary')]]);
            }
            return;
    }
}

function bot_on_callback(array $cb): void
{
    $cbId = (string) $cb['id'];
    $data = (string) ($cb['data'] ?? '');
    $from = $cb['from'] ?? [];
    $msg = $cb['message'] ?? null;
    if (empty($from['id']) || !$msg || ($msg['chat']['type'] ?? '') !== 'private') {
        tg_answer_cb($cbId);
        return;
    }
    $chat = (int) $msg['chat']['id'];
    $user = bot_user_upsert($from);
    if (!bot_flood_ok($user, $chat)) {
        tg_answer_cb($cbId, 'Slow down, please wait a moment.');
        return;
    }
    if ((int) $user['blocked'] === 1) {
        tg_answer_cb($cbId, 'Your account is blocked.', true);
        return;
    }
    $tg = (int) $user['tg_id'];
    $parts = explode(':', $data);
    $act = $parts[0];
    $arg = $parts[1] ?? '';

    switch ($act) {
        case 'menu':
            tg_answer_cb($cbId);
            bot_set_state($tg, null);
            bot_send($chat, "\u{1F3E0} <b>Menu</b>\nBalance: <b>" . money((int) $user['balance']) . '</b>', bot_menu_kb());
            return;
        case 'gen':
        case 'wd':
        case 'bal':
        case 'help':
            tg_answer_cb($cbId);
            bot_set_state($tg, null);
            bot_route($act, $chat, $user);
            return;
        case 'hist':
            tg_answer_cb($cbId);
            bot_history($chat, $user, max(0, (int) $arg));
            return;
        case 'custom':
            tg_answer_cb($cbId);
            bot_set_state($tg, 'await_amount');
            bot_send($chat, "\u{270F}\u{FE0F} Type the amount in rupees, like <code>250</code>.", [[btn('Cancel', 'menu', 'danger')]]);
            return;
        case 'amt':
            tg_answer_cb($cbId, 'Making your QR...');
            bot_create_order($chat, $user, (int) $arg);
            return;
        case 'paid':
            $o = order_get((int) $arg);
            if (!$o || (int) $o['tg_id'] !== $tg) {
                tg_answer_cb($cbId, 'Order not found', true);
                return;
            }
            if ($o['status'] === 'paid') {
                tg_answer_cb($cbId, 'This payment is already added.', true);
                return;
            }
            if ($o['status'] === 'cancelled') {
                tg_answer_cb($cbId, 'This QR was cancelled.', true);
                return;
            }
            if (setting('auto_match') === '1' && $o['mode'] !== 'utr') {
                tg_answer_cb($cbId, 'Checking your payment...');
                bot_auto_check($chat, $user, $o);
                return;
            }
            tg_answer_cb($cbId);
            bot_ask_utr($chat, $user, $o);
            return;
        case 'pt':
        case 'ct':
        case 'ut':
            $o = order_by_token($arg);
            if (!$o) {
                tg_answer_cb($cbId, 'This QR is not valid.', true);
                return;
            }
            if ($o['status'] === 'paid') {
                tg_answer_cb($cbId, 'This payment is already verified.', true);
                return;
            }
            if (!in_array($o['status'], ['pending', 'expired'], true)) {
                tg_answer_cb($cbId, 'This QR was cancelled.', true);
                return;
            }
            if ((int) $o['tg_id'] !== $tg) {
                db_exec('UPDATE orders SET payer_tg_id = ? WHERE id = ? AND payer_tg_id IS NULL', [$tg, $o['id']]);
            }
            if ($act === 'ut' || ($act === 'pt' && ($o['mode'] === 'utr' || setting('auto_match') !== '1'))) {
                tg_answer_cb($cbId);
                bot_ask_utr($chat, $user, $o);
                return;
            }
            if ($act === 'ct' && !empty($o['pending_utr'])) {
                tg_answer_cb($cbId, 'Checking again...');
                bot_check_utr($chat, $user, (int) $o['id'], (string) $o['pending_utr'], true);
                return;
            }
            tg_answer_cb($cbId, 'Checking your payment...');
            bot_auto_check($chat, $user, $o);
            return;
        case 'mk':
            $p2 = explode(':', $data);
            tg_answer_cb($cbId, 'Making your QR...');
            bot_create_order($chat, $user, (int) ($p2[2] ?? 0), ($p2[1] ?? '') === 'u' ? 'utr' : 'auto');
            return;
        case 'again':
            tg_answer_cb($cbId, 'Making your QR...');
            bot_create_order($chat, $user, (int) $arg);
            return;
        case 'utr':
            $o = order_get((int) $arg);
            if (!$o || (int) $o['tg_id'] !== $tg || !in_array($o['status'], ['pending', 'expired'], true)) {
                tg_answer_cb($cbId, 'This QR is not waiting for payment.', true);
                return;
            }
            tg_answer_cb($cbId);
            bot_ask_utr($chat, $user, $o);
            return;
        case 'chk':
            $o = order_get((int) $arg);
            if (!$o || (int) $o['tg_id'] !== $tg) {
                tg_answer_cb($cbId, 'Order not found', true);
                return;
            }
            if ($o['status'] === 'paid') {
                tg_answer_cb($cbId, 'Already added to your balance.', true);
                return;
            }
            if (!empty($o['pending_utr'])) {
                tg_answer_cb($cbId, 'Checking again...');
                bot_check_utr($chat, $user, (int) $o['id'], (string) $o['pending_utr']);
                return;
            }
            if (setting('auto_match') === '1' && $o['mode'] !== 'utr' && in_array($o['status'], ['pending', 'expired'], true)) {
                tg_answer_cb($cbId, 'Checking again...');
                bot_auto_check($chat, $user, $o);
                return;
            }
            tg_answer_cb($cbId);
            bot_ask_utr($chat, $user, $o);
            return;
        case 'cancel':
            $o = order_get((int) $arg);
            if (!$o || (int) $o['tg_id'] !== $tg) {
                tg_answer_cb($cbId, 'Order not found', true);
                return;
            }
            if (!in_array($o['status'], ['pending', 'expired'], true)) {
                tg_answer_cb($cbId, 'This QR cannot be cancelled now.', true);
                return;
            }
            db_exec("UPDATE orders SET status = 'cancelled', pending_utr = NULL WHERE id = ? AND status IN ('pending','expired')", [$o['id']]);
            bot_set_state($tg, null);
            tg_answer_cb($cbId, 'QR cancelled');
            $o = order_get((int) $o['id']);
            if ($o['qr_msg_id']) {
                tg_edit_caption($chat, (int) $o['qr_msg_id'], bot_order_caption($o), []);
            }
            bot_send($chat, 'QR #' . $o['id'] . ' cancelled. Please do not pay it now.', bot_menu_kb());
            return;
        case 'wda':
            tg_answer_cb($cbId);
            bot_withdraw_confirm($chat, $user, (int) $arg);
            return;
        case 'wdo':
            tg_answer_cb($cbId);
            bot_set_state($tg, 'await_withdraw_amount');
            bot_send($chat, "\u{270F}\u{FE0F} Type the amount to withdraw, like <code>500</code>.\nBalance: <b>" . money((int) $user['balance']) . '</b>', [[btn('Cancel', 'menu', 'danger')]]);
            return;
        case 'wdupi':
            tg_answer_cb($cbId);
            bot_set_state($tg, 'await_payout_upi');
            bot_send($chat, "\u{1F3E6} Send the <b>UPI ID</b> where you want your money, like <code>name@okaxis</code>.\nPlease check it carefully.", [[btn('Cancel', 'menu', 'danger')]]);
            return;
        case 'wdc':
            bot_withdraw_submit($chat, $user, $cbId, $arg);
            return;
    }
    tg_answer_cb($cbId);
}

/* ------------------------------------------------------------- screens */

function bot_welcome(int $chat, array $user): void
{
    $t = bot_t((string) setting('welcome_text'), $user);
    $t .= "\n\n\u{1F45B} Balance: <b>" . money((int) $user['balance']) . '</b>';
    bot_send($chat, $t, null, ['reply_markup' => bot_reply_kb()]);
    bot_send($chat, "\u{1F447} <b>What would you like to do?</b>", bot_menu_kb());
}

function bot_balance(int $chat, array $user): void
{
    $u = db_one('SELECT * FROM users WHERE tg_id = ?', [$user['tg_id']]);
    $pend = (int) db_val("SELECT COALESCE(SUM(amount),0) FROM withdrawals WHERE tg_id = ? AND status = 'pending'", [$u['tg_id']]);
    $line = "\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}\u{2501}";
    $t = "\u{1F45B} <b>Your wallet</b>\n$line\n"
        . "\u{1F4B0} Balance: <b>" . money((int) $u['balance']) . "</b>\n"
        . "\u{2795} Total added: " . money((int) $u['total_in']) . "\n"
        . "\u{2796} Total withdrawn: " . money((int) $u['total_out']) . "\n";
    if ($pend > 0) {
        $t .= "\u{23F3} Withdrawal in process: " . money($pend) . "\n";
    }
    if (!empty($u['payout_upi'])) {
        $t .= "\u{1F3E6} Payout UPI: <code>" . h($u['payout_upi']) . "</code>\n";
    }
    $t .= $line;
    bot_send($chat, $t, bot_menu_kb());
}

function bot_ask_amount(int $chat, array $user): void
{
    if (!bot_ready()) {
        bot_send($chat, 'Adding money is not available right now. Please try again later.');
        return;
    }
    $min = setting_int('min_amount');
    $max = setting_int('max_amount');
    $btns = [];
    foreach (csv_list((string) setting('quick_amounts')) as $q) {
        $p = parse_amount($q);
        if ($p !== null && $p >= $min && $p <= $max) {
            $btns[] = btn(money($p), 'amt:' . $p);
        }
    }
    $kb = array_chunk(array_slice($btns, 0, 9), 3);
    $kb[] = [btn("\u{270F}\u{FE0F} Other amount", 'custom', 'primary'), btn('Cancel', 'menu', 'danger')];
    bot_set_state((int) $user['tg_id'], 'await_amount');
    bot_send($chat, "\u{1F4B0} <b>Add money</b>\n\nChoose an amount, or type any amount from <b>" . money($min) . "</b> to <b>" . money($max) . "</b>.", $kb);
}

function bot_create_order(int $chat, array $user, int $amount, string $mode = ''): void
{
    if (!bot_ready()) {
        bot_send($chat, 'Adding money is not available right now. Please try again later.');
        return;
    }
    $tg = (int) $user['tg_id'];
    $min = setting_int('min_amount');
    $max = setting_int('max_amount');
    if ($amount < $min || $amount > $max) {
        bot_set_state($tg, 'await_amount');
        bot_send($chat, 'Amount must be from <b>' . money($min) . '</b> to <b>' . money($max) . '</b>. Send another amount.', [[btn('Cancel', 'menu', 'danger')]]);
        return;
    }
    orders_expire();
    $pending = (int) db_val("SELECT COUNT(*) FROM orders WHERE tg_id = ? AND status = 'pending'", [$tg]);
    $limit = max(1, setting_int('max_pending_per_user'));
    if ($pending >= $limit) {
        bot_send($chat, "You already have $pending unpaid QR codes. Pay one and send its UTR, or cancel it first.", [[btn("\u{1F4DC} History", 'hist:0', 'primary')]]);
        return;
    }
    // QR per hour limit
    $now = time();
    $u = db_one('SELECT qr_window, qr_count FROM users WHERE tg_id = ?', [$tg]);
    if ($now - (int) $u['qr_window'] >= 3600) {
        db_exec('UPDATE users SET qr_window = ?, qr_count = 0 WHERE tg_id = ?', [$now, $tg]);
        $u['qr_count'] = 0;
    }
    if ((int) $u['qr_count'] >= max(1, setting_int('qr_per_hour'))) {
        bot_send($chat, 'You made too many QR codes this hour. Please try again later.');
        return;
    }
    if ($mode === '') {
        $am = amount_mode();
        if ($am === 'choice') {
            bot_set_state($tg, null);
            bot_send($chat, "\u{1F4B0} <b>How do you want to pay " . money($amount) . "?</b>\n\n\u{26A1} <b>Auto verify</b>: a few paise are added (like " . money($amount + 37) . "). Just pay and tap I have paid.\n\u{1F9FE} <b>Exact amount</b>: pay exactly " . money($amount) . " and send the 12-digit UTR.", [
                [btn("\u{26A1} Auto verify", 'mk:a:' . $amount, 'success')],
                [btn("\u{1F9FE} Exact " . money($amount) . " + UTR", 'mk:u:' . $amount, 'primary')],
                [btn('Cancel', 'menu', 'danger')],
            ]);
            return;
        }
        $mode = $am === 'exact' ? 'utr' : 'auto';
    }
    if (setting('auto_match') !== '1') {
        $mode = 'utr';
    }
    $acc = account_pick($amount);
    if (!$acc) {
        bot_send($chat, 'Adding money is not available for this amount right now. Please try a smaller amount or later.');
        app_log('warn', 'No UPI account available for ' . money($amount));
        return;
    }
    db_exec('UPDATE users SET qr_count = qr_count + 1 WHERE tg_id = ?', [$tg]);
    $o = order_create($tg, $chat, $amount, (int) $acc['id'], $mode);
    bot_set_state($tg, null);
    bot_send_qr($chat, $user, $o);
}

/** Send the QR photo for an order. The owner's copy is the one we edit later. */
function bot_send_qr(int $chat, array $viewer, array $o): void
{
    bot_action($chat, 'upload_photo');
    try {
        $png = qr_card_png(order_upi_link($o), 'Rs ' . money_plain((int) $o['amount']), bot_brand(), 'Scan with any UPI app  |  QR #' . $o['id']);
    } catch (Throwable $e) {
        app_log('error', 'QR failed: ' . $e->getMessage());
        bot_send($chat, 'Could not make the QR right now. Please try again.');
        return;
    }
    $owner = (int) $viewer['tg_id'] === (int) $o['tg_id'];
    $r = tg_send_photo_bytes($chat, $png, bot_order_caption($o, $owner), bot_order_kb($o, $owner));
    if ($owner && !empty($r['ok']) && isset($r['result']['message_id'])) {
        db_exec('UPDATE orders SET qr_msg_id = ? WHERE id = ?', [(int) $r['result']['message_id'], $o['id']]);
    }
}

/** Someone opened a shared QR link (t.me/bot?start=qr_TOKEN). */
function bot_open_shared(int $chat, array $user, string $token): void
{
    orders_expire();
    $o = order_by_token($token);
    if (!$o) {
        bot_send($chat, "\u{26A0}\u{FE0F} This payment link is not valid.", bot_menu_kb());
        return;
    }
    $owner = db_one('SELECT * FROM users WHERE tg_id = ?', [$o['tg_id']]);
    $isOwner = (int) $user['tg_id'] === (int) $o['tg_id'];
    if (!$owner || (int) $owner['blocked'] === 1) {
        bot_send($chat, 'This payment link is not available.', bot_menu_kb());
        return;
    }
    if ($o['status'] === 'paid') {
        bot_send($chat, "\u{2705} <b>Already paid</b>\nQR #" . $o['id'] . ' for ' . money((int) ($o['paid_amount'] ?: $o['amount'])) . ' is done.', bot_menu_kb());
        return;
    }
    if ($o['status'] === 'cancelled') {
        bot_send($chat, "\u{274C} This QR was cancelled. Please don't pay it.", bot_menu_kb());
        return;
    }
    if ($o['status'] === 'expired' && (int) $o['expires_at'] < order_open_window_start()) {
        $kb = $isOwner ? [[btn("\u{1F501} New QR for " . money((int) ($o['base_amount'] ?: $o['amount'])), 'again:' . (int) ($o['base_amount'] ?: $o['amount']), 'success')], [btn("\u{2B05}\u{FE0F} Menu", 'menu')]] : bot_menu_kb();
        bot_send($chat, "\u{231B} This QR has expired." . ($isOwner ? ' Make a new one?' : ' Ask for a new link.'), $kb);
        return;
    }
    if (!$isOwner) {
        $name = trim((string) $owner['first_name']) !== '' ? $owner['first_name'] : 'a user';
        bot_send($chat, "\u{1F4E9} <b>Payment request</b>\n" . h($name) . ' asked for <b>' . money((int) $o['amount']) . "</b>.\nPay with the QR below. The money goes to their " . h(bot_brand()) . ' wallet.');
    }
    bot_send_qr($chat, $user, $o);
}

function bot_order_caption(array $o, bool $owner = true): string
{
    $amt = money((int) $o['amount']);
    $id = (int) $o['id'];
    switch ($o['status']) {
        case 'paid':
            $pa = money((int) ($o['paid_amount'] ?: $o['amount']));
            return "\u{2705} <b>PAID $pa</b>\nQR #$id \u{2022} added to your balance\n" . (!empty($o['payer_vpa']) ? 'From: <code>' . h($o['payer_vpa']) . "</code>\n" : '') . "UTR: <code>" . h((string) $o['utr']) . "</code>\n" . h(date('d M, h:i A', (int) $o['paid_at']));
        case 'cancelled':
            return "\u{274C} <b>Cancelled</b>\nQR #$id for $amt. Do not pay this QR.";
        default:
            $a = $o['account_id'] ? account_get((int) $o['account_id']) : null;
            $upi = h($a ? (string) $a['upi_id'] : '');
            $till = date('h:i A', (int) $o['expires_at']);
            $auto = setting('auto_match') === '1' && $o['mode'] !== 'utr';
            $paiseNote = ($auto && (int) $o['amount'] !== (int) ($o['base_amount'] ?: $o['amount']))
                ? "\n<i>The extra paise help us find your payment automatically. Please don't change the amount.</i>\n" : '';
            return "\u{1F4B3} <b>Pay exactly $amt</b>\n"
                . "UPI ID: <code>$upi</code>\n"
                . "QR #$id \u{2022} valid till $till\n" . $paiseNote . "\n"
                . "1\u{FE0F}\u{20E3} Scan in any UPI app and pay exactly <b>$amt</b>\n"
                . ($auto ? "2\u{FE0F}\u{20E3} Tap <b>I have paid</b>. No UTR needed\n" : "2\u{FE0F}\u{20E3} Tap <b>I have paid</b> and send the 12-digit UTR\n")
                . ($owner ? "3\u{FE0F}\u{20E3} Money is added to your balance" : "3\u{FE0F}\u{20E3} The money reaches the person who sent you this link")
                . (order_share_link($o) !== '' && $owner ? "\n\n\u{1F517} Someone else can pay this for you: tap <b>Share</b>." : '');
    }
}

function bot_order_kb(array $o, bool $owner = true): array
{
    if ($o['status'] !== 'pending' && $o['status'] !== 'expired') {
        return [];
    }
    $kb = [];
    $a = $o['account_id'] ? account_get((int) $o['account_id']) : null;
    $kb[] = [btn("\u{2705} I have paid", 'pt:' . $o['token'], 'success')];
    $row = [];
    if ($a) {
        $row[] = ['text' => "\u{1F4CB} Copy UPI ID", 'copy_text' => ['text' => (string) $a['upi_id']]];
    }
    $row[] = ['text' => "\u{1F4B0} Copy amount", 'copy_text' => ['text' => number_format((int) $o['amount'] / 100, 2, '.', '')]];
    $kb[] = $row;
    $link = order_share_link($o);
    if ($link !== '') {
        $msg = 'Please pay ' . money((int) $o['amount']) . ' with this UPI QR on ' . bot_brand() . ':';
        $kb[] = [
            btn_url("\u{1F4E4} Share", 'https://t.me/share/url?url=' . rawurlencode($link) . '&text=' . rawurlencode($msg), 'primary'),
            btn_url("\u{1F7E2} WhatsApp", 'https://wa.me/?text=' . rawurlencode($msg . ' ' . $link)),
            ['text' => "\u{1F517} Copy link", 'copy_text' => ['text' => $link]],
        ];
    }
    if ($owner) {
        $kb[] = [btn("\u{2716} Cancel QR", 'cancel:' . $o['id'], 'danger')];
    }
    return $kb;
}

function bot_ask_utr(int $chat, array $user, array $o): void
{
    bot_set_state((int) $user['tg_id'], 'await_utr', (string) $o['id']);
    bot_send($chat, "\u{1F9FE} Send the <b>12-digit UTR</b> (UPI Ref No.) of your <b>" . money((int) $o['amount']) . "</b> payment.\n\n<b>Where to find it</b>\n\u{2022} GPay: UPI transaction ID\n\u{2022} PhonePe: UTR\n\u{2022} Paytm: UPI Ref No.", [[btn('Cancel', 'menu', 'danger')]]);
}

/**
 * "I have paid" in automatic mode: look for the payment for up to N seconds,
 * no UTR needed. If it is not there yet, the cron job keeps looking and the
 * user gets a message the moment it is verified.
 */
function bot_auto_check(int $chat, array $user, array $o): void
{
    $tg = (int) $user['tg_id'];
    $now = time();
    $tries = (int) $user['utr_tries'];
    if ($now - (int) $user['utr_window'] > 3600) {
        $tries = 0;
        db_exec('UPDATE users SET utr_tries = 0, utr_window = ? WHERE tg_id = ?', [$now, $tg]);
    }
    if ($tries >= max(1, setting_int('utr_tries_per_hour'))) {
        bot_send($chat, 'Too many checks. Your payment is still added automatically when it is verified. Please wait.', bot_menu_kb());
        return;
    }
    db_exec('UPDATE users SET utr_tries = utr_tries + 1 WHERE tg_id = ?', [$tg]);
    bot_set_state($tg, null);
    $bars = ["\u{25B0}\u{25B1}\u{25B1}\u{25B1}\u{25B1}", "\u{25B0}\u{25B0}\u{25B1}\u{25B1}\u{25B1}", "\u{25B0}\u{25B0}\u{25B0}\u{25B1}\u{25B1}", "\u{25B0}\u{25B0}\u{25B0}\u{25B0}\u{25B1}"];
    $head = "\u{1F50E} <b>Verifying your payment</b>\n" . money((int) $o['amount']) . " \u{2022} QR #" . $o['id'] . "\n";
    $wait = tg_send($chat, $head . $bars[0]);
    $waitId = isset($wait['result']['message_id']) ? (int) $wait['result']['message_id'] : 0;
    $acc = $o['account_id'] ? account_get((int) $o['account_id']) : null;
    $deadline = time() + max(5, min(45, setting_int('auto_wait_seconds')));
    $round = 0;
    do {
        if ($acc && (int) $acc['imap_enabled'] === 1) {
            imap_sync_account($acc); // waits 5s between checks on its own
        } else {
            sleep(5);
        }
        $cur = order_get((int) $o['id']);
        if ($cur && $cur['status'] === 'paid') {
            if ($waitId) {
                tg_call('deleteMessage', ['chat_id' => $chat, 'message_id' => $waitId], [], null, 8);
            }
            return; // bot_on_paid already sent the confirmation
        }
        $round++;
        if ($waitId && isset($bars[$round])) {
            tg_edit($chat, $waitId, $head . $bars[min($round, 3)]);
        }
    } while (time() < $deadline);
    $text = "\u{23F3} <b>Not received yet</b>\n" . money((int) $o['amount']) . " \u{2022} QR #" . $o['id'] . "\n\nPayments can take 1-2 minutes to show. You don't need to do anything: I keep checking and will message you here as soon as it is verified.\n\nMake sure you paid exactly <b>" . money((int) $o['amount']) . "</b>.";
    $kb = [[btn("\u{1F504} Check again", 'ct:' . $o['token'], 'primary'), btn("\u{1F9FE} Send UTR", 'ut:' . $o['token'])], [btn("\u{2B05}\u{FE0F} Menu", 'menu')]];
    if ($waitId) {
        $e = tg_edit($chat, $waitId, $text, $kb);
        if (!empty($e['ok'])) {
            return;
        }
    }
    bot_send($chat, $text, $kb);
}

function bot_check_utr(int $chat, array $user, int $orderId, string $utr, bool $viaLink = false): void
{
    $tg = (int) $user['tg_id'];
    $o = order_get($orderId);
    $allowed = $o && ((int) $o['tg_id'] === $tg || $viaLink || ($user['state'] === 'await_utr' && (int) $user['state_data'] === $orderId));
    if (!$allowed) {
        bot_send($chat, 'Order not found.', bot_menu_kb());
        return;
    }
    if ($o['status'] === 'paid') {
        bot_send($chat, 'QR #' . $o['id'] . ' is already added to your balance.', bot_menu_kb());
        return;
    }
    $now = time();
    $tries = (int) $user['utr_tries'];
    if ($now - (int) $user['utr_window'] > 3600) {
        $tries = 0;
        db_exec('UPDATE users SET utr_tries = 0, utr_window = ? WHERE tg_id = ?', [$now, $tg]);
    }
    if ($tries >= max(1, setting_int('utr_tries_per_hour'))) {
        bot_send($chat, 'Too many UTR checks. Please wait an hour or contact support.', bot_menu_kb());
        return;
    }
    if ((int) $o['attempts'] >= max(1, setting_int('max_utr_tries'))) {
        bot_send($chat, 'Too many tries for QR #' . $o['id'] . '. Please contact support with your UTR.', bot_menu_kb());
        return;
    }
    db_exec('UPDATE users SET utr_tries = utr_tries + 1 WHERE tg_id = ?', [$tg]);
    db_exec('UPDATE orders SET attempts = attempts + 1 WHERE id = ?', [$o['id']]);

    $wait = tg_send($chat, "\u{1F50E} <b>Checking your payment</b>\nUTR <code>" . h($utr) . "</code>\n\u{25B0}\u{25B1}\u{25B1}\u{25B1}\u{25B1}");
    $waitId = isset($wait['result']['message_id']) ? (int) $wait['result']['message_id'] : 0;

    $res = payment_claim($orderId, $utr, 'user');
    if ($res['code'] === 'not_found') {
        if ($waitId) {
            tg_edit($chat, $waitId, "\u{1F504} <b>Verifying payment...</b>\nUTR <code>" . h($utr) . "</code>\n\u{25B0}\u{25B0}\u{25B0}\u{25B1}\u{25B1}");
        }
        $acc = $o['account_id'] ? account_get((int) $o['account_id']) : null;
        if ($acc && (int) $acc['imap_enabled'] === 1) {
            imap_sync_account($acc);
        }
        $res = payment_claim($orderId, $utr, 'user');
    }
    if ($res['code'] === 'ok' || $res['code'] === 'ok_again') {
        bot_set_state($tg, null);
        if ($waitId) {
            tg_call('deleteMessage', ['chat_id' => $chat, 'message_id' => $waitId], [], null, 8);
        }
        return; // bot_on_paid already sent the confirmation
    }
    $text = bot_claim_message($res, $o);
    $kb = bot_menu_kb();
    if ($res['code'] === 'not_found') {
        $kb = [[btn("\u{1F504} Check again", 'ct:' . $o['token'], 'primary')], [btn("\u{2B05}\u{FE0F} Menu", 'menu')]];
    }
    if ($waitId) {
        $e = tg_edit($chat, $waitId, $text, $kb);
        if (!empty($e['ok'])) {
            return;
        }
    }
    bot_send($chat, $text, $kb);
}

function bot_claim_message(array $res, array $o): string
{
    $amt = money((int) $o['amount']);
    switch ($res['code']) {
        case 'not_found':
            return "\u{23F3} <b>Payment not found yet</b> for QR #{$o['id']}.\n\nPayments can take 1-2 minutes to show. I will add it automatically as soon as it is verified, or tap <b>Check again</b>.\n\nCheck that the UTR is right and you paid exactly <b>$amt</b>.";
        case 'used':
            return "\u{26D4} This UTR is already used.";
        case 'amount_mismatch':
            $paid = isset($res['mail']['amount']) ? money((int) $res['mail']['amount']) : 'a different amount';
            return "\u{26A0}\u{FE0F} Amount does not match. This UTR is for <b>$paid</b>, but QR #{$o['id']} is for <b>$amt</b>. Please contact support.";
        case 'too_early':
            return "\u{26A0}\u{FE0F} This payment was made before QR #{$o['id']} was created, so it cannot be used for it.";
        case 'too_late':
            return "\u{26A0}\u{FE0F} This payment came long after QR #{$o['id']} expired. Please contact support.";
        case 'cancelled':
            return "QR #{$o['id']} was cancelled.";
        case 'already_paid':
            return "QR #{$o['id']} is already added to your balance.";
        default:
            return 'Something went wrong. Please try again.';
    }
}

/** Called once an order becomes paid (by user, auto-match or admin). */
function bot_on_paid(array $o): void
{
    $chat = (int) ($o['chat_id'] ?: $o['tg_id']);
    $bal = wallet_balance((int) $o['tg_id']);
    if (setting_has('bot_token')) {
        if ($o['qr_msg_id']) {
            tg_edit_caption($chat, (int) $o['qr_msg_id'], bot_order_caption($o), []);
        }
        $paid = (int) ($o['paid_amount'] ?: $o['amount']);
        $base = (int) ($o['base_amount'] ?: $o['amount']);
        $kb = array_merge([[btn("\u{1F501} Add " . money($base) . ' again', 'again:' . $base, 'success')]], bot_menu_kb());
        $byFriend = !empty($o['payer_tg_id']) && (int) $o['payer_tg_id'] !== (int) $o['tg_id'];
        bot_send($chat, "\u{1F389} <b>Payment verified!</b>\n\n\u{2795} <b>" . money($paid) . "</b> added to your wallet\n" . (!empty($o['payer_vpa']) ? "\u{1F4E4} From: <code>" . h($o['payer_vpa']) . "</code>\n" : '') . ($byFriend ? "\u{1F91D} Paid by " . bot_user_line((int) $o['payer_tg_id']) . " through your shared link\n" : '') . "\u{1F45B} New balance: <b>" . money($bal) . "</b>\n\u{1F9FE} UTR <code>" . h((string) $o['utr']) . '</code>', $kb, ['effect' => true]);
        if ($byFriend) {
            $ow = db_one('SELECT first_name FROM users WHERE tg_id = ?', [$o['tg_id']]);
            bot_send((int) $o['payer_tg_id'], "\u{2705} <b>Thank you!</b> Your " . money($paid) . ' payment to ' . h((string) ($ow['first_name'] ?? 'the user')) . " is verified.\nUTR <code>" . h((string) $o['utr']) . '</code>', bot_menu_kb(), ['effect' => true]);
        }
    }
    $a = $o['account_id'] ? account_get((int) $o['account_id']) : null;
    $how = ['utr' => 'UTR', 'auto' => 'auto (amount)', 'auto+payer' => 'auto (amount + payer)', 'payer' => 'known payer', 'admin' => 'admin'];
    bot_admin_alert("\u{1F4B0} <b>New deposit " . money((int) ($o['paid_amount'] ?: $o['amount'])) . "</b>\nQR #" . (int) $o['id'] . ' to ' . h(account_label($a)) . "\nFrom: <code>" . h((string) ($o['payer_vpa'] ?: '?')) . "</code>\nUser: " . bot_user_line((int) $o['tg_id']) . "\nUTR: <code>" . h((string) $o['utr']) . "</code>\nMatched by: " . h($how[(string) $o['match_method']] ?? (string) $o['paid_by']));
}

function bot_user_line(int $tgId): string
{
    $u = db_one('SELECT * FROM users WHERE tg_id = ?', [$tgId]);
    if (!$u) {
        return '<code>' . $tgId . '</code>';
    }
    return h(trim($u['first_name'] . ' ' . $u['last_name'])) . ($u['username'] ? ' (@' . h($u['username']) . ')' : '') . ' <code>' . $tgId . '</code>';
}

function bot_admin_alert(string $text, ?array $kb = null): void
{
    if (!setting_has('bot_token')) {
        return;
    }
    foreach (csv_list((string) setting('admin_chat_ids')) as $aid) {
        if (preg_match('/^-?\d+$/', $aid)) {
            tg_send((int) $aid, $text, $kb);
        }
    }
}

/* ---------------------------------------------------------- withdrawals */

function bot_withdraw_home(int $chat, array $user): void
{
    $u = db_one('SELECT * FROM users WHERE tg_id = ?', [$user['tg_id']]);
    if (setting('withdraw_enabled') !== '1') {
        bot_send($chat, 'Withdrawals are paused right now. Please try later.', bot_menu_kb());
        return;
    }
    $pend = db_one("SELECT * FROM withdrawals WHERE tg_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$u['tg_id']]);
    if ($pend && (int) db_val("SELECT COUNT(*) FROM withdrawals WHERE tg_id = ? AND status = 'pending'", [$u['tg_id']]) >= max(1, setting_int('withdraw_max_pending'))) {
        bot_send($chat, "\u{23F3} <b>Withdrawal #" . $pend['id'] . " is in process</b>\n" . money((int) $pend['net']) . ' to <code>' . h($pend['upi_id']) . "</code>\nRequested " . h(date('d M, h:i A', (int) $pend['created_at'])) . "\n\nYou get it within " . h((string) setting('payout_time_text')) . '.', bot_menu_kb());
        return;
    }
    if (empty($u['payout_upi'])) {
        bot_set_state((int) $u['tg_id'], 'await_payout_upi');
        bot_send($chat, "\u{1F3E6} <b>Add your UPI ID</b>\n\nSend the UPI ID where you want your money, like <code>name@okaxis</code>.", [[btn('Cancel', 'menu', 'danger')]]);
        return;
    }
    $bal = (int) $u['balance'];
    $min = setting_int('withdraw_min');
    $t = "\u{1F4B8} <b>Withdraw</b>\n\n"
        . "\u{1F45B} Balance: <b>" . money($bal) . "</b>\n"
        . "\u{1F3E6} To: <code>" . h($u['payout_upi']) . "</code>\n"
        . "\u{1F4CC} Fee: " . withdraw_pct_label() . " \u{2022} Min " . money($min) . "\n"
        . "\u{23F1}\u{FE0F} Paid within " . h((string) setting('payout_time_text'));
    if ($bal < $min) {
        $t .= "\n\nYou need at least <b>" . money($min) . '</b> to withdraw.';
        bot_send($chat, $t, [[btn("\u{1F4B0} Add Money", 'gen', 'success'), btn("\u{270F}\u{FE0F} Change UPI", 'wdupi')], [btn("\u{2B05}\u{FE0F} Menu", 'menu')]]);
        return;
    }
    $t .= "\n\nChoose how much to withdraw:";
    $max = setting_int('withdraw_max');
    $all = $max > 0 ? min($bal, $max) : $bal;
    $half = (int) floor($bal / 2);
    $row = [btn('All ' . money($all), 'wda:' . $all, 'success')];
    if ($half >= $min && $half !== $all) {
        $row[] = btn('Half ' . money($half), 'wda:' . $half);
    }
    bot_send($chat, $t, [$row, [btn("\u{270F}\u{FE0F} Other amount", 'wdo', 'primary'), btn("\u{1F3E6} Change UPI", 'wdupi')], [btn('Cancel', 'menu', 'danger')]]);
}

function bot_withdraw_confirm(int $chat, array $user, int $amount): void
{
    $u = db_one('SELECT * FROM users WHERE tg_id = ?', [$user['tg_id']]);
    $why = withdraw_block_reason($u, $amount);
    if ($why !== '') {
        bot_set_state((int) $u['tg_id'], null);
        bot_send($chat, "\u{26A0}\u{FE0F} " . h($why), [[btn("\u{1F4B8} Withdraw", 'wd', 'primary'), btn("\u{2B05}\u{FE0F} Menu", 'menu')]]);
        return;
    }
    $fee = withdraw_fee($amount);
    $net = $amount - $fee;
    $nonce = substr(rand_token(4), 0, 8);
    bot_set_state((int) $u['tg_id'], 'confirm_withdraw', json_encode(['a' => $amount, 'n' => $nonce]));
    $t = "\u{1F9FE} <b>Confirm withdrawal</b>\n\n"
        . "Amount: <b>" . money($amount) . "</b>\n"
        . "Fee (" . withdraw_pct_label() . "): \u{2212}" . money($fee) . "\n"
        . "You get: <b>" . money($net) . "</b>\n"
        . "To: <code>" . h($u['payout_upi']) . "</code>\n\n"
        . "\u{23F1}\u{FE0F} Paid within " . h((string) setting('payout_time_text')) . '.';
    bot_send($chat, $t, [[btn("\u{2705} Confirm", 'wdc:' . $nonce, 'success'), btn("\u{2716} Cancel", 'menu', 'danger')]]);
}

function bot_withdraw_submit(int $chat, array $user, string $cbId, string $nonce): void
{
    $tg = (int) $user['tg_id'];
    $st = json_decode((string) $user['state_data'], true);
    if ($user['state'] !== 'confirm_withdraw' || !is_array($st) || !hash_equals((string) ($st['n'] ?? ''), $nonce)) {
        tg_answer_cb($cbId, 'This button has expired. Start again.', true);
        return;
    }
    // one tap only: clear the confirm state atomically, a second tap finds nothing
    if (db_exec("UPDATE users SET state = NULL, state_data = NULL WHERE tg_id = ? AND state = 'confirm_withdraw' AND state_data = ?", [$tg, (string) $user['state_data']]) !== 1) {
        tg_answer_cb($cbId, 'Already sent.', true);
        return;
    }
    tg_answer_cb($cbId, 'Sending request...');
    $r = withdraw_request($tg, (int) $st['a']);
    if (!$r['ok']) {
        bot_send($chat, "\u{26A0}\u{FE0F} " . h($r['message']), bot_menu_kb());
        return;
    }
    $w = $r['withdrawal'];
    $bal = wallet_balance($tg);
    bot_send($chat, "\u{2705} <b>Withdrawal requested</b>\n\n#" . $w['id'] . " \u{2022} " . money((int) $w['net']) . ' to <code>' . h($w['upi_id']) . "</code>\nYou will get it within " . h((string) setting('payout_time_text')) . ".\n\n\u{1F45B} Balance now: <b>" . money($bal) . '</b>', bot_menu_kb(), ['effect' => true]);
    $kb = null;
    if (stripos(base_url(), 'https://') === 0) {
        $kb = [[btn_url('Open withdrawals', base_url() . '/admin/withdrawals.php', 'primary')]];
    }
    bot_admin_alert("\u{1F514} <b>Withdrawal request #" . $w['id'] . "</b>\nPay <b>" . money((int) $w['net']) . '</b> to <code>' . h($w['upi_id']) . "</code>\nAmount " . money((int) $w['amount']) . " \u{2022} fee " . money((int) $w['fee']) . "\nUser: " . bot_user_line($tg), $kb);
}

/** Tell the user when the admin pays or rejects a withdrawal. */
function bot_on_withdraw_update(array $w): void
{
    if (!setting_has('bot_token')) {
        return;
    }
    $chat = (int) $w['tg_id'];
    if ($w['status'] === 'paid') {
        $t = "\u{1F389} <b>Withdrawal paid!</b>\n\n#" . $w['id'] . " \u{2022} <b>" . money((int) $w['net']) . '</b> sent to <code>' . h($w['upi_id']) . '</code>';
        if (!empty($w['payout_ref'])) {
            $t .= "\nRef: <code>" . h($w['payout_ref']) . '</code>';
        }
        bot_send($chat, $t, bot_menu_kb(), ['effect' => true]);
    } elseif ($w['status'] === 'rejected') {
        $t = "\u{274C} <b>Withdrawal #" . $w['id'] . " was not approved</b>\n";
        if (!empty($w['admin_note'])) {
            $t .= 'Reason: ' . h($w['admin_note']) . "\n";
        }
        $t .= "\u{21A9}\u{FE0F} " . money((int) $w['amount']) . ' is back in your balance (now ' . money(wallet_balance($chat)) . ').';
        bot_send($chat, $t, bot_menu_kb());
    }
}

/* --------------------------------------------------------------- lists */

function bot_history(int $chat, array $user, int $offset): void
{
    orders_expire();
    $tg = (int) $user['tg_id'];
    $per = 10;
    $total = (int) db_val('SELECT COUNT(*) FROM ledger WHERE tg_id = ?', [$tg]);
    $rows = db_all('SELECT * FROM ledger WHERE tg_id = ? ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . (int) $offset, [$tg]);
    $lines = ["\u{1F4DC} <b>Your history</b>"];
    if (!$rows && $offset === 0) {
        $lines[] = 'No transactions yet.';
    }
    foreach ($rows as $r) {
        $amt = (int) $r['amount'];
        $icon = $amt >= 0 ? "\u{1F7E2} +" : "\u{1F534} \u{2212}";
        $extra = '';
        if ($r['type'] === 'withdraw' && preg_match('/^wd:(\d+)$/', (string) $r['ref'], $m)) {
            $w = withdraw_get((int) $m[1]);
            if ($w) {
                $extra = $w['status'] === 'pending' ? " \u{23F3} in process" : ($w['status'] === 'paid' ? " \u{2705} paid " . money((int) $w['net']) : " \u{21A9}\u{FE0F} returned");
            }
        }
        if ($r['type'] === 'deposit' && preg_match('/ from (\S+@\S+)$/', (string) $r['note'], $m)) {
            $extra = ' from <code>' . h($m[1]) . '</code>';
        }
        $lines[] = $icon . money(abs($amt)) . " \u{2022} " . h(ledger_type_label($r['type'])) . $extra . "\n      <i>" . h(date('d M, h:i A', (int) $r['created_at'])) . '</i>';
    }
    $kb = [];
    if ($offset === 0) {
        $pending = db_all("SELECT * FROM orders WHERE tg_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 3", [$tg]);
        if ($pending) {
            $lines[] = "\n\u{23F3} <b>Unpaid QR codes</b>";
            foreach ($pending as $p) {
                $lines[] = '#' . $p['id'] . ' ' . money((int) $p['amount']) . " \u{2022} valid till " . date('h:i A', (int) $p['expires_at']);
                $kb[] = [btn('I paid QR #' . $p['id'] . ' (' . money((int) $p['amount']) . ')', 'paid:' . $p['id'], 'success')];
            }
        }
    }
    $nav = [];
    if ($offset > 0) {
        $nav[] = btn("\u{2B05}\u{FE0F} Newer", 'hist:' . max(0, $offset - $per));
    }
    if ($offset + $per < $total) {
        $nav[] = btn("Older \u{27A1}\u{FE0F}", 'hist:' . ($offset + $per));
    }
    if ($nav) {
        $kb[] = $nav;
    }
    $kb[] = [btn("\u{1F45B} Balance", 'bal'), btn("\u{2B05}\u{FE0F} Menu", 'menu')];
    bot_send($chat, implode("\n", $lines), $kb);
}

function bot_help(int $chat, array $user): void
{
    $t = bot_t((string) setting('help_text'), $user);
    if (setting('withdraw_enabled') === '1') {
        $t .= "\n\n<b>Withdraw</b>\nTap Withdraw, add your UPI ID and choose an amount. Fee " . withdraw_pct_label() . ', paid within ' . h((string) setting('payout_time_text')) . '.';
    }
    $sup = trim((string) setting('support_contact'));
    if ($sup !== '') {
        $t .= "\n\nSupport: " . h($sup);
    }
    bot_send($chat, $t, bot_menu_kb());
}
