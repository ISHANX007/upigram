<?php
/**
 * End-to-end checks against an installed copy. Run by tests/run.sh, not by hand:
 *   php tests/cases.php /path/to/installed/upigram http://127.0.0.1:PORT
 */
$root = $argv[1] ?? '';
$fakeTg = $argv[2] ?? '';
require $root . '/app/bootstrap.php';

$fails = 0;
$n = 0;
function check(bool $ok, string $what): void
{
    global $fails, $n;
    $n++;
    echo ($ok ? "  ok  " : "  FAIL") . "  $what\n";
    if (!$ok) {
        $fails++;
    }
}
function tg_calls(): array
{
    $out = [];
    foreach (@file(getenv('FAKE_TG_LOG'), FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        $out[] = json_decode($l, true);
    }
    return $out;
}
function mail_raw(array $o): string
{
    $o += ['from' => 'FamApp <no-reply@famapp.in>', 'auth_domain' => 'famapp.in', 'dmarc' => 'pass', 'to' => 'shop@example.com',
        'amount' => '100.00', 'utr' => '123456789012', 'payer' => 'friend@okaxis', 'date' => time(), 'mid' => bin2hex(random_bytes(6))];
    return "Delivered-To: {$o['to']}\r\n"
        . "Authentication-Results: mx.google.com;\r\n       dkim={$o['dmarc']} header.i=@{$o['auth_domain']};\r\n       dmarc={$o['dmarc']} (p=REJECT) header.from={$o['auth_domain']}\r\n"
        . "From: {$o['from']}\r\nTo: {$o['to']}\r\nSubject: Payment received\r\n"
        . 'Date: ' . date('r', $o['date']) . "\r\nMessage-ID: <{$o['mid']}@test>\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
        . "Hi, you have successfully received \u{20B9}{$o['amount']} from {$o['payer']}.\r\nUTR No: {$o['utr']}\r\nTransaction ID: FMPIB{$o['mid']}\r\n";
}
function start(int $uid, string $text): void
{
    bot_handle_update(['update_id' => random_int(1, 1e9), 'message' => ['message_id' => random_int(1, 1e6), 'date' => time(),
        'from' => ['id' => $uid, 'first_name' => 'User' . $uid, 'is_bot' => false], 'chat' => ['id' => $uid, 'type' => 'private'], 'text' => $text]]);
}

set_settings([
    'bot_token' => '123456:' . str_repeat('A', 35),
    'bot_username' => 'upigram_test_bot',
    'tg_api_base' => $fakeTg,
    'admin_chat_ids' => '999',
    'effects_enabled' => '0',
    'auto_wait_seconds' => '5',
]);
db_exec("INSERT INTO upi_accounts (label, upi_id, payee_name, enabled, weight, imap_enabled, imap_host, imap_port, imap_secure, imap_user, imap_pass, imap_folder, created_at) VALUES ('Test', 'shop@okaxis', 'Test Shop', 1, 1, 0, '', 993, 'ssl', 'shop@example.com', '', 'INBOX', ?)", [time()]);

echo "Presets\n";
$ps = presets_list();
check(isset($ps['famapp']) && !isset($ps['template']), 'famapp preset listed, template hidden');
check(setting('mail_preset') === 'famapp' && setting('allowed_senders') === 'famapp.in, fampay.in', 'FamApp format is the default');
$bad = sys_get_temp_dir() . '/bad-preset.json';
file_put_contents($bad, json_encode(['name' => 'Bad', 'allowed_senders' => 'gmail.com', 'regex_must' => '/x/', 'regex_amount' => '/(\d+)/']));
check(preset_load($bad) === null, 'preset trusting gmail.com is refused');
file_put_contents($bad, json_encode(['name' => 'Bad', 'allowed_senders' => 'bank.example', 'regex_must' => '/x/', 'regex_amount' => '/(unclosed']));
check(preset_load($bad) === null, 'preset with a broken pattern is refused');
check(preset_apply('famapp') && !preset_apply('../etc/passwd'), 'apply works, path tricks do not');

echo "Automatic payment (unique paise)\n";
start(1001, '/start');
start(1001, '/start pay_100');
$o = db_one('SELECT * FROM orders WHERE tg_id = 1001 ORDER BY id DESC LIMIT 1');
check($o && $o['mode'] === 'auto' && $o['amount'] > 10000 && $o['amount'] < 10100, 'QR made for Rs 100 plus unique paise');
$photo = array_filter(tg_calls(), function ($c) { return $c['method'] === 'sendPhoto'; });
check(count($photo) >= 1, 'QR photo sent to Telegram');
$amt = number_format($o['amount'] / 100, 2, '.', '');
$r = payment_ingest(mail_raw(['amount' => $amt, 'utr' => '111111111111']), 'test');
$o2 = order_get((int) $o['id']);
check($r['status'] === 'ok' && $o2['status'] === 'paid' && $o2['match_method'] === 'auto', 'mail with the exact amount marks the QR paid');
check(wallet_balance(1001) === (int) $o['amount'], 'wallet credited with the paid amount');

echo "Security\n";
$r = payment_ingest(mail_raw(['amount' => '55.00', 'utr' => '222222222222', 'dmarc' => 'fail']), 'test');
check($r['status'] === 'rejected', 'mail failing DKIM/DMARC is rejected');
$r = payment_ingest(mail_raw(['amount' => '55.00', 'utr' => '333333333333', 'from' => 'Fake <no-reply@famapp.in.evil.example>', 'auth_domain' => 'famapp.in.evil.example']), 'test');
check($r['status'] === 'rejected', 'look-alike sender domain is rejected');
$r = payment_ingest(mail_raw(['amount' => '55.00', 'utr' => '111111111111']), 'test');
check($r['status'] === 'duplicate', 'same UTR in a second mail is a duplicate');
$before = wallet_balance(1001);
$r = payment_ingest(mail_raw(['amount' => $amt, 'utr' => '111111111111', 'mid' => 'again']), 'test');
check(wallet_balance(1001) === $before, 'replayed mail does not pay twice');

echo "Exact amount + UTR\n";
set_setting('amount_mode', 'exact');
start(1002, '/start pay_250');
$o = db_one('SELECT * FROM orders WHERE tg_id = 1002 ORDER BY id DESC LIMIT 1');
check($o && $o['mode'] === 'utr' && (int) $o['amount'] === 25000, 'exact QR for Rs 250.00');
payment_ingest(mail_raw(['amount' => '250.00', 'utr' => '444444444444', 'payer' => 'someone@ybl']), 'test');
check(order_get((int) $o['id'])['status'] === 'pending', 'exact QR is not auto-paid by amount alone');
$c = payment_claim((int) $o['id'], '444444444444');
check($c['code'] === 'ok' && order_get((int) $o['id'])['status'] === 'paid', 'UTR claim marks it paid');
start(1003, '/start pay_250');
$o3 = db_one('SELECT * FROM orders WHERE tg_id = 1003 ORDER BY id DESC LIMIT 1');
check(payment_claim((int) $o3['id'], '444444444444')['code'] === 'used', 'a used UTR cannot be claimed again by another user');
check(payment_claim((int) $o3['id'], '999999999999')['code'] !== 'ok', 'unknown UTR is not accepted');

echo "Ledger\n";
$bad = 0;
foreach (db_all('SELECT tg_id, balance FROM users') as $u) {
    $sum = (int) db_val('SELECT COALESCE(SUM(amount),0) FROM ledger WHERE tg_id = ?', [$u['tg_id']]);
    if ($sum !== (int) $u['balance']) {
        $bad++;
    }
}
check($bad === 0, 'every balance equals its ledger');

echo "\n" . ($n - $fails) . "/$n passed\n";
exit($fails ? 1 : 0);
