<?php
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $id = (int) ($_POST['id'] ?? 0);
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'mark_paid') {
        $r = payment_mark_paid_manual($id, (string) ($_POST['utr'] ?? ''));
        if ($r['ok']) {
            app_log('audit', $me['username'] . ' marked order #' . $id . ' paid');
        }
        flash($r['message'], $r['ok'] ? 'ok' : 'err');
    } elseif ($act === 'cancel') {
        $n = db_exec("UPDATE orders SET status = 'cancelled', pending_utr = NULL WHERE id = ? AND status IN ('pending','expired')", [$id]);
        if ($n) {
            $o = order_get($id);
            if ($o && $o['qr_msg_id'] && setting_has('bot_token')) {
                tg_edit_caption((int) $o['chat_id'], (int) $o['qr_msg_id'], bot_order_caption($o), []);
            }
            app_log('audit', $me['username'] . ' cancelled order #' . $id);
        }
        flash($n ? 'Order cancelled' : 'Only pending orders can be cancelled', $n ? 'ok' : 'err');
    }
    redirect('orders.php?' . http_build_query(array_intersect_key($_GET, ['status' => 1, 'q' => 1, 'p' => 1])));
}

orders_expire();
$status = (string) ($_GET['status'] ?? '');
$q = trim((string) ($_GET['q'] ?? ''));
$where = [];
$args = [];
if (in_array($status, ['pending', 'paid', 'expired', 'cancelled'], true)) {
    $where[] = 'o.status = ?';
    $args[] = $status;
}
if ($q !== '') {
    if (ctype_digit($q)) {
        $where[] = '(o.id = ? OR o.utr = ? OR o.tg_id = ? OR o.pending_utr = ?)';
        array_push($args, (int) $q, $q, (int) $q, $q);
    } elseif (strpos($q, '@') > 0) {
        $where[] = 'o.payer_vpa = ?';
        $args[] = strtolower($q);
    } else {
        $where[] = '(u.username LIKE ? OR u.first_name LIKE ?)';
        $like = '%' . ltrim($q, '@') . '%';
        array_push($args, $like, $like);
    }
}
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$total = (int) db_val("SELECT COUNT(*) FROM orders o LEFT JOIN users u ON u.tg_id = o.tg_id $w", $args);
$per = 25;
$pages = max(1, (int) ceil($total / $per));
$page = min($pages, max(1, (int) ($_GET['p'] ?? 1)));
$rows = db_all("SELECT o.*, u.username, u.first_name, u.last_name FROM orders o LEFT JOIN users u ON u.tg_id = o.tg_id $w ORDER BY o.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
$sum = (int) db_val("SELECT COALESCE(SUM(o.amount),0) FROM orders o LEFT JOIN users u ON u.tg_id = o.tg_id $w" . ($w ? ' AND' : ' WHERE') . " o.status = 'paid'", $args);

admin_header('Orders', 'orders');
?>
<form class="filters" method="get">
  <div class="pills">
    <?php foreach (['' => 'All', 'paid' => 'Paid', 'pending' => 'Pending', 'expired' => 'Expired', 'cancelled' => 'Cancelled'] as $k => $v): ?>
      <a class="pill<?= $status === $k ? ' on' : '' ?>" href="?<?= h(http_build_query(['status' => $k, 'q' => $q])) ?>"><?= h($v) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="search">
    <input type="hidden" name="status" value="<?= h($status) ?>">
    <input name="q" value="<?= h($q) ?>" placeholder="Order #, UTR, Telegram ID, @username or payer UPI" inputmode="search">
    <button class="btn btn-primary" type="submit">Search</button>
  </div>
</form>
<div class="summary"><span><?= $total ?> orders</span><span>Paid in this list: <b><?= money($sum) ?></b></span>
  <a class="btn btn-ghost btn-sm" href="export.php?<?= h(http_build_query(['type' => 'orders', 'status' => $status])) ?>"><?= icon('download') ?> CSV</a></div>

<?php if (!$rows): ?><div class="card"><p class="empty">No orders found.</p></div><?php endif; ?>
<div class="cards">
<?php foreach ($rows as $o): ?>
  <details class="card order">
    <summary>
      <div class="row-main"><b><?= money((int) ($o['paid_amount'] ?: $o['amount'])) ?></b> <span class="muted">#<?= (int) $o['id'] ?></span>
        <div class="row-sub"><?= user_label($o, $o['tg_id']) ?></div></div>
      <div class="row-end"><?= badge($o['status']) ?><div class="row-sub"><?= h(fmt_time($o['created_at'])) ?></div></div>
    </summary>
    <div class="kv">
      <div><span>Telegram ID</span><b><?= (int) $o['tg_id'] ?></b></div>
      <div><span>UTR</span><b><?= $o['utr'] ? '<code>' . h($o['utr']) . '</code>' : ($o['pending_utr'] ? '<code>' . h($o['pending_utr']) . '</code> <span class="muted">(waiting for mail)</span>' : '-') ?></b></div>
      <div><span>Expires</span><b><?= h(fmt_time($o['expires_at'])) ?></b></div>
      <div><span>Paid</span><b><?= $o['paid_at'] ? h(fmt_time($o['paid_at'])) . ' · ' . h($o['paid_by']) : '-' ?></b></div>
      <div><span>UTR tries</span><b><?= (int) $o['attempts'] ?></b></div>
      <div><span>QR amount</span><b><?= money((int) $o['amount']) ?><?= (int) $o['base_amount'] && (int) $o['base_amount'] !== (int) $o['amount'] ? ' <span class="muted">(asked ' . money((int) $o['base_amount']) . ')</span>' : '' ?></b></div>
      <div><span>From (payer UPI)</span><b><?= $o['payer_vpa'] ? '<code>' . h($o['payer_vpa']) . '</code>' : '-' ?></b></div>
      <div><span>Matched by</span><b><?= h(match_label((string) $o['match_method'])) ?></b></div>
      <div><span>Paid to</span><b><?= h(account_label($o['account_id'] ? account_get((int) $o['account_id']) : null)) ?></b></div>
      <div><span>User</span><b><a href="user.php?id=<?= (int) $o['tg_id'] ?>">Open user</a></b></div>
      <div><span>Telegram link</span><b><?php $sl = order_share_link($o); echo $sl !== '' ? '<code id="sl' . (int) $o['id'] . '">' . h($sl) . '</code> <button type="button" class="btn btn-ghost btn-xs" data-copy="sl' . (int) $o['id'] . '">' . icon('copy') . '</button>' : '-'; ?></b></div>
      <div><span>Mode</span><b><?= $o['mode'] === 'utr' ? 'Exact amount + UTR' : ($o['mode'] === 'auto' ? 'Auto (unique paise)' : '-') ?><?= !empty($o['payer_tg_id']) && (int) $o['payer_tg_id'] !== (int) $o['tg_id'] ? ' · paid by <a href="user.php?id=' . (int) $o['payer_tg_id'] . '">' . (int) $o['payer_tg_id'] . '</a> via shared link' : '' ?></b></div>
    </div>
    <?php if (in_array($o['status'], ['pending', 'expired'], true)): ?>
      <div class="actions">
        <form method="post" class="inline-form">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $o['id'] ?>"><input type="hidden" name="act" value="mark_paid">
          <input name="utr" placeholder="UTR (optional)" inputmode="numeric" maxlength="12" pattern="\d{12}" value="<?= h((string) $o['pending_utr']) ?>">
          <button class="btn btn-primary btn-sm" data-confirm="Mark order #<?= (int) $o['id'] ?> as paid? <?= h(money((int) $o['amount'])) ?> is added to the user's balance."><?= icon('check') ?> Mark paid</button>
        </form>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $o['id'] ?>"><input type="hidden" name="act" value="cancel">
          <button class="btn btn-danger btn-sm" data-confirm="Cancel order #<?= (int) $o['id'] ?>?"><?= icon('x') ?> Cancel</button>
        </form>
      </div>
    <?php endif; ?>
  </details>
<?php endforeach; ?>
</div>
<?= pager($page, $pages, ['status' => $status, 'q' => $q]) ?>
<?php admin_footer();
