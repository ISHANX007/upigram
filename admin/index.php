<?php
require __DIR__ . '/_inc.php';
$me = require_admin();
orders_expire();

$today = strtotime('today');
$periods = [
    'Today' => $today,
    '7 days' => strtotime('-6 days', $today),
    '30 days' => strtotime('-29 days', $today),
    'All time' => 0,
];
$income = [];
foreach ($periods as $label => $from) {
    $dep = (int) db_val("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status='paid' AND paid_at >= ?", [$from]);
    $paidNet = (int) db_val("SELECT COALESCE(SUM(net),0) FROM withdrawals WHERE status='paid' AND processed_at >= ?", [$from]);
    $fees = (int) db_val("SELECT COALESCE(SUM(fee),0) FROM withdrawals WHERE status='paid' AND processed_at >= ?", [$from]);
    $income[$label] = ['dep' => $dep, 'out' => $paidNet, 'fee' => $fees, 'net' => $dep - $paidNet];
}
$pendN = (int) db_val("SELECT COUNT(*) FROM withdrawals WHERE status='pending'");
$pendNet = (int) db_val("SELECT COALESCE(SUM(net),0) FROM withdrawals WHERE status='pending'");
$liability = (int) db_val('SELECT COALESCE(SUM(balance),0) FROM users');
$users = (int) db_val('SELECT COUNT(*) FROM users');
$newUsers = (int) db_val('SELECT COUNT(*) FROM users WHERE created_at >= ?', [$today]);
$todayN = (int) db_val("SELECT COUNT(*) FROM orders WHERE status='paid' AND paid_at >= ?", [$today]);

$accounts = accounts_all();
$mailOk = (int) db_val('SELECT COUNT(*) FROM upi_accounts WHERE last_ok > 0') > 0 || (int) db_val("SELECT COUNT(*) FROM mail_txns WHERE source='pipe'") > 0;
$checks = [
    ['Bot token saved and tested', setting_has('bot_token') && setting_has('bot_username'), 'settings.php#telegram'],
    ['Webhook connected', setting('webhook_set') === '1', 'settings.php#telegram'],
    ['UPI account added', (int) db_val('SELECT COUNT(*) FROM upi_accounts WHERE enabled = 1') > 0, 'accounts.php?edit=new'],
    ['Mail check working', $mailOk, 'accounts.php'],
];
$allDone = !in_array(false, array_column($checks, 1), true);

$days = [];
for ($i = 6; $i >= 0; $i--) {
    $d0 = strtotime("-$i days", $today);
    $days[] = [
        date('D', $d0),
        (int) db_val("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status='paid' AND paid_at >= ? AND paid_at < ?", [$d0, $d0 + 86400]),
        (int) db_val("SELECT COALESCE(SUM(net),0) FROM withdrawals WHERE status='paid' AND processed_at >= ? AND processed_at < ?", [$d0, $d0 + 86400]),
    ];
}
$maxDay = max(1, max(array_merge(array_column($days, 1), array_column($days, 2))));

$recent = db_all('SELECT o.*, u.username, u.first_name, u.last_name FROM orders o LEFT JOIN users u ON u.tg_id = o.tg_id ORDER BY o.id DESC LIMIT 6');
$errors = db_all("SELECT * FROM logs WHERE level = 'error' AND ts > ? ORDER BY id DESC LIMIT 3", [time() - 86400]);

admin_header('Dashboard', 'index');
?>
<?php if (!$allDone): ?>
<section class="card setup">
  <h2><?= icon('shield') ?> Finish setup</h2>
  <ol class="checklist">
    <?php foreach ($checks as $c): ?>
      <li class="<?= $c[1] ? 'done' : '' ?>"><span class="tick"><?= $c[1] ? icon('check') : '' ?></span>
        <a href="<?= h($c[2]) ?>"><?= h($c[0]) ?></a></li>
    <?php endforeach; ?>
  </ol>
</section>
<?php endif; ?>

<?php $unm = (int) db_val("SELECT COUNT(*) FROM mail_txns WHERE status='ok' AND order_id IS NULL"); if ($unm > 0): ?>
  <a class="card alert-card warn-card" href="mails.php?f=unclaimed"><?= icon('mail') ?><div><b><?= $unm ?> payment<?= $unm > 1 ? 's' : '' ?> without a QR</b><span>Tap to give them to the right user</span></div></a>
<?php endif; ?>
<?php if ($pendN > 0): ?>
  <a class="card alert-card" href="withdrawals.php"><?= icon('rupee') ?><div><b><?= $pendN ?> withdrawal<?= $pendN > 1 ? 's' : '' ?> to pay · <?= money($pendNet) ?></b><span>Tap to open Payouts</span></div></a>
<?php endif; ?>

<section class="stats">
  <div class="stat accent"><span>Added today</span><b><?= money($income['Today']['dep']) ?></b><small><?= $todayN ?> payments</small></div>
  <div class="stat"><span>Fee income today</span><b><?= money($income['Today']['fee']) ?></b><small>30 days <?= money($income['30 days']['fee']) ?></small></div>
  <div class="stat"><span>User balances</span><b><?= money($liability) ?></b><small>money users can withdraw</small></div>
  <div class="stat"><span>Users</span><b><?= $users ?></b><small>+<?= $newUsers ?> today</small></div>
</section>

<section class="card">
  <div class="card-head"><h2>Income</h2><a class="btn btn-ghost btn-sm" href="export.php?type=ledger"><?= icon('download') ?> Wallet CSV</a></div>
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th></th><th>Added</th><th>Paid out</th><th>Fees</th><th>Net</th></tr></thead>
    <tbody>
    <?php foreach ($income as $label => $r): ?>
      <tr><th><?= h($label) ?></th><td><?= money($r['dep']) ?></td><td><?= money($r['out']) ?></td><td class="plus"><?= money($r['fee']) ?></td><td><b><?= money($r['net']) ?></b></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <p class="muted small">Added = money received by UPI. Paid out = what you sent to users. Fees = your <?= h(withdraw_pct_label()) ?> withdrawal cut. Net = added − paid out.</p>
</section>

<section class="card">
  <div class="card-head"><h2>Last 7 days</h2><span class="legend"><i class="lg-in"></i> Added <i class="lg-out"></i> Paid out</span></div>
  <div class="bars">
    <?php foreach ($days as $d): ?>
      <div class="bar"><div class="bar-pair"><div class="bar-fill" data-h="<?= (int) round($d[1] / $maxDay * 100) ?>" title="<?= h(money($d[1])) ?>"></div><div class="bar-fill out" data-h="<?= (int) round($d[2] / $maxDay * 100) ?>" title="<?= h(money($d[2])) ?>"></div></div><span><?= h($d[0]) ?></span></div>
    <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <div class="card-head"><h2>UPI accounts</h2><a class="btn btn-ghost btn-sm" href="accounts.php">Manage</a></div>
  <?php if (!$accounts): ?><p class="empty"><a href="accounts.php?edit=new">Add your first UPI ID</a></p><?php endif; ?>
  <div class="list">
  <?php foreach ($accounts as $a): ?>
    <a class="row" href="accounts.php#acc<?= (int) $a['id'] ?>"><div class="row-main"><b><?= h(account_label($a)) ?></b><div class="row-sub"><?= h($a['upi_id']) ?></div></div>
      <div class="row-end"><?= (int) $a['enabled'] ? (account_healthy($a) ? '<span class="badge b-green">Active</span>' : '<span class="badge b-amber">Mail error</span>') : '<span class="badge b-gray">Off</span>' ?><div class="row-sub">today <?= money(account_today_total((int) $a['id'])) ?></div></div></a>
  <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <div class="card-head"><h2>Recent QR orders</h2><a class="btn btn-ghost btn-sm" href="orders.php">All orders</a></div>
  <?php if (!$recent): ?>
    <p class="empty">No orders yet. Open your bot in Telegram and tap Add Money to test.</p>
  <?php else: ?>
  <div class="list">
    <?php foreach ($recent as $o): ?>
      <a class="row" href="orders.php?q=<?= (int) $o['id'] ?>">
        <div class="row-main"><b><?= money((int) $o['amount']) ?></b> <span class="muted">#<?= (int) $o['id'] ?></span><div class="row-sub"><?= user_label($o, $o['tg_id']) ?></div></div>
        <div class="row-end"><?= badge($o['status']) ?><div class="row-sub"><?= h(fmt_ago($o['created_at'])) ?></div></div>
      </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h2>System</h2><a class="btn btn-ghost btn-sm" href="logs.php">Activity log</a></div>
  <div class="kv">
    <div><span>Bot</span><b><?= setting_has('bot_username') ? '@' . h(setting('bot_username')) : 'Not set' ?></b></div>
    <div><span>Unused payment mails</span><b><?= (int) db_val("SELECT COUNT(*) FROM mail_txns WHERE status='ok' AND order_id IS NULL") ?></b></div>
    <div><span>Version</span><b><?= UPIGRAM_VERSION ?> · PHP <?= h(PHP_VERSION) ?></b></div>
  </div>
  <?php if (setting('data_exposed') === '1'): ?><div class="alert alert-err">Your data folder can be opened from the web. Protect <code>upigram/data</code>.</div><?php endif; ?>
  <?php foreach ($errors as $e): ?><div class="logline err"><?= h(fmt_ago($e['ts'])) ?> · <?= h($e['msg']) ?></div><?php endforeach; ?>
  <div class="btn-row"><button class="btn btn-ghost btn-sm" data-action="fetch_mail"><?= icon('refresh') ?> Check all mail now</button></div>
</section>
<?php admin_footer();
