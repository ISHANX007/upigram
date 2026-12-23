<?php
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $id = (int) ($_POST['id'] ?? 0);
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'paid') {
        $r = withdraw_mark_paid($id, (string) ($_POST['ref'] ?? ''), $me['username']);
    } elseif ($act === 'reject') {
        $r = withdraw_reject($id, (string) ($_POST['reason'] ?? ''), $me['username']);
    } else {
        $r = ['ok' => false, 'message' => 'Unknown action'];
    }
    flash($r['message'], $r['ok'] ? 'ok' : 'err');
    redirect('withdrawals.php?' . http_build_query(array_intersect_key($_GET, ['status' => 1, 'p' => 1])));
}

$status = (string) ($_GET['status'] ?? 'pending');
if (!in_array($status, ['pending', 'paid', 'rejected', 'all'], true)) {
    $status = 'pending';
}
$where = $status === 'all' ? '' : 'WHERE w.status = ?';
$args = $status === 'all' ? [] : [$status];
$total = (int) db_val("SELECT COUNT(*) FROM withdrawals w $where", $args);
$per = 25;
$pages = max(1, (int) ceil($total / $per));
$page = min($pages, max(1, (int) ($_GET['p'] ?? 1)));
$rows = db_all("SELECT w.*, u.username, u.first_name, u.last_name, u.balance, u.blocked FROM withdrawals w LEFT JOIN users u ON u.tg_id = w.tg_id $where ORDER BY " . ($status === 'pending' ? 'w.id ASC' : 'w.id DESC') . " LIMIT $per OFFSET " . (($page - 1) * $per), $args);
$pendSum = (int) db_val("SELECT COALESCE(SUM(net),0) FROM withdrawals WHERE status = 'pending'");
$pendN = (int) db_val("SELECT COUNT(*) FROM withdrawals WHERE status = 'pending'");
$hrs = 24;

admin_header('Withdrawals', 'withdrawals');
?>
<div class="filters">
  <div class="pills">
    <?php foreach (['pending' => 'To pay (' . $pendN . ')', 'paid' => 'Paid', 'rejected' => 'Rejected', 'all' => 'All'] as $k => $v): ?>
      <a class="pill<?= $status === $k ? ' on' : '' ?>" href="?status=<?= h($k) ?>"><?= h($v) ?></a>
    <?php endforeach; ?>
  </div>
  <a class="btn btn-ghost btn-sm" href="export.php?type=withdrawals"><?= icon('download') ?> CSV</a>
</div>
<?php if ($status === 'pending' && $pendN > 0): ?>
  <div class="alert alert-warn">You need to pay <b><?= money($pendSum) ?></b> for <?= $pendN ?> request(s). Users were told they get it within <?= h(setting('payout_time_text')) ?>.</div>
<?php endif; ?>
<p class="muted small">How to pay: tap <b>Pay in UPI app</b> (opens your UPI app with the amount filled), pay, then paste the UTR and tap <b>Mark paid</b>. The user gets a message.</p>

<?php if (!$rows): ?><div class="card"><p class="empty"><?= $status === 'pending' ? 'Nothing to pay right now.' : 'No withdrawals here.' ?></p></div><?php endif; ?>
<div class="cards">
<?php foreach ($rows as $w):
    $age = time() - (int) $w['created_at'];
    $late = $w['status'] === 'pending' && $age > $hrs * 3600;
    $link = upi_link((int) $w['net'], 'Withdrawal ' . $w['id'], (string) $w['upi_id'], trim($w['first_name'] . ' ' . $w['last_name']));
?>
  <div class="card<?= $late ? ' card-late' : '' ?>">
    <div class="card-head">
      <div class="row-main"><b>Pay <?= money((int) $w['net']) ?></b> <span class="muted">#<?= (int) $w['id'] ?></span>
        <div class="row-sub"><a href="user.php?id=<?= (int) $w['tg_id'] ?>"><?= user_label($w, $w['tg_id']) ?></a><?= (int) $w['blocked'] ? ' <span class="badge b-red">Blocked</span>' : '' ?></div></div>
      <div class="row-end"><?= badge($w['status']) ?><div class="row-sub"><?= h(fmt_ago($w['created_at'])) ?></div></div>
    </div>
    <div class="kv">
      <div><span>UPI ID</span><b><code id="wupi<?= (int) $w['id'] ?>"><?= h($w['upi_id']) ?></code> <button type="button" class="btn btn-ghost btn-xs" data-copy="wupi<?= (int) $w['id'] ?>"><?= icon('copy') ?></button></b></div>
      <div><span>Requested</span><b><?= money((int) $w['amount']) ?> − fee <?= money((int) $w['fee']) ?></b></div>
      <div><span>Asked at</span><b><?= h(fmt_time($w['created_at'])) ?><?= $late ? ' <span class="badge b-red">Over ' . $hrs . 'h</span>' : '' ?></b></div>
      <div><span>User balance now</span><b><?= money((int) $w['balance']) ?></b></div>
      <?php if ($w['status'] !== 'pending'): ?>
        <div><span>Done</span><b><?= h(fmt_time($w['processed_at'])) ?> by <?= h($w['admin_user']) ?></b></div>
        <div><span><?= $w['status'] === 'paid' ? 'Payout UTR' : 'Reason' ?></span><b><?= h($w['status'] === 'paid' ? ($w['payout_ref'] ?: '-') : ($w['admin_note'] ?: '-')) ?></b></div>
      <?php endif; ?>
    </div>
    <?php if ($w['status'] === 'pending'): ?>
      <div class="actions">
        <a class="btn btn-primary btn-sm" href="<?= h($link) ?>"><?= icon('rupee') ?> Pay in UPI app</a>
      </div>
      <div class="actions">
        <form method="post" class="inline-form">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $w['id'] ?>"><input type="hidden" name="act" value="paid">
          <input name="ref" placeholder="Payout UTR (optional)" maxlength="40" autocomplete="off">
          <button class="btn btn-primary btn-sm" data-confirm="Mark withdrawal #<?= (int) $w['id'] ?> as paid (<?= h(money((int) $w['net'])) ?> to <?= h($w['upi_id']) ?>)?"><?= icon('check') ?> Mark paid</button>
        </form>
      </div>
      <div class="actions">
        <form method="post" class="inline-form">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $w['id'] ?>"><input type="hidden" name="act" value="reject">
          <input name="reason" placeholder="Reason (user sees it)" maxlength="200">
          <button class="btn btn-danger btn-sm" data-confirm="Reject #<?= (int) $w['id'] ?>? <?= h(money((int) $w['amount'])) ?> goes back to the user's balance."><?= icon('x') ?> Reject</button>
        </form>
      </div>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?= pager($page, $pages, ['status' => $status]) ?>
<?php admin_footer();
