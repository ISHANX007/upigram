<?php
require __DIR__ . '/_inc.php';
$me = require_admin();

$q = trim((string) ($_GET['q'] ?? ''));
$sort = (string) ($_GET['sort'] ?? '');
$where = '';
$args = [];
if ($q !== '') {
    if (ctype_digit($q)) {
        $where = 'WHERE u.tg_id = ?';
        $args[] = (int) $q;
    } else {
        $where = 'WHERE u.username LIKE ? OR u.first_name LIKE ?';
        $like = '%' . ltrim($q, '@') . '%';
        $args = [$like, $like];
    }
}
$total = (int) db_val("SELECT COUNT(*) FROM users u $where", $args);
$per = 30;
$pages = max(1, (int) ceil($total / $per));
$page = min($pages, max(1, (int) ($_GET['p'] ?? 1)));
$rows = db_all("SELECT u.*,
  (SELECT COUNT(*) FROM orders o WHERE o.tg_id = u.tg_id AND o.status = 'paid') AS paid_n,
  (SELECT COALESCE(SUM(amount),0) FROM orders o WHERE o.tg_id = u.tg_id AND o.status = 'paid') AS paid_sum
  FROM users u $where ORDER BY " . ($sort === 'balance' ? 'u.balance DESC' : 'u.last_seen DESC') . " LIMIT $per OFFSET " . (($page - 1) * $per), $args);

admin_header('Users', 'users');
?>
<form class="filters" method="get"><div class="search">
  <input name="q" value="<?= h($q) ?>" placeholder="Telegram ID or @username">
  <button class="btn btn-primary" type="submit">Search</button></div></form>
<div class="summary"><span><?= $total ?> users · balances <?= money((int) db_val('SELECT COALESCE(SUM(balance),0) FROM users')) ?></span><a class="btn btn-ghost btn-sm" href="export.php?type=users"><?= icon('download') ?> CSV</a></div>
<?php if (!$rows): ?><div class="card"><p class="empty">No users yet.</p></div><?php endif; ?>
<div class="pills"><a class="pill<?= $sort === '' ? ' on' : '' ?>" href="?q=<?= h($q) ?>">Recent</a><a class="pill<?= $sort === 'balance' ? ' on' : '' ?>" href="?sort=balance&amp;q=<?= h($q) ?>">Top balance</a></div>
<div class="cards">
<?php foreach ($rows as $u): ?>
  <a class="card row-card" href="user.php?id=<?= (int) $u['tg_id'] ?>">
    <div class="row-main"><b><?= user_label($u, $u['tg_id']) ?></b>
      <div class="row-sub">ID <?= (int) $u['tg_id'] ?> · seen <?= h(fmt_ago($u['last_seen'])) ?></div>
      <div class="row-sub"><?= (int) $u['paid_n'] ?> deposits · added <?= money((int) $u['total_in']) ?> · withdrawn <?= money((int) $u['total_out']) ?></div></div>
    <div class="row-end"><b><?= money((int) $u['balance']) ?></b><?= (int) $u['blocked'] ? '<span class="badge b-red">Blocked</span>' : '' ?></div>
  </a>
<?php endforeach; ?>
</div>
<?= pager($page, $pages, ['q' => $q, 'sort' => $sort]) ?>
<?php admin_footer();
