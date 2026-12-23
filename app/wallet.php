<?php
/**
 * Wallet balance, ledger and withdrawals. Amounts are paise.
 * Every balance change goes through wallet_apply() inside a BEGIN IMMEDIATE
 * transaction, so two requests can never spend the same money twice.
 */

/**
 * Change a user's balance and write a ledger line. Call inside db_tx().
 * Returns the new balance, or null if a debit would make the balance negative.
 */
function wallet_apply(int $tgId, int $delta, string $type, ?string $ref, string $note): ?int
{
    if ($delta < 0) {
        $n = db_exec('UPDATE users SET balance = balance + ? WHERE tg_id = ? AND balance >= ?', [$delta, $tgId, -$delta]);
        if ($n !== 1) {
            return null;
        }
    } else {
        $n = db_exec('UPDATE users SET balance = balance + ? WHERE tg_id = ?', [$delta, $tgId]);
        if ($n !== 1) {
            db_exec('INSERT INTO users (tg_id, balance, created_at, last_seen) VALUES (?, ?, ?, ?)', [$tgId, $delta, time(), time()]);
        }
    }
    $bal = (int) db_val('SELECT balance FROM users WHERE tg_id = ?', [$tgId]);
    db_exec('INSERT INTO ledger (tg_id, type, amount, balance_after, ref, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$tgId, $type, $delta, $bal, $ref, mb_substr_safe($note, 0, 200), time()]);
    return $bal;
}

/** Credit a paid order to the wallet once. Call inside db_tx(). */
function order_credit_wallet(int $orderId): void
{
    $o = order_get($orderId);
    if (!$o || $o['status'] !== 'paid' || (int) $o['credited'] === 1) {
        return;
    }
    if (db_val("SELECT id FROM ledger WHERE type = 'deposit' AND ref = ?", ['order:' . $orderId])) {
        db_exec('UPDATE orders SET credited = 1 WHERE id = ?', [$orderId]);
        return;
    }
    $amt = (int) ($o['paid_amount'] ?: $o['amount']);
    $note = 'Added money (QR #' . $orderId . ')' . (!empty($o['payer_vpa']) ? ' from ' . $o['payer_vpa'] : '');
    wallet_apply((int) $o['tg_id'], $amt, 'deposit', 'order:' . $orderId, $note);
    db_exec('UPDATE users SET total_in = total_in + ? WHERE tg_id = ?', [$amt, $o['tg_id']]);
    db_exec('UPDATE orders SET credited = 1 WHERE id = ?', [$orderId]);
}

function wallet_balance(int $tgId): int
{
    return (int) db_val('SELECT balance FROM users WHERE tg_id = ?', [$tgId]);
}

/* ---------------------------------------------------------- withdrawals */

function withdraw_fee(int $amount): int
{
    $pct = (float) setting('withdraw_fee_percent');
    $pct = max(0.0, min(100.0, $pct));
    return (int) round($amount * $pct / 100);
}

function withdraw_pct_label(): string
{
    $p = (float) setting('withdraw_fee_percent');
    return rtrim(rtrim(number_format($p, 2, '.', ''), '0'), '.') . '%';
}

function upi_id_valid(string $upi): bool
{
    return (bool) preg_match('/^[A-Za-z0-9.\-_]{2,64}@[A-Za-z][A-Za-z0-9.\-]{1,32}$/', $upi);
}

/**
 * Checks done before showing the confirm screen and again inside the transaction.
 * @return string '' if allowed, else a message for the user
 */
function withdraw_block_reason(array $user, int $amount): string
{
    if (setting('withdraw_enabled') !== '1') {
        return 'Withdrawals are paused right now. Please try later.';
    }
    $min = setting_int('withdraw_min');
    $max = setting_int('withdraw_max');
    if ($amount < $min) {
        return 'Minimum withdrawal is ' . money($min) . '.';
    }
    if ($max > 0 && $amount > $max) {
        return 'Maximum withdrawal is ' . money($max) . ' at a time.';
    }
    if ($amount > (int) $user['balance']) {
        return 'Your balance is ' . money((int) $user['balance']) . '. You cannot withdraw more than that.';
    }
    $pending = (int) db_val("SELECT COUNT(*) FROM withdrawals WHERE tg_id = ? AND status = 'pending'", [$user['tg_id']]);
    if ($pending >= max(1, setting_int('withdraw_max_pending'))) {
        return 'You already have a withdrawal in process. Please wait until it is paid.';
    }
    $cool = setting_int('withdraw_cooldown_hours');
    if ($cool > 0) {
        $last = (int) db_val('SELECT MAX(created_at) FROM withdrawals WHERE tg_id = ? AND status != ?', [$user['tg_id'], 'rejected']);
        if ($last > 0 && time() - $last < $cool * 3600) {
            return 'You can make one withdrawal every ' . $cool . ' hours. Next one after ' . date('d M, h:i A', $last + $cool * 3600) . '.';
        }
    }
    if (empty($user['payout_upi']) || !upi_id_valid((string) $user['payout_upi'])) {
        return 'Please add your UPI ID first.';
    }
    return '';
}

/**
 * Create a withdrawal: the amount leaves the balance at once (held),
 * the admin pays the net amount by hand.
 * @return array{ok:bool, message:string, withdrawal?:array}
 */
function withdraw_request(int $tgId, int $amount): array
{
    $res = db_tx(function () use ($tgId, $amount) {
        $u = db_one('SELECT * FROM users WHERE tg_id = ?', [$tgId]);
        if (!$u) {
            return ['ok' => false, 'message' => 'User not found.'];
        }
        if ((int) $u['blocked'] === 1) {
            return ['ok' => false, 'message' => 'Your account is blocked.'];
        }
        $why = withdraw_block_reason($u, $amount);
        if ($why !== '') {
            return ['ok' => false, 'message' => $why];
        }
        $fee = withdraw_fee($amount);
        $net = $amount - $fee;
        if ($net <= 0) {
            return ['ok' => false, 'message' => 'Amount is too small after the fee.'];
        }
        db_exec('INSERT INTO withdrawals (tg_id, amount, fee, net, upi_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$tgId, $amount, $fee, $net, $u['payout_upi'], 'pending', time()]);
        $wid = (int) db()->lastInsertId();
        $bal = wallet_apply($tgId, -$amount, 'withdraw', 'wd:' . $wid, 'Withdrawal #' . $wid . ' to ' . $u['payout_upi']);
        if ($bal === null) {
            throw new RuntimeException('balance changed');
        }
        return ['ok' => true, 'message' => 'ok', 'withdrawal' => db_one('SELECT * FROM withdrawals WHERE id = ?', [$wid])];
    });
    if ($res['ok']) {
        $w = $res['withdrawal'];
        app_log('info', 'Withdrawal #' . $w['id'] . ' requested: ' . money((int) $w['amount']) . ' (pay ' . money((int) $w['net']) . ' to ' . $w['upi_id'] . ') by ' . $tgId);
        notify_event('withdrawal.requested', withdraw_public($w));
    }
    return $res;
}

function withdraw_public(array $w): array
{
    return [
        'withdrawal_id' => (int) $w['id'],
        'tg_id' => (int) $w['tg_id'],
        'amount' => money_plain((int) $w['amount']),
        'fee' => money_plain((int) $w['fee']),
        'net' => money_plain((int) $w['net']),
        'upi_id' => $w['upi_id'],
        'status' => $w['status'],
        'payout_ref' => $w['payout_ref'],
    ];
}

function withdraw_get(int $id): ?array
{
    return db_one('SELECT * FROM withdrawals WHERE id = ?', [$id]);
}

/** Admin paid the user by hand. */
function withdraw_mark_paid(int $id, string $ref, string $admin): array
{
    $ref = trim($ref);
    if ($ref !== '' && !preg_match('/^[A-Za-z0-9\-]{6,40}$/', $ref)) {
        return ['ok' => false, 'message' => 'Payout UTR / reference looks wrong'];
    }
    $n = db_tx(function () use ($id, $ref, $admin) {
        $n = db_exec("UPDATE withdrawals SET status = 'paid', processed_at = ?, payout_ref = ?, admin_user = ? WHERE id = ? AND status = 'pending'", [time(), $ref !== '' ? $ref : null, $admin, $id]);
        if ($n === 1) {
            $w = withdraw_get($id);
            db_exec('UPDATE users SET total_out = total_out + ? WHERE tg_id = ?', [(int) $w['net'], $w['tg_id']]);
        }
        return $n;
    });
    if ($n !== 1) {
        return ['ok' => false, 'message' => 'This withdrawal is not pending any more'];
    }
    $w = withdraw_get($id);
    app_log('audit', $admin . ' marked withdrawal #' . $id . ' paid ' . money((int) $w['net']) . ($ref !== '' ? ' ref ' . $ref : ''));
    bot_on_withdraw_update($w);
    notify_event('withdrawal.paid', withdraw_public($w));
    return ['ok' => true, 'message' => 'Withdrawal #' . $id . ' marked paid. The user got a message.'];
}

/** Admin rejected: the full amount goes back to the balance. */
function withdraw_reject(int $id, string $reason, string $admin): array
{
    $reason = mb_substr_safe(trim($reason), 0, 200);
    $ok = db_tx(function () use ($id, $reason, $admin) {
        $n = db_exec("UPDATE withdrawals SET status = 'rejected', processed_at = ?, admin_note = ?, admin_user = ? WHERE id = ? AND status = 'pending'", [time(), $reason, $admin, $id]);
        if ($n !== 1) {
            return false;
        }
        $w = withdraw_get($id);
        wallet_apply((int) $w['tg_id'], (int) $w['amount'], 'refund', 'wd:' . $id, 'Withdrawal #' . $id . ' returned' . ($reason !== '' ? ': ' . $reason : ''));
        return true;
    });
    if (!$ok) {
        return ['ok' => false, 'message' => 'This withdrawal is not pending any more'];
    }
    $w = withdraw_get($id);
    app_log('audit', $admin . ' rejected withdrawal #' . $id . ' (' . $reason . '), amount returned to balance');
    bot_on_withdraw_update($w);
    notify_event('withdrawal.rejected', withdraw_public($w));
    return ['ok' => true, 'message' => 'Withdrawal #' . $id . ' rejected and ' . money((int) $w['amount']) . ' returned to the user.'];
}

/** Admin adds or removes balance by hand. */
function wallet_admin_adjust(int $tgId, int $delta, string $note, string $admin): array
{
    if ($delta === 0) {
        return ['ok' => false, 'message' => 'Amount is zero'];
    }
    $bal = db_tx(function () use ($tgId, $delta, $note, $admin) {
        if (!db_one('SELECT tg_id FROM users WHERE tg_id = ?', [$tgId])) {
            return null;
        }
        return wallet_apply($tgId, $delta, $delta > 0 ? 'admin_credit' : 'admin_debit', null, ($note !== '' ? $note : 'Adjusted by admin') . ' [' . $admin . ']');
    });
    if ($bal === null) {
        return ['ok' => false, 'message' => 'Not enough balance, or user not found'];
    }
    app_log('audit', $admin . ' ' . ($delta > 0 ? 'added ' : 'removed ') . money(abs($delta)) . ' for user ' . $tgId . ($note !== '' ? ' (' . $note . ')' : ''));
    return ['ok' => true, 'message' => 'Done. New balance ' . money($bal)];
}

function ledger_type_label(string $t): string
{
    $m = [
        'deposit' => 'Added money',
        'withdraw' => 'Withdrawal',
        'refund' => 'Withdrawal returned',
        'admin_credit' => 'Bonus / credit',
        'admin_debit' => 'Deducted',
    ];
    return $m[$t] ?? ucfirst($t);
}
