<?php
require __DIR__ . '/_inc.php';
$me = require_admin();

$test = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $raw = (string) ($_POST['raw'] ?? '');
    if (trim($raw) === '' && ($_POST['act'] ?? '') !== 'assign') {
        flash('Paste the full mail source first', 'err');
        redirect('mails.php#test');
    }
    if (($_POST['act'] ?? '') === 'assign') {
        $r = payment_assign_mail((int) ($_POST['mail_id'] ?? 0), (int) ($_POST['tg_id'] ?? 0), $me['username']);
        flash($r['message'], $r['ok'] ? 'ok' : 'err');
        redirect('mails.php?f=unclaimed');
    }
    if (($_POST['act'] ?? '') === 'save') {
        $row = payment_ingest($raw, 'manual');
        flash('Saved: ' . ($row['status'] === 'ok' ? 'valid payment ' . money((int) $row['amount']) . ' UTR ' . $row['utr'] : $row['status'] . ' - ' . $row['reason']), $row['status'] === 'ok' ? 'ok' : 'err');
        redirect('mails.php');
    }
    $test = payment_parse($raw);
}

$f = (string) ($_GET['f'] ?? '');
$where = '';
if ($f === 'unclaimed') {
    $where = "WHERE status = 'ok' AND order_id IS NULL";
} elseif ($f === 'claimed') {
    $where = "WHERE status = 'ok' AND order_id IS NOT NULL";
} elseif ($f === 'rejected') {
    $where = "WHERE status IN ('rejected','duplicate')";
}
$total = (int) db_val("SELECT COUNT(*) FROM mail_txns $where");
$per = 30;
$pages = max(1, (int) ceil($total / $per));
$page = min($pages, max(1, (int) ($_GET['p'] ?? 1)));
$rows = db_all("SELECT * FROM mail_txns $where ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per));

admin_header('Payments', 'mails');
?>
<p class="muted lead">Every "money received" mail the bot has read. Payments are matched to QR codes by their exact amount, the payer UPI ID, or the user's UTR. Payments in "Not used yet" found no QR: give them to the right user here.</p>
<div class="filters">
  <div class="pills">
    <?php foreach (['' => 'All', 'unclaimed' => 'Not used yet', 'claimed' => 'Used', 'rejected' => 'Rejected'] as $k => $v): ?>
      <a class="pill<?= $f === $k ? ' on' : '' ?>" href="?f=<?= h($k) ?>"><?= h($v) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="btn-row"><button class="btn btn-primary btn-sm" data-action="fetch_mail" data-reload="1"><?= icon('refresh') ?> Check mail now</button>
  <a class="btn btn-ghost btn-sm" href="export.php?type=mails"><?= icon('download') ?> CSV</a></div>
</div>

<?php if (!$rows): ?><div class="card"><p class="empty">No payment mails yet. Set up mail in Settings, then tap Check mail now.</p></div><?php endif; ?>
<div class="cards">
<?php foreach ($rows as $m): ?>
  <details class="card order">
    <summary>
      <div class="row-main"><b><?= $m['amount'] !== null ? money((int) $m['amount']) : '-' ?></b>
        <span class="muted"><?= $m['utr'] ? 'UTR ' . h($m['utr']) : h($m['subject']) ?></span>
        <div class="row-sub">from <?= h($m['payer'] ?: '?') ?></div></div>
      <div class="row-end"><?= $m['status'] === 'ok' ? ($m['order_id'] ? badge('paid') : '<span class="badge b-amber">Not used</span>') : badge($m['status']) ?>
        <div class="row-sub"><?= h(fmt_time($m['mail_date'])) ?></div></div>
    </summary>
    <div class="kv">
      <div><span>From</span><b><?= h($m['from_addr']) ?></b></div>
      <div><span>Subject</span><b><?= h($m['subject']) ?></b></div>
      <div><span>From (payer UPI)</span><b><?= h($m['payer'] ?: '-') ?><?php $own = payer_owner($m['payer']); echo $own ? ' · <a href="user.php?id=' . $own . '">known user ' . $own . '</a>' : ''; ?></b></div>
      <div><span>Transaction ID</span><b><?= h($m['txn_id'] ?: '-') ?></b></div>
      <div><span>Match</span><b><?= h($m['match_note'] ?: '-') ?></b></div>
      <div><span>Order</span><b><?= $m['order_id'] ? '<a href="orders.php?q=' . (int) $m['order_id'] . '">#' . (int) $m['order_id'] . '</a>' : '-' ?></b></div>
      <div><span>Source</span><b><?= h($m['source']) ?> · <?= h(account_label($m['account_id'] ? account_get((int) $m['account_id']) : null)) ?></b></div>
      <div><span><?= $m['status'] === 'ok' ? 'Security' : 'Reason' ?></span><b><?= h($m['reason']) ?></b></div>
    </div>
    <?php if ($m['status'] === 'ok' && $m['order_id'] === null): ?>
      <form method="post" class="inline-form actions">
        <?= csrf_field() ?><input type="hidden" name="act" value="assign"><input type="hidden" name="mail_id" value="<?= (int) $m['id'] ?>">
        <input name="tg_id" placeholder="Telegram ID of the user who paid" inputmode="numeric" required value="<?= payer_owner($m['payer']) ?: '' ?>">
        <button class="btn btn-primary btn-sm" data-confirm="Add <?= h(money((int) $m['amount'])) ?> to this user's balance?">Give to user</button>
      </form>
    <?php endif; ?>
  </details>
<?php endforeach; ?>
</div>
<?= pager($page, $pages, ['f' => $f]) ?>

<section class="card" id="test">
  <h2>Test a mail</h2>
  <p class="muted">In Gmail open one payment mail, tap ⋮ &gt; <b>Show original</b>, copy everything and paste here. You will see exactly what the bot reads.</p>
  <form method="post">
    <?= csrf_field() ?>
    <textarea name="raw" rows="8" placeholder="Paste full mail source (headers + body)"><?= isset($_POST['raw']) ? h((string) $_POST['raw']) : '' ?></textarea>
    <div class="btn-row">
      <button class="btn btn-primary" name="act" value="test">Test only</button>
      <button class="btn btn-ghost" name="act" value="save" data-confirm="Save this mail as a payment record?">Save as payment</button>
    </div>
  </form>
  <?php if ($test): ?>
    <div class="alert <?= $test['status'] === 'ok' ? 'alert-ok' : 'alert-err' ?>">
      <?= $test['status'] === 'ok' ? 'This mail is valid.' : 'Rejected: ' . h($test['reason']) ?>
    </div>
    <div class="kv">
      <div><span>From</span><b><?= h($test['from']) ?></b></div>
      <div><span>Security</span><b><?= h($test['auth']) ?></b></div>
      <div><span>Amount</span><b><?= $test['amount'] !== null ? money((int) $test['amount']) : '-' ?></b></div>
      <div><span>UTR</span><b><?= h($test['utr'] ?? '-') ?></b></div>
      <div><span>From (payer UPI)</span><b><?= h($test['payer'] ?? '-') ?></b></div>
      <div><span>Transaction ID</span><b><?= h($test['txn_id'] ?? '-') ?></b></div>
      <div><span>Mail date</span><b><?= h(fmt_time($test['date'])) ?></b></div>
    </div>
    <details class="raw"><summary>Text the bot read</summary><pre><?= h($test['text']) ?></pre></details>
  <?php endif; ?>
</section>
<?php admin_footer();
