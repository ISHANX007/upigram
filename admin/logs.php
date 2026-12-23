<?php
require __DIR__ . '/_inc.php';
$me = require_admin();
$lvl = (string) ($_GET['level'] ?? '');
$rows = in_array($lvl, ['info', 'warn', 'error', 'audit'], true)
    ? db_all('SELECT * FROM logs WHERE level = ? ORDER BY id DESC LIMIT 200', [$lvl])
    : db_all('SELECT * FROM logs ORDER BY id DESC LIMIT 200');
admin_header('Activity log', 'index');
?>
<div class="filters"><div class="pills">
<?php foreach (['' => 'All', 'audit' => 'Admin actions', 'info' => 'Info', 'warn' => 'Warnings', 'error' => 'Errors'] as $k => $v): ?>
  <a class="pill<?= $lvl === $k ? ' on' : '' ?>" href="?level=<?= h($k) ?>"><?= h($v) ?></a>
<?php endforeach; ?>
</div></div>
<section class="card">
<?php if (!$rows): ?><p class="empty">Nothing logged yet.</p><?php endif; ?>
<?php foreach ($rows as $r): ?>
  <div class="logline <?= $r['level'] === 'error' ? 'err' : ($r['level'] === 'warn' ? 'warn' : '') ?>"><span class="muted"><?= h(fmt_time($r['ts'])) ?></span> <?= h($r['msg']) ?></div>
<?php endforeach; ?>
</section>
<?php admin_footer();
