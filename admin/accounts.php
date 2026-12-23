<?php
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $P = function ($k, $d = '') {
        return trim((string) ($_POST[$k] ?? $d));
    };
    if ($act === 'save') {
        $upi = strtolower($P('upi_id'));
        $err = [];
        if (!upi_id_valid($upi)) {
            $err[] = 'UPI ID looks wrong. It should look like name@bank.';
        }
        $dup = db_one('SELECT id FROM upi_accounts WHERE upi_id = ? AND id != ?', [$upi, $id]);
        if ($dup) {
            $err[] = 'This UPI ID is already added.';
        }
        $limit = $P('daily_limit') === '' ? 0 : parse_amount($P('daily_limit'));
        if ($limit === null) {
            $err[] = 'Daily limit must be an amount in rupees, or empty for no limit.';
        }
        $imapOn = isset($_POST['imap_enabled']) ? 1 : 0;
        $user = strtolower($P('imap_user'));
        if ($imapOn && $user === '') {
            $err[] = 'Add the email address that gets this UPI ID\'s payment mails.';
        }
        if ($err) {
            foreach ($err as $e) {
                flash($e, 'err');
            }
            redirect('accounts.php?edit=' . ($id ?: 'new'));
        }
        $vals = [
            'label' => mb_substr_safe($P('label'), 0, 40),
            'upi_id' => $upi,
            'payee_name' => mb_substr_safe(preg_replace('/[^\p{L}\p{N} .&\-]/u', '', $P('payee_name')), 0, 50),
            'enabled' => isset($_POST['enabled']) ? 1 : 0,
            'weight' => max(1, min(100, (int) $P('weight', '1'))),
            'daily_limit' => (int) $limit,
            'imap_enabled' => $imapOn,
            'imap_host' => $P('imap_host', 'imap.gmail.com') ?: 'imap.gmail.com',
            'imap_port' => max(1, min(65535, (int) $P('imap_port', '993'))),
            'imap_secure' => in_array($P('imap_secure'), ['ssl', 'tls', 'none'], true) ? $P('imap_secure') : 'ssl',
            'imap_user' => $user,
            'imap_folder' => $P('imap_folder') !== '' ? $P('imap_folder') : 'INBOX',
        ];
        $pass = str_replace(' ', '', $P('imap_pass'));
        if ($id > 0 && ($old = account_get($id))) {
            $sets = [];
            $args = [];
            foreach ($vals as $k => $v) {
                $sets[] = "$k = ?";
                $args[] = $v;
            }
            if ($pass !== '') {
                $sets[] = 'imap_pass = ?';
                $args[] = secret_encrypt($pass);
            }
            if ($old['imap_user'] !== $user || $old['imap_folder'] !== $vals['imap_folder'] || $old['imap_host'] !== $vals['imap_host']) {
                $sets[] = "last_uid = 0, uidvalidity = '', last_error = ''";
            }
            $args[] = $id;
            db_exec('UPDATE upi_accounts SET ' . implode(', ', $sets) . ' WHERE id = ?', $args);
            app_log('audit', $me['username'] . ' updated UPI account #' . $id . ' (' . $upi . ')');
        } else {
            $vals['imap_pass'] = secret_encrypt($pass);
            $vals['created_at'] = time();
            db_exec('INSERT INTO upi_accounts (' . implode(',', array_keys($vals)) . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')', array_values($vals));
            $id = (int) db()->lastInsertId();
            app_log('audit', $me['username'] . ' added UPI account #' . $id . ' (' . $upi . ')');
        }
        flash('Saved. Tap "Test mail" to check the mailbox.');
        redirect('accounts.php#acc' . $id);
    } elseif ($act === 'toggle') {
        db_exec('UPDATE upi_accounts SET enabled = 1 - enabled WHERE id = ?', [$id]);
        $a = account_get($id);
        app_log('audit', $me['username'] . ' turned UPI account #' . $id . ((int) $a['enabled'] ? ' on' : ' off'));
        flash((int) $a['enabled'] ? 'Account turned on' : 'Account turned off. New QR codes will not use it.');
        redirect('accounts.php');
    } elseif ($act === 'delete') {
        if ((int) db_val('SELECT COUNT(*) FROM orders WHERE account_id = ?', [$id]) > 0) {
            flash('This account has orders, so it cannot be deleted. Turn it off instead.', 'err');
        } else {
            db_exec('DELETE FROM upi_accounts WHERE id = ?', [$id]);
            app_log('audit', $me['username'] . ' deleted UPI account #' . $id);
            flash('Account deleted');
        }
        redirect('accounts.php');
    }
    redirect('accounts.php');
}

$editId = (string) ($_GET['edit'] ?? '');
$edit = null;
if ($editId !== '' && $editId !== 'new') {
    $edit = account_get((int) $editId);
}
$accounts = accounts_all();
$today = strtotime('today');

admin_header('UPI accounts', 'accounts');
?>
<p class="muted lead">Each new QR uses one active account picked at random (higher weight = picked more often). Accounts over their daily limit, or whose mail check keeps failing, are skipped.</p>

<?php if ($editId === ''): ?>
<div class="btn-row"><a class="btn btn-primary" href="accounts.php?edit=new">+ Add UPI account</a></div>
<div class="cards">
<?php if (!$accounts): ?><div class="card"><p class="empty">No UPI account yet. Add your first one.</p></div><?php endif; ?>
<?php foreach ($accounts as $a):
    $todayAmt = account_today_total((int) $a['id']);
    $total = (int) db_val("SELECT COALESCE(SUM(amount),0) FROM orders WHERE account_id = ? AND status = 'paid'", [$a['id']]);
    $healthy = account_healthy($a);
?>
  <div class="card" id="acc<?= (int) $a['id'] ?>">
    <div class="card-head">
      <div class="row-main"><b><?= h(account_label($a)) ?></b><div class="row-sub"><code><?= h($a['upi_id']) ?></code> · <?= h($a['payee_name'] ?: '-') ?></div></div>
      <div class="row-end"><?= (int) $a['enabled'] ? ($healthy ? '<span class="badge b-green">Active</span>' : '<span class="badge b-amber">Mail error</span>') : '<span class="badge b-gray">Off</span>' ?></div>
    </div>
    <div class="kv">
      <div><span>Today</span><b><?= money($todayAmt) ?><?= (int) $a['daily_limit'] > 0 ? ' / ' . money((int) $a['daily_limit']) : '' ?></b></div>
      <div><span>All time</span><b><?= money($total) ?></b></div>
      <div><span>Weight</span><b><?= (int) $a['weight'] ?></b></div>
      <div><span>Mailbox</span><b><?= (int) $a['imap_enabled'] ? h($a['imap_user']) : 'Email piping' ?></b></div>
      <div><span>Last mail check</span><b><?= h(fmt_ago((int) $a['last_run'])) ?> · ok <?= h(fmt_ago((int) $a['last_ok'])) ?></b></div>
    </div>
    <?php if ((string) $a['last_error'] !== ''): ?><div class="alert alert-err"><?= h($a['last_error']) ?></div><?php endif; ?>
    <div class="actions">
      <a class="btn btn-ghost btn-sm" href="accounts.php?edit=<?= (int) $a['id'] ?>">Edit</a>
      <?php if ((int) $a['imap_enabled']): ?>
        <button class="btn btn-ghost btn-sm" data-action="test_account" data-id="<?= (int) $a['id'] ?>">Test mail</button>
        <button class="btn btn-ghost btn-sm" data-action="fetch_account" data-id="<?= (int) $a['id'] ?>" data-reload="1"><?= icon('refresh') ?> Check now</button>
      <?php endif; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="toggle"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
        <button class="btn btn-ghost btn-sm"><?= (int) $a['enabled'] ? 'Turn off' : 'Turn on' ?></button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
        <button class="btn btn-danger btn-sm" data-confirm="Delete this UPI account?">Delete</button></form>
    </div>
    <div class="qr-preview"><img src="qr-preview.php?id=<?= (int) $a['id'] ?>" alt="Sample QR" width="120" height="120"><p class="muted small">Sample ₹1 QR. Scan to check the name, don't pay.</p></div>
  </div>
<?php endforeach; ?>
</div>
<?php else:
    $a = $edit ?: ['id' => 0, 'label' => '', 'upi_id' => '', 'payee_name' => '', 'enabled' => 1, 'weight' => 1, 'daily_limit' => 0, 'imap_enabled' => 1, 'imap_host' => 'imap.gmail.com', 'imap_port' => 993, 'imap_secure' => 'ssl', 'imap_user' => '', 'imap_pass' => '', 'imap_folder' => 'INBOX'];
?>
<section class="card">
  <h2><?= $a['id'] ? 'Edit ' . h(account_label($a)) : 'Add UPI account' ?></h2>
  <form method="post" id="accform">
    <?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
    <label>Name for you <small>like "Shop UPI 1"</small><input name="label" value="<?= h($a['label']) ?>" maxlength="40"></label>
    <label>UPI ID<input name="upi_id" value="<?= h($a['upi_id']) ?>" placeholder="yourname@fam" autocapitalize="off" required></label>
    <label>Payee name <small>shown in the UPI app</small><input name="payee_name" value="<?= h($a['payee_name']) ?>"></label>
    <div class="grid2">
      <label>Weight <small>1-100</small><input name="weight" value="<?= (int) $a['weight'] ?>" inputmode="numeric"></label>
      <label>Daily limit ₹ <small>empty = no limit</small><input name="daily_limit" value="<?= (int) $a['daily_limit'] > 0 ? h(money_plain((int) $a['daily_limit'])) : '' ?>" inputmode="decimal"></label>
    </div>
    <label class="switch"><input type="checkbox" name="enabled" value="1" <?= (int) $a['enabled'] ? 'checked' : '' ?>><span></span> Use this account for new QR codes</label>

    <div class="sub">
      <b>Mailbox for this UPI ID</b>
      <p class="muted">The mailbox that gets the "payment received" mails for this UPI ID. Gmail: turn on 2-Step Verification, then Google Account &gt; Security &gt; App passwords.</p>
      <label class="switch"><input type="checkbox" name="imap_enabled" value="1" <?= (int) $a['imap_enabled'] ? 'checked' : '' ?>><span></span> Read this mailbox by IMAP</label>
      <label>Email address<input name="imap_user" value="<?= h($a['imap_user']) ?>" placeholder="you@gmail.com" autocapitalize="off" inputmode="email"></label>
      <label>App password
        <div class="input-group"><input type="password" name="imap_pass" id="imap_pass" autocomplete="new-password" placeholder="<?= (string) $a['imap_pass'] !== '' ? 'Saved (leave empty to keep)' : 'abcd efgh ijkl mnop' ?>">
        <button type="button" class="btn btn-ghost" data-toggle-pass="imap_pass">Show</button></div></label>
      <div class="grid3">
        <label>IMAP server<input name="imap_host" value="<?= h($a['imap_host']) ?>"></label>
        <label>Port<input name="imap_port" value="<?= (int) $a['imap_port'] ?>" inputmode="numeric"></label>
        <label>Security<select name="imap_secure">
          <?php foreach (['ssl' => 'SSL/TLS', 'tls' => 'STARTTLS', 'none' => 'None'] as $k => $v): ?>
            <option value="<?= $k ?>" <?= $a['imap_secure'] === $k ? 'selected' : '' ?>><?= $v ?></option>
          <?php endforeach; ?></select></label>
      </div>
      <label>Folder <small>Gmail: INBOX or [Gmail]/All Mail</small><input name="imap_folder" value="<?= h($a['imap_folder']) ?>"></label>
    </div>
    <div class="btn-row">
      <button class="btn btn-primary" type="submit">Save</button>
      <button type="button" class="btn btn-ghost" data-action="test_imap" data-form="accform" data-id="<?= (int) $a['id'] ?>">Test mail login</button>
      <a class="btn btn-ghost" href="accounts.php">Back</a>
    </div>
  </form>
</section>
<?php endif; ?>
<?php admin_footer();
