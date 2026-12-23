<?php
require __DIR__ . '/_inc.php';
$me = require_admin();
$id = (int) ($_GET['id'] ?? 0);
$u = db_one('SELECT * FROM users WHERE tg_id = ?', [$id]);
if (!$u) {
    flash('User not found', 'err');
    redirect('users.php');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'adjust') {
        $amt = parse_amount((string) ($_POST['amount'] ?? ''));
        if ($amt === null || $amt <= 0) {
            flash('Enter an amount in rupees', 'err');
        } else {
            $delta = ($_POST['dir'] ?? '') === 'minus' ? -$amt : $amt;
            $r = wallet_admin_adjust($id, $delta, trim((string) ($_POST['note'] ?? '')), $me['username']);
            flash($r['message'], $r['ok'] ? 'ok' : 'err');
            if ($r['ok'] && !empty($_POST['tell']) && setting_has('bot_token')) {
                $note = trim((string) ($_POST['note'] ?? ''));
                bot_send($id, ($delta > 0 ? "\u{1F381} <b>" . money($amt) . "</b> added to your wallet" : "\u{2796} <b>" . money($amt) . "</b> deducted from your wallet") . ($note !== '' ? "\n" . h($note) : '') . "\n\u{1F45B} Balance: <b>" . money(wallet_balance($id)) . '</b>');
            }
        }
    } elseif ($act === 'block' || $act === 'unblock') {
        $reason = mb_substr_safe(trim((string) ($_POST['reason'] ?? '')), 0, 200);
        db_exec('UPDATE users SET blocked = ?, ban_reason = ? WHERE tg_id = ?', [$act === 'block' ? 1 : 0, $act === 'block' ? $reason : null, $id]);
        app_log('audit', $me['username'] . ($act === 'block' ? ' blocked' : ' unblocked') . ' user ' . $id . ($reason !== '' ? ' (' . $reason . ')' : ''));
        flash($act === 'block' ? 'User blocked' : 'User unblocked');
    } elseif ($act === 'unmute') {
        db_exec('UPDATE users SET mute_until = 0, msg_count = 0, utr_tries = 0, qr_count = 0 WHERE tg_id = ?', [$id]);
        app_log('audit', $me['username'] . ' reset limits for user ' . $id);
        flash('Limits reset');
    } elseif ($act === 'payout_upi') {
        $upi = strtolower(trim((string) ($_POST['upi'] ?? '')));
        if ($upi !== '' && !upi_id_valid($upi)) {
            flash('UPI ID looks wrong', 'err');
        } else {
            db_exec('UPDATE users SET payout_upi = ? WHERE tg_id = ?', [$upi !== '' ? $upi : null, $id]);
            app_log('audit', $me['username'] . ' set payout UPI of user ' . $id . ' to ' . ($upi ?: 'none'));
            flash('Payout UPI saved');
        }
    }
    redirect('user.php?id=' . $id);
}

$ledger = db_all('SELECT * FROM ledger WHERE tg_id = ? ORDER BY id DESC LIMIT 50', [$id]);
$wds = db_all('SELECT * FROM withdrawals WHERE tg_id = ? ORDER BY id DESC LIMIT 20', [$id]);
$orders = db_all('SELECT * FROM orders WHERE tg_id = ? ORDER BY id DESC LIMIT 20', [$id]);
$payers = db_all('SELECT * FROM user_payers WHERE tg_id = ? ORDER BY last_seen DESC', [$id]);
$sumLedger = (int) db_val('SELECT COALESCE(SUM(amount),0) FROM ledger WHERE tg_id = ?', [$id]);

admin_header('User', 'users');
?>
<section class="card">
  <div class="card-head">
    <div class="row-main"><h2><?= user_label($u, $id) ?></h2><div class="row-sub">Telegram ID <?= $id ?> · joined <?= h(fmt_time($u['created_at'])) ?> · seen <?= h(fmt_ago($u['last_seen'])) ?></div></div>
    <div class="row-end"><?= (int) $u['blocked'] ? '<span class="badge b-red">Blocked</span>' : '<span class="badge b-green">Active</span>' ?></div>
  </div>
  <div class="stats">
    <div class="stat accent"><span>Balance</span><b><?= money((int) $u['balance']) ?></b></div>
    <div class="stat"><span>Total added</span><b><?= money((int) $u['total_in']) ?></b></div>
    <div class="stat"><span>Withdrawn</span><b><?= money((int) $u['total_out']) ?></b></div>
    <div class="stat"><span>Payout UPI</span><b class="small-b"><?= h($u['payout_upi'] ?: '-') ?></b></div>
  </div>
  <?php if ($sumLedger !== (int) $u['balance']): ?><div class="alert alert-err">Ledger total <?= money($sumLedger) ?> does not match the balance. Check the activity log.</div><?php endif; ?>
  <?php if ((int) $u['blocked'] && $u['ban_reason']): ?><p class="muted">Block reason: <?= h($u['ban_reason']) ?></p><?php endif; ?>
</section>

<section class="card">
  <h2>Pays from these UPI IDs</h2>
  <?php if (!$payers): ?><p class="empty">No payment matched yet.</p><?php endif; ?>
  <div class="list">
  <?php foreach ($payers as $p): $shared = (int) db_val('SELECT COUNT(*) FROM user_payers WHERE vpa = ?', [$p['vpa']]); ?>
    <div class="row"><div class="row-main"><code><?= h($p['vpa']) ?></code><?= $shared > 1 ? ' <span class="badge b-amber">also used by ' . ($shared - 1) . ' other user(s)</span>' : '' ?></div>
      <div class="row-end"><span class="muted small"><?= (int) $p['times'] ?>× · last <?= h(fmt_ago($p['last_seen'])) ?></span></div></div>
  <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <h2>Change balance</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="act" value="adjust">
    <div class="grid2">
      <label>Amount ₹<input name="amount" inputmode="decimal" required></label>
      <label>Type<select name="dir"><option value="plus">Add (bonus / fix)</option><option value="minus">Deduct</option></select></label>
    </div>
    <label>Note <small>saved in history</small><input name="note" maxlength="120"></label>
    <label class="switch"><input type="checkbox" name="tell" value="1" checked><span></span> Tell the user in Telegram</label>
    <div class="btn-row"><button class="btn btn-primary" data-confirm="Change this user's balance?">Save</button></div>
  </form>
</section>

<section class="card">
  <h2>Account</h2>
  <form method="post" class="inline-form">
    <?= csrf_field() ?><input type="hidden" name="act" value="payout_upi">
    <input name="upi" value="<?= h((string) $u['payout_upi']) ?>" placeholder="Payout UPI ID">
    <button class="btn btn-ghost btn-sm">Save UPI</button>
  </form>
  <div class="actions">
    <?php if ((int) $u['blocked']): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="unblock"><button class="btn btn-ghost btn-sm">Unblock</button></form>
    <?php else: ?>
      <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="act" value="block">
        <input name="reason" placeholder="Reason (user sees it)" maxlength="200">
        <button class="btn btn-danger btn-sm" data-confirm="Block this user? They cannot add money or withdraw.">Block</button></form>
    <?php endif; ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="unmute"><button class="btn btn-ghost btn-sm">Reset spam limits</button></form>
  </div>
</section>

<section class="card">
  <h2>Wallet history</h2>
  <?php if (!$ledger): ?><p class="empty">No transactions.</p><?php endif; ?>
  <div class="list">
  <?php foreach ($ledger as $l): ?>
    <div class="row"><div class="row-main"><b class="<?= (int) $l['amount'] >= 0 ? 'plus' : 'minus' ?>"><?= (int) $l['amount'] >= 0 ? '+' : '−' ?><?= money(abs((int) $l['amount'])) ?></b> <?= h(ledger_type_label($l['type'])) ?>
      <div class="row-sub"><?= h($l['note']) ?></div></div>
      <div class="row-end"><span class="muted small">bal <?= money((int) $l['balance_after']) ?></span><div class="row-sub"><?= h(fmt_time($l['created_at'])) ?></div></div></div>
  <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <h2>Withdrawals</h2>
  <?php if (!$wds): ?><p class="empty">None.</p><?php endif; ?>
  <div class="list">
  <?php foreach ($wds as $w): ?>
    <a class="row" href="withdrawals.php?status=<?= h($w['status']) ?>"><div class="row-main"><b><?= money((int) $w['net']) ?></b> <span class="muted">#<?= (int) $w['id'] ?> to <?= h($w['upi_id']) ?></span></div>
      <div class="row-end"><?= badge($w['status']) ?><div class="row-sub"><?= h(fmt_time($w['created_at'])) ?></div></div></a>
  <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <h2>QR orders</h2>
  <?php if (!$orders): ?><p class="empty">None.</p><?php endif; ?>
  <div class="list">
  <?php foreach ($orders as $o): ?>
    <a class="row" href="orders.php?q=<?= (int) $o['id'] ?>"><div class="row-main"><b><?= money((int) $o['amount']) ?></b> <span class="muted">#<?= (int) $o['id'] ?></span><div class="row-sub"><?= $o['utr'] ? 'UTR ' . h($o['utr']) : '' ?></div></div>
      <div class="row-end"><?= badge($o['status']) ?><div class="row-sub"><?= h(fmt_time($o['created_at'])) ?></div></div></a>
  <?php endforeach; ?>
  </div>
</section>
<?php admin_footer();
