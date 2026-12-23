<?php
/** SQLite connection and schema. The database file is created automatically. */

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $path = db_path();
    if ($path === '') {
        throw new RuntimeException('Upigram is not installed yet.');
    }
    $pdo = db_open($path);
    return $pdo;
}

function db_open(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    try {
        $pdo->exec('PRAGMA journal_mode = WAL');
    } catch (Throwable $e) {
        // some shared hosts (NFS) do not allow WAL; default mode still works
    }
    $pdo->exec('PRAGMA foreign_keys = ON');
    db_migrate($pdo);
    return $pdo;
}

function db_migrate(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo->exec("
CREATE TABLE IF NOT EXISTS settings (
  k TEXT PRIMARY KEY,
  v TEXT
);
CREATE TABLE IF NOT EXISTS admins (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE COLLATE NOCASE,
  pass_hash TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  last_login INTEGER
);
CREATE TABLE IF NOT EXISTS users (
  tg_id INTEGER PRIMARY KEY,
  username TEXT,
  first_name TEXT,
  last_name TEXT,
  state TEXT,
  state_data TEXT,
  blocked INTEGER NOT NULL DEFAULT 0,
  utr_tries INTEGER NOT NULL DEFAULT 0,
  utr_window INTEGER NOT NULL DEFAULT 0,
  created_at INTEGER NOT NULL,
  last_seen INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS orders (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  token TEXT NOT NULL UNIQUE,
  tg_id INTEGER NOT NULL,
  chat_id INTEGER,
  amount INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending',
  utr TEXT UNIQUE,
  pending_utr TEXT,
  mail_id INTEGER,
  attempts INTEGER NOT NULL DEFAULT 0,
  qr_msg_id INTEGER,
  created_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL,
  paid_at INTEGER,
  paid_by TEXT,
  note TEXT
);
CREATE INDEX IF NOT EXISTS orders_tg ON orders(tg_id);
CREATE INDEX IF NOT EXISTS orders_status ON orders(status);
CREATE INDEX IF NOT EXISTS orders_pending_utr ON orders(pending_utr);
CREATE TABLE IF NOT EXISTS mail_txns (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  msg_key TEXT NOT NULL UNIQUE,
  source TEXT,
  from_addr TEXT,
  subject TEXT,
  mail_date INTEGER,
  utr TEXT,
  amount INTEGER,
  payer TEXT,
  txn_id TEXT,
  status TEXT NOT NULL,
  reason TEXT,
  order_id INTEGER,
  created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS mail_txns_utr ON mail_txns(utr);
CREATE TABLE IF NOT EXISTS tg_updates (
  update_id INTEGER PRIMARY KEY,
  ts INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS login_attempts (
  ip TEXT NOT NULL,
  ts INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS login_attempts_ip ON login_attempts(ip, ts);
CREATE TABLE IF NOT EXISTS upi_accounts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  label TEXT,
  upi_id TEXT NOT NULL,
  payee_name TEXT,
  enabled INTEGER NOT NULL DEFAULT 1,
  weight INTEGER NOT NULL DEFAULT 1,
  daily_limit INTEGER NOT NULL DEFAULT 0,
  imap_enabled INTEGER NOT NULL DEFAULT 1,
  imap_host TEXT,
  imap_port INTEGER,
  imap_secure TEXT,
  imap_user TEXT,
  imap_pass TEXT,
  imap_folder TEXT,
  last_uid INTEGER NOT NULL DEFAULT 0,
  uidvalidity TEXT,
  last_run INTEGER NOT NULL DEFAULT 0,
  last_ok INTEGER NOT NULL DEFAULT 0,
  last_error TEXT,
  created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS ledger (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  tg_id INTEGER NOT NULL,
  type TEXT NOT NULL,
  amount INTEGER NOT NULL,
  balance_after INTEGER NOT NULL,
  ref TEXT,
  note TEXT,
  created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS ledger_tg ON ledger(tg_id, id);
CREATE UNIQUE INDEX IF NOT EXISTS ledger_ref ON ledger(type, ref);
CREATE TABLE IF NOT EXISTS withdrawals (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  tg_id INTEGER NOT NULL,
  amount INTEGER NOT NULL,
  fee INTEGER NOT NULL,
  net INTEGER NOT NULL,
  upi_id TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending',
  created_at INTEGER NOT NULL,
  processed_at INTEGER,
  payout_ref TEXT,
  admin_note TEXT,
  admin_user TEXT
);
CREATE INDEX IF NOT EXISTS withdrawals_status ON withdrawals(status);
CREATE INDEX IF NOT EXISTS withdrawals_tg ON withdrawals(tg_id);
CREATE TABLE IF NOT EXISTS logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ts INTEGER NOT NULL,
  level TEXT NOT NULL,
  msg TEXT NOT NULL
);
");
    $ver = (int) $pdo->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn();
    if ($ver >= 4) {
        return;
    }
    if ($ver >= 2) {
        if ($ver < 3) {
            db_migrate_v3($pdo);
        }
        db_migrate_v4($pdo);
        return;
    }
    // v2 columns (safe to run many times; keeps old data)
    db_add_column($pdo, 'users', 'balance', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'total_in', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'total_out', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'payout_upi', 'TEXT');
    db_add_column($pdo, 'users', 'ban_reason', 'TEXT');
    db_add_column($pdo, 'users', 'msg_window', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'msg_count', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'mute_until', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'qr_window', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'users', 'qr_count', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'orders', 'account_id', 'INTEGER');
    db_add_column($pdo, 'orders', 'credited', 'INTEGER NOT NULL DEFAULT 0');
    db_add_column($pdo, 'mail_txns', 'account_id', 'INTEGER');
    $pdo->exec('CREATE INDEX IF NOT EXISTS orders_account ON orders(account_id, status, paid_at)');

    // v1 -> v2: move the single UPI ID + mail login from settings into the accounts table
    $hasAcc = (int) $pdo->query('SELECT COUNT(*) FROM upi_accounts')->fetchColumn();
    {
        $old = [];
        foreach ($pdo->query("SELECT k, v FROM settings WHERE k IN ('upi_id','payee_name','imap_enabled','imap_host','imap_port','imap_secure','imap_user','imap_pass','imap_folder','imap_last_uid','imap_uidvalidity','imap_last_ok','imap_last_run')") as $r) {
            $old[$r['k']] = $r['v'];
        }
        if (!$hasAcc && !empty($old['upi_id'])) {
            $st = $pdo->prepare('INSERT INTO upi_accounts (label, upi_id, payee_name, enabled, weight, imap_enabled, imap_host, imap_port, imap_secure, imap_user, imap_pass, imap_folder, last_uid, uidvalidity, last_ok, last_run, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->execute(['Main', $old['upi_id'], $old['payee_name'] ?? '', 1, 1, (int) ($old['imap_enabled'] ?? 1), $old['imap_host'] ?? 'imap.gmail.com', (int) ($old['imap_port'] ?? 993), $old['imap_secure'] ?? 'ssl', $old['imap_user'] ?? '', $old['imap_pass'] ?? '', $old['imap_folder'] ?? 'INBOX', (int) ($old['imap_last_uid'] ?? 0), $old['imap_uidvalidity'] ?? '', (int) ($old['imap_last_ok'] ?? 0), (int) ($old['imap_last_run'] ?? 0), time()]);
            $aid = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE orders SET account_id = ? WHERE account_id IS NULL')->execute([$aid]);
            $pdo->prepare("UPDATE mail_txns SET account_id = ? WHERE account_id IS NULL AND source = 'imap'")->execute([$aid]);
        }
        // old paid orders become deposits in the wallet so balances match history
        $paid = $pdo->query("SELECT id, tg_id, amount, paid_at FROM orders WHERE status = 'paid' AND credited = 0 ORDER BY id")->fetchAll();
        foreach ($paid as $o) {
            $pdo->prepare('UPDATE users SET balance = balance + ?, total_in = total_in + ? WHERE tg_id = ?')->execute([$o['amount'], $o['amount'], $o['tg_id']]);
            $bal = (int) $pdo->query('SELECT balance FROM users WHERE tg_id = ' . (int) $o['tg_id'])->fetchColumn();
            $pdo->prepare('INSERT OR IGNORE INTO ledger (tg_id, type, amount, balance_after, ref, note, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$o['tg_id'], 'deposit', $o['amount'], $bal, 'order:' . $o['id'], 'Added money (order #' . $o['id'] . ')', (int) ($o['paid_at'] ?: time())]);
            $pdo->prepare('UPDATE orders SET credited = 1 WHERE id = ?')->execute([$o['id']]);
        }
        $pdo->exec("INSERT OR REPLACE INTO settings (k, v) VALUES ('schema_version', '2')");
    }
    db_migrate_v3($pdo);
    db_migrate_v4($pdo);
}

/** v4: per-QR mode (auto / UTR) and who paid a shared QR. Keeps all data. */
function db_migrate_v4(PDO $pdo): void
{
    db_add_column($pdo, 'orders', 'mode', 'TEXT');
    db_add_column($pdo, 'orders', 'payer_tg_id', 'INTEGER');
    $pdo->exec("UPDATE orders SET mode = CASE WHEN base_amount IS NOT NULL AND amount != base_amount THEN 'auto' ELSE 'utr' END WHERE mode IS NULL");
    $pdo->exec("INSERT OR REPLACE INTO settings (k, v) VALUES ('schema_version', '4')");
}

/** v3: automatic matching without UTR, payer UPI IDs. Keeps all data. */
function db_migrate_v3(PDO $pdo): void
{
    db_add_column($pdo, 'orders', 'base_amount', 'INTEGER');
    db_add_column($pdo, 'orders', 'paid_amount', 'INTEGER');
    db_add_column($pdo, 'orders', 'payer_vpa', 'TEXT');
    db_add_column($pdo, 'orders', 'match_method', 'TEXT');
    db_add_column($pdo, 'mail_txns', 'match_note', 'TEXT');
    $pdo->exec('UPDATE orders SET base_amount = amount WHERE base_amount IS NULL');
    $pdo->exec("UPDATE orders SET paid_amount = amount, match_method = CASE paid_by WHEN 'admin' THEN 'admin' ELSE 'utr' END WHERE status = 'paid' AND paid_amount IS NULL");
    $pdo->exec('CREATE INDEX IF NOT EXISTS orders_amount ON orders(amount, status)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS user_payers (
  vpa TEXT NOT NULL,
  tg_id INTEGER NOT NULL,
  times INTEGER NOT NULL DEFAULT 1,
  first_seen INTEGER NOT NULL,
  last_seen INTEGER NOT NULL,
  PRIMARY KEY (vpa, tg_id)
)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS user_payers_tg ON user_payers(tg_id)');
    // learn payer UPI IDs from earlier matched payments
    $rows = $pdo->query("SELECT o.tg_id, m.payer, o.paid_at FROM orders o JOIN mail_txns m ON m.id = o.mail_id WHERE o.status = 'paid' AND m.payer IS NOT NULL AND m.payer != ''")->fetchAll();
    foreach ($rows as $r) {
        $pdo->prepare('INSERT OR IGNORE INTO user_payers (vpa, tg_id, times, first_seen, last_seen) VALUES (?, ?, 0, ?, ?)')->execute([strtolower($r['payer']), $r['tg_id'], (int) $r['paid_at'], (int) $r['paid_at']]);
        $pdo->prepare('UPDATE user_payers SET times = times + 1, last_seen = MAX(last_seen, ?) WHERE vpa = ? AND tg_id = ?')->execute([(int) $r['paid_at'], strtolower($r['payer']), $r['tg_id']]);
        $pdo->prepare('UPDATE orders SET payer_vpa = ? WHERE tg_id = ? AND payer_vpa IS NULL AND mail_id IN (SELECT id FROM mail_txns WHERE payer = ?)')->execute([strtolower($r['payer']), $r['tg_id'], $r['payer']]);
    }
    $pdo->exec("INSERT OR REPLACE INTO settings (k, v) VALUES ('schema_version', '3')");
}

function db_add_column(PDO $pdo, string $table, string $col, string $def): void
{
    foreach ($pdo->query('PRAGMA table_info(' . $table . ')') as $c) {
        if (strcasecmp($c['name'], $col) === 0) {
            return;
        }
    }
    $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
}

/** Run $fn inside BEGIN IMMEDIATE so two requests can't claim the same thing. */
function db_tx(callable $fn)
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $r = $fn($pdo);
        $pdo->exec('COMMIT');
        return $r;
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable $e2) {
        }
        throw $e;
    }
}

function db_one(string $sql, array $args = []): ?array
{
    $st = db()->prepare($sql);
    $st->execute($args);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

function db_all(string $sql, array $args = []): array
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

function db_val(string $sql, array $args = [])
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
}

function db_exec(string $sql, array $args = []): int
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->rowCount();
}
