<?php
/** Orders, payment-mail parsing and UTR verification. Amounts are stored in paise. */

/* ---------------------------------------------------------------- orders */

/**
 * Create a QR order. In automatic mode the amount gets a few random paise
 * (₹799 -> ₹799.37) that no other open QR on the same UPI ID has, so the
 * payment can be matched by amount alone, without a UTR.
 */
function order_create(int $tgId, int $chatId, int $baseAmount, int $accountId, string $mode = 'auto'): array
{
    $now = time();
    $exp = $now + max(1, setting_int('order_expiry_min')) * 60;
    $token = rand_token(12);
    $amount = $baseAmount;
    if ($mode === 'auto') {
        $u = order_unique_amount($baseAmount, $accountId);
        if ($u !== null) {
            $amount = $u;
        } else {
            $mode = 'utr'; // every paise value is taken right now: fall back to UTR
        }
    }
    db_exec(
        'INSERT INTO orders (token, tg_id, chat_id, amount, base_amount, status, created_at, expires_at, account_id, mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$token, $tgId, $chatId, $amount, $baseAmount, 'pending', $now, $exp, $accountId, $mode]
    );
    return order_get((int) db()->lastInsertId());
}

/** Amounts that an open (or recently expired) QR on this UPI ID already uses. */
function order_open_window_start(): int
{
    return time() - max(0, setting_int('late_grace_min')) * 60;
}

function order_unique_amount(int $base, int $accountId): ?int
{
    $taken = [];
    foreach (db_all("SELECT amount FROM orders WHERE account_id = ? AND status IN ('pending','expired') AND expires_at >= ? AND amount BETWEEN ? AND ?", [$accountId, order_open_window_start(), $base, $base + 99]) as $r) {
        $taken[(int) $r['amount']] = true;
    }
    $free = [];
    for ($p = 1; $p <= 99; $p++) {
        if (!isset($taken[$base + $p])) {
            $free[] = $base + $p;
        }
    }
    if (!$free) {
        return null;
    }
    return $free[random_int(0, count($free) - 1)];
}

function order_get(int $id): ?array
{
    return db_one('SELECT * FROM orders WHERE id = ?', [$id]);
}

/** t.me link that opens the bot on this QR (anyone can open it and pay). */
function order_share_link(array $o): string
{
    $bot = trim((string) setting('bot_username'));
    return $bot === '' ? '' : 'https://t.me/' . $bot . '?start=qr_' . $o['token'];
}

function order_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
        return null;
    }
    return db_one('SELECT * FROM orders WHERE token = ?', [$token]);
}

function orders_expire(): int
{
    return db_exec("UPDATE orders SET status = 'expired' WHERE status = 'pending' AND expires_at < ?", [time()]);
}

function match_label(string $m): string
{
    $map = ['utr' => 'UTR', 'auto' => 'Automatic (amount)', 'auto+payer' => 'Automatic (amount + payer UPI)', 'payer' => 'Known payer UPI', 'admin' => 'Admin'];
    return $m === '' ? '-' : ($map[$m] ?? $m);
}

function order_status_label(string $s): string
{
    $map = ['pending' => 'Pending', 'paid' => 'Paid', 'expired' => 'Expired', 'cancelled' => 'Cancelled'];
    return $map[$s] ?? ucfirst($s);
}

/* ---------------------------------------------------------- mail parsing */

function sender_allowed(string $from): bool
{
    $dom = email_domain($from);
    foreach (csv_list((string) setting('allowed_senders')) as $a) {
        if (strpos($a, '@') !== false && strpos($a, '@') > 0) {
            if (strtolower($a) === strtolower($from)) {
                return true;
            }
        } elseif (domain_matches($dom, $a)) {
            return true;
        }
    }
    return false;
}

function domain_allowed(string $dom): bool
{
    foreach (csv_list((string) setting('allowed_senders')) as $a) {
        $d = strpos($a, '@') !== false ? email_domain($a) : $a;
        if (domain_matches($dom, $d)) {
            return true;
        }
    }
    return false;
}

/**
 * Checks the topmost Authentication-Results header written by a trusted
 * server (Gmail: mx.google.com). Fake mails fail DKIM/DMARC there.
 * @return array{0:bool,1:string}
 */
function mail_auth_check(array $headers, string $fromDomain): array
{
    $trusted = array_map('strtolower', csv_list((string) setting('trusted_authserv')));
    $chosen = null;
    foreach (mime_header_all($headers, 'authentication-results') as $v) {
        $id = strtolower(trim(preg_split('/[\s;]+/', trim($v))[0] ?? ''));
        if (in_array($id, $trusted, true)) {
            $chosen = $v;
            break;
        }
    }
    if ($chosen === null) {
        return [false, 'No Authentication-Results header from a trusted server (' . implode(', ', $trusted) . ')'];
    }
    if (preg_match_all('/\bdmarc=pass\b[^;]*?header\.from=([A-Za-z0-9.\-]+)/i', $chosen, $m)) {
        foreach ($m[1] as $d) {
            if (domain_allowed($d) && domain_matches($fromDomain, $d)) {
                return [true, 'dmarc=pass ' . strtolower($d)];
            }
        }
    }
    if (preg_match_all('/\bdkim=pass\b[^;]*?header\.(?:d|i)=@?([A-Za-z0-9.\-]+)/i', $chosen, $m)) {
        foreach ($m[1] as $d) {
            if (domain_allowed($d) && domain_allowed($fromDomain)) {
                return [true, 'dkim=pass ' . strtolower($d)];
            }
        }
    }
    return [false, 'DKIM/DMARC did not pass for an allowed sender'];
}

function safe_regex_match(string $re, string $text, &$m): bool
{
    $r = @preg_match($re, $text, $m);
    return $r === 1;
}

function regex_valid(string $re): bool
{
    return @preg_match($re, '') !== false;
}

/** Parse a raw mail. Never stores anything. */
function payment_parse(string $raw): array
{
    $mail = mime_parse($raw);
    $h = $mail['headers'];
    $from = mime_address(mime_header($h, 'from'));
    $dateHdr = mime_header($h, 'date');
    $date = $dateHdr !== '' ? strtotime($dateHdr) : false;
    $text = mime_body_text($mail);
    $p = [
        'from' => $from,
        'subject' => mb_substr_safe(mime_decode_words(mime_header($h, 'subject')), 0, 200),
        'message_id' => trim(mime_header($h, 'message-id')),
        'date' => $date ?: time(),
        'utr' => null,
        'amount' => null,
        'payer' => null,
        'txn_id' => null,
        'status' => 'rejected',
        'reason' => '',
        'auth' => '',
        'text' => mb_substr_safe($text, 0, 600),
    ];

    if ($from === '' || !sender_allowed($from)) {
        $p['reason'] = 'Sender ' . ($from ?: 'unknown') . ' is not in the allowed senders list';
        return $p;
    }
    if (setting('require_auth') === '1') {
        list($ok, $detail) = mail_auth_check($h, email_domain($from));
        $p['auth'] = $detail;
        if (!$ok) {
            $p['reason'] = 'Security check failed: ' . $detail;
            return $p;
        }
    } else {
        $p['auth'] = 'not checked';
    }
    $m = [];
    $must = trim((string) setting('regex_must'));
    if ($must !== '' && !safe_regex_match($must, $text, $m)) {
        $p['reason'] = 'Not a "money received" mail';
        return $p;
    }
    if (safe_regex_match((string) setting('regex_amount'), $text, $m) && isset($m[1])) {
        $p['amount'] = parse_amount($m[1]);
    }
    if (safe_regex_match((string) setting('regex_utr'), $text, $m) && isset($m[1])) {
        $p['utr'] = $m[1];
    }
    if (safe_regex_match((string) setting('regex_payer'), $text, $m) && isset($m[1])) {
        $p['payer'] = rtrim($m[1], '.');
    }
    if (safe_regex_match((string) setting('regex_txn'), $text, $m) && isset($m[1])) {
        $p['txn_id'] = $m[1];
    }
    if ($p['amount'] === null || $p['amount'] <= 0) {
        $p['reason'] = 'Amount not found in mail';
        return $p;
    }
    if ($p['utr'] === null) {
        $p['reason'] = 'UTR not found in mail';
        return $p;
    }
    $p['status'] = 'ok';
    return $p;
}

/**
 * Store a payment mail (from IMAP, pipe or admin test).
 * @return array row + 'new' flag
 */
function payment_ingest(string $raw, string $source, ?int $accountId = null): array
{
    $p = payment_parse($raw);
    if ($accountId === null) {
        $accountId = account_for_headers(mime_parse($raw)['headers']);
    }
    $key = $p['message_id'] !== '' ? 'mid:' . sha1(strtolower($p['message_id'])) : 'raw:' . sha1($raw);

    $row = db_tx(function () use ($p, $key, $source, $accountId) {
        $ex = db_one('SELECT * FROM mail_txns WHERE msg_key = ?', [$key]);
        if ($ex && in_array($ex['status'], ['ok', 'duplicate'], true)) {
            $ex['new'] = false;
            return $ex;
        }
        $status = $p['status'];
        $reason = $p['reason'];
        if ($status === 'ok') {
            $dup = db_one("SELECT id FROM mail_txns WHERE utr = ? AND status = 'ok'", [$p['utr']]);
            if ($dup) {
                $status = 'duplicate';
                $reason = 'Same UTR already recorded (mail #' . $dup['id'] . ')';
            }
        }
        $vals = [$source, $p['from'], $p['subject'], $p['date'], $p['utr'], $p['amount'], $p['payer'], $p['txn_id'], $status, $reason !== '' ? $reason : $p['auth'], $accountId];
        if ($ex) {
            db_exec('UPDATE mail_txns SET source=?, from_addr=?, subject=?, mail_date=?, utr=?, amount=?, payer=?, txn_id=?, status=?, reason=?, account_id=? WHERE id = ?', array_merge($vals, [$ex['id']]));
            $id = (int) $ex['id'];
        } else {
            db_exec('INSERT INTO mail_txns (source, from_addr, subject, mail_date, utr, amount, payer, txn_id, status, reason, account_id, msg_key, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$key, time()]));
            $id = (int) db()->lastInsertId();
        }
        $r = db_one('SELECT * FROM mail_txns WHERE id = ?', [$id]);
        $r['new'] = true;
        return $r;
    });

    if ($row['status'] === 'ok' && !empty($row['new'])) {
        app_log('info', 'Payment mail: ' . money((int) $row['amount']) . ' from ' . ($row['payer'] ?: '?') . ' UTR ' . $row['utr'] . ' via ' . $source);
        // A user may have sent this UTR before the mail arrived: confirm it now
        $o = db_one("SELECT id FROM orders WHERE pending_utr = ? AND status IN ('pending','expired') ORDER BY id DESC LIMIT 1", [$row['utr']]);
        if ($o) {
            $res = payment_claim((int) $o['id'], (string) $row['utr'], 'auto');
            if ($res['code'] !== 'ok') {
                $ord = order_get((int) $o['id']);
                if ($ord && $ord['chat_id']) {
                    tg_send((int) $ord['chat_id'], bot_claim_message($res, $ord));
                }
            }
        }
        // No UTR from anyone yet: try to find the QR by its unique amount
        $fresh = db_one('SELECT * FROM mail_txns WHERE id = ?', [$row['id']]);
        if ($fresh && $fresh['order_id'] === null) {
            $am = payment_auto_match($fresh);
            $row['auto'] = $am['code'];
        }
    } elseif ($row['status'] === 'rejected' && !empty($row['new'])) {
        app_log('warn', 'Mail rejected (' . $source . '): ' . $row['reason']);
    }
    return $row;
}

/* -------------------------------------------------------------- claiming */

/**
 * Try to mark an order paid with a UTR. Codes:
 * ok, already_paid, used, not_found, amount_mismatch, too_early, too_late, cancelled, bad_order
 */
function payment_claim(int $orderId, string $utr, string $by = 'user'): array
{
    $res = db_tx(function () use ($orderId, $utr, $by) {
        $o = order_get($orderId);
        if (!$o) {
            return ['code' => 'bad_order'];
        }
        if ($o['status'] === 'paid') {
            return ['code' => $o['utr'] === $utr ? 'ok_again' : 'already_paid', 'order' => $o];
        }
        if ($o['status'] === 'cancelled') {
            return ['code' => 'cancelled', 'order' => $o];
        }
        $other = db_one('SELECT id FROM orders WHERE utr = ? AND id != ?', [$utr, $orderId]);
        if ($other) {
            return ['code' => 'used', 'order' => $o];
        }
        $mail = db_one("SELECT * FROM mail_txns WHERE utr = ? AND status = 'ok' ORDER BY id LIMIT 1", [$utr]);
        if (!$mail) {
            db_exec('UPDATE orders SET pending_utr = ? WHERE id = ?', [$utr, $orderId]);
            return ['code' => 'not_found', 'order' => $o];
        }
        if ($mail['order_id'] !== null && (int) $mail['order_id'] !== $orderId) {
            return ['code' => 'used', 'order' => $o];
        }
        $tol = max(0, setting_int('amount_tolerance'));
        $base = (int) ($o['base_amount'] ?: $o['amount']);
        if (abs((int) $mail['amount'] - (int) $o['amount']) > $tol && abs((int) $mail['amount'] - $base) > $tol) {
            db_exec('UPDATE orders SET pending_utr = NULL WHERE id = ?', [$orderId]);
            return ['code' => 'amount_mismatch', 'order' => $o, 'mail' => $mail];
        }
        $skew = max(0, setting_int('time_skew_min')) * 60;
        if ((int) $mail['mail_date'] < (int) $o['created_at'] - $skew) {
            db_exec('UPDATE orders SET pending_utr = NULL WHERE id = ?', [$orderId]);
            return ['code' => 'too_early', 'order' => $o, 'mail' => $mail];
        }
        if ((int) $mail['mail_date'] > (int) $o['expires_at'] + 86400) {
            return ['code' => 'too_late', 'order' => $o, 'mail' => $mail];
        }
        if (!payment_settle($o, $mail, 'utr', $by)) {
            return ['code' => 'already_paid', 'order' => $o];
        }
        return ['code' => 'ok', 'order' => order_get($orderId), 'mail' => $mail];
    });

    if ($res['code'] === 'ok') {
        app_log('info', 'Order #' . $orderId . ' paid ' . money((int) $res['order']['paid_amount']) . ' UTR ' . $utr . ' from ' . ($res['order']['payer_vpa'] ?: '?') . ' (' . $by . ')');
        payment_on_paid($res['order']);
    }
    return $res;
}

/**
 * Mark an order paid from a verified payment mail and credit the wallet.
 * Call inside db_tx(). Credits what was really paid (the mail amount).
 */
function payment_settle(array $o, array $mail, string $method, string $by): bool
{
    $payer = $mail['payer'] !== null && $mail['payer'] !== '' ? strtolower((string) $mail['payer']) : null;
    $n = db_exec(
        "UPDATE orders SET status = 'paid', utr = ?, mail_id = ?, paid_at = ?, paid_by = ?, pending_utr = NULL, paid_amount = ?, payer_vpa = ?, match_method = ? WHERE id = ? AND status IN ('pending','expired')",
        [$mail['utr'], $mail['id'], time(), $by, (int) $mail['amount'], $payer, $method, $o['id']]
    );
    if ($n !== 1) {
        return false;
    }
    if (db_exec('UPDATE mail_txns SET order_id = ?, match_note = ? WHERE id = ? AND order_id IS NULL', [$o['id'], $method, $mail['id']]) !== 1) {
        throw new RuntimeException('payment mail already used');
    }
    order_credit_wallet((int) $o['id']);
    if ($payer !== null) {
        // a friend who paid through a shared link owns this payer UPI ID, not the QR owner
        $who = !empty($o['payer_tg_id']) ? (int) $o['payer_tg_id'] : (int) $o['tg_id'];
        payer_remember($payer, $who);
    }
    return true;
}

function payer_remember(string $vpa, int $tgId): void
{
    $now = time();
    db_exec('INSERT OR IGNORE INTO user_payers (vpa, tg_id, times, first_seen, last_seen) VALUES (?, ?, 0, ?, ?)', [$vpa, $tgId, $now, $now]);
    db_exec('UPDATE user_payers SET times = times + 1, last_seen = ? WHERE vpa = ? AND tg_id = ?', [$now, $vpa, $tgId]);
}

/** tg_id of the only user this payer UPI ID was seen with, or 0. */
function payer_owner(?string $vpa): int
{
    if ($vpa === null || $vpa === '') {
        return 0;
    }
    $rows = db_all('SELECT tg_id FROM user_payers WHERE vpa = ?', [strtolower($vpa)]);
    return count($rows) === 1 ? (int) $rows[0]['tg_id'] : 0;
}

/**
 * Automatic matching for a new verified payment (no UTR from the user):
 * 1. open QR on the same UPI ID with exactly this amount, paid in its time window
 * 2. if two QR match, the one whose user paid from this payer UPI ID before
 * 3. no QR at all, but the payer UPI ID belongs to one known user: credit them (setting)
 * Anything else stays for the admin (and the user's UTR still works).
 * @return array{code:string, order?:array, note:string}
 */
function payment_auto_match(array $mail): array
{
    if (setting('auto_match') !== '1' || $mail['status'] !== 'ok' || $mail['order_id'] !== null) {
        return ['code' => 'off', 'note' => ''];
    }
    $skew = max(0, setting_int('time_skew_min')) * 60;
    $grace = max(0, setting_int('late_grace_min')) * 60;
    $t = (int) $mail['mail_date'];
    $args = [(int) $mail['amount'], $t + $skew, $t - $grace];
    $accSql = '';
    if ($mail['account_id'] !== null) {
        $accSql = ' AND account_id = ?';
        $args[] = (int) $mail['account_id'];
    }
    $cands = db_all("SELECT * FROM orders WHERE amount = ? AND status IN ('pending','expired') AND created_at <= ? AND expires_at >= ?" . $accSql . ' ORDER BY id', $args);
    $payer = $mail['payer'] ? strtolower((string) $mail['payer']) : '';
    // Exact-amount QR (UTR mode) are only matched without a UTR when the payer
    // UPI ID is already known to belong to that QR's user.
    $knownOwner = payer_owner($payer);
    $cands = array_values(array_filter($cands, function ($o) use ($knownOwner) {
        return $o['mode'] !== 'utr' || ($knownOwner > 0 && (int) $o['tg_id'] === $knownOwner);
    }));
    $pick = null;
    $how = 'auto';
    if (count($cands) === 1) {
        $pick = $cands[0];
        if ($pick['mode'] === 'utr') {
            $how = 'auto+payer'; // exact-amount QR: only matched because the payer is known
        }
    } elseif (count($cands) > 1 && $payer !== '') {
        $owner = payer_owner($payer);
        $byPayer = array_values(array_filter($cands, function ($o) use ($owner) {
            return $owner > 0 && (int) $o['tg_id'] === $owner;
        }));
        if (count($byPayer) === 1) {
            $pick = $byPayer[0];
            $how = 'auto+payer';
        }
    }
    if ($pick) {
        $ok = db_tx(function () use ($pick, $mail, $how) {
            $fresh = db_one('SELECT * FROM mail_txns WHERE id = ?', [$mail['id']]);
            $o = order_get((int) $pick['id']);
            if (!$fresh || $fresh['order_id'] !== null || !$o || !in_array($o['status'], ['pending', 'expired'], true)) {
                return false;
            }
            return payment_settle($o, $fresh, $how, 'auto');
        });
        if ($ok) {
            $o = order_get((int) $pick['id']);
            app_log('info', 'Auto-matched ' . money((int) $mail['amount']) . ' from ' . ($payer ?: '?') . ' to QR #' . $o['id'] . ' (' . $how . ')');
            payment_on_paid($o);
            return ['code' => 'ok', 'order' => $o, 'note' => $how];
        }
        return ['code' => 'race', 'note' => ''];
    }
    if (count($cands) > 1) {
        db_exec('UPDATE mail_txns SET match_note = ? WHERE id = ?', ['clash: ' . count($cands) . ' QR with this amount', $mail['id']]);
        app_log('warn', 'Payment ' . money((int) $mail['amount']) . ' matches ' . count($cands) . ' QR codes; waiting for UTR or admin');
        bot_admin_alert("\u{26A0}\u{FE0F} <b>Payment needs a check</b>\n" . money((int) $mail['amount']) . ' from <code>' . h($payer ?: '?') . "</code>\nIt matches " . count($cands) . " open QR codes. The user can send the UTR, or assign it in Admin &gt; Mails.");
        return ['code' => 'clash', 'note' => 'clash'];
    }
    // no QR matched
    $owner = payer_owner($payer);
    if ($owner > 0 && setting('auto_credit_known_payer') === '1') {
        $u = db_one('SELECT * FROM users WHERE tg_id = ?', [$owner]);
        if ($u && (int) $u['blocked'] === 0) {
            $r = payment_assign_mail((int) $mail['id'], $owner, 'auto', 'payer');
            if ($r['ok']) {
                return ['code' => 'ok', 'order' => $r['order'], 'note' => 'payer'];
            }
        }
    }
    db_exec('UPDATE mail_txns SET match_note = ? WHERE id = ?', ['no matching QR', $mail['id']]);
    bot_admin_alert("\u{2753} <b>Unmatched payment</b>\n" . money((int) $mail['amount']) . ' from <code>' . h($payer ?: '?') . "</code>\nUTR <code>" . h((string) $mail['utr']) . "</code>\nNo open QR has this amount. Assign it to a user in Admin &gt; Mails if you know who paid.");
    return ['code' => 'none', 'note' => 'none'];
}

/**
 * Give a verified payment that has no QR to a user (admin, or a known payer):
 * creates a paid order for it and credits the wallet.
 */
function payment_assign_mail(int $mailId, int $tgId, string $by, string $method = 'admin'): array
{
    $res = db_tx(function () use ($mailId, $tgId, $by, $method) {
        $m = db_one('SELECT * FROM mail_txns WHERE id = ?', [$mailId]);
        if (!$m || $m['status'] !== 'ok') {
            return ['ok' => false, 'message' => 'Payment not found or not valid'];
        }
        if ($m['order_id'] !== null) {
            return ['ok' => false, 'message' => 'This payment is already used'];
        }
        if (!db_one('SELECT tg_id FROM users WHERE tg_id = ?', [$tgId])) {
            return ['ok' => false, 'message' => 'User not found. They must /start the bot first.'];
        }
        if (db_one('SELECT id FROM orders WHERE utr = ?', [$m['utr']])) {
            return ['ok' => false, 'message' => 'This UTR is already used by an order'];
        }
        $now = time();
        db_exec(
            'INSERT INTO orders (token, tg_id, chat_id, amount, base_amount, status, created_at, expires_at, account_id, mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [rand_token(12), $tgId, $tgId, (int) $m['amount'], (int) $m['amount'], 'pending', (int) $m['mail_date'], (int) $m['mail_date'], $m['account_id'], 'none']
        );
        $o = order_get((int) db()->lastInsertId());
        payment_settle($o, $m, $method, $by);
        return ['ok' => true, 'message' => money((int) $m['amount']) . ' added to user ' . $tgId, 'order' => order_get((int) $o['id'])];
    });
    if ($res['ok']) {
        app_log($by === 'auto' ? 'info' : 'audit', ($by === 'auto' ? 'Known payer' : $by) . ': payment ' . money((int) $res['order']['paid_amount']) . ' from ' . ($res['order']['payer_vpa'] ?: '?') . ' given to user ' . $tgId . ' (QR #' . $res['order']['id'] . ')');
        payment_on_paid($res['order']);
    }
    return $res;
}

/** Admin marks an order paid by hand (e.g. after checking the bank app). */
function payment_mark_paid_manual(int $orderId, string $utr): array
{
    $utr = trim($utr);
    if ($utr !== '' && !preg_match('/^\d{12}$/', $utr)) {
        return ['ok' => false, 'message' => 'UTR must be 12 digits'];
    }
    if ($utr !== '') {
        $r = payment_claim($orderId, $utr, 'admin');
        if ($r['code'] === 'ok') {
            return ['ok' => true, 'message' => 'Order matched with the payment mail and marked paid'];
        }
        $why = [
            'used' => 'This UTR is already used by another order',
            'already_paid' => 'Order is already paid',
            'cancelled' => 'Order is cancelled',
            'bad_order' => 'Order not found',
            'amount_mismatch' => 'The payment mail for this UTR is for ' . (isset($r['mail']['amount']) ? money((int) $r['mail']['amount']) : 'another amount') . ', not this order\'s amount',
            'too_early' => 'The payment mail for this UTR is older than the order',
            'too_late' => 'The payment mail for this UTR came long after the order expired',
        ];
        if (isset($why[$r['code']])) {
            return ['ok' => false, 'message' => 'Not marked paid: ' . $why[$r['code']] . '. Leave UTR empty to force it.'];
        }
        if (db_one('SELECT id FROM orders WHERE utr = ? AND id != ?', [$utr, $orderId])) {
            return ['ok' => false, 'message' => 'This UTR is already used by another order'];
        }
    }
    $n = db_tx(function () use ($utr, $orderId) {
        $n = db_exec(
            "UPDATE orders SET status = 'paid', utr = ?, paid_at = ?, paid_by = 'admin', pending_utr = NULL, paid_amount = amount, match_method = 'admin' WHERE id = ? AND status IN ('pending','expired')",
            [$utr !== '' ? $utr : null, time(), $orderId]
        );
        if ($n === 1) {
            order_credit_wallet($orderId);
        }
        return $n;
    });
    if ($n !== 1) {
        return ['ok' => false, 'message' => 'Order is not pending'];
    }
    app_log('info', 'Order #' . $orderId . ' marked paid by admin');
    payment_on_paid(order_get($orderId));
    return ['ok' => true, 'message' => 'Order marked paid'];
}

function payment_on_paid(array $order): void
{
    try {
        bot_on_paid($order);
    } catch (Throwable $e) {
        app_log('error', 'Notify user failed: ' . $e->getMessage());
    }
    payment_notify_url($order);
}

/** Optional: POST a signed JSON to your own server (gateway callback). */
function payment_notify_url(array $order): void
{
    $u = db_one('SELECT username FROM users WHERE tg_id = ?', [$order['tg_id']]);
    notify_event('payment.success', [
        'order_id' => (int) $order['id'],
        'token' => $order['token'],
        'amount' => number_format((int) ($order['paid_amount'] ?: $order['amount']) / 100, 2, '.', ''),
        'amount_paise' => (int) ($order['paid_amount'] ?: $order['amount']),
        'payer_upi' => $order['payer_vpa'],
        'match' => $order['match_method'],
        'utr' => $order['utr'],
        'tg_id' => (int) $order['tg_id'],
        'username' => $u['username'] ?? null,
        'upi_account_id' => $order['account_id'] !== null ? (int) $order['account_id'] : null,
        'paid_at' => (int) $order['paid_at'],
        'paid_by' => $order['paid_by'],
    ]);
}

function notify_event(string $event, array $data): void
{
    $url = trim((string) setting('notify_url'));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return;
    }
    $body = (string) json_encode(['event' => $event] + $data + ['time' => time()], JSON_UNESCAPED_SLASHES);
    $sig = hash_hmac('sha256', $body, (string) setting('notify_secret'));
    $r = http_request('POST', $url, $body, ['Content-Type: application/json', 'X-Upigram-Signature: ' . $sig, 'X-Upigram-Event: ' . $event], 8);
    if ($r['code'] < 200 || $r['code'] >= 300) {
        app_log('warn', 'Notify URL (' . $event . ') returned HTTP ' . $r['code'] . ' ' . $r['error']);
    }
}
