<?php
require __DIR__ . '/_inc.php';
$me = require_admin();
$type = (string) ($_GET['type'] ?? 'orders');

function csv_cell($v): string
{
    $v = (string) $v;
    // stop spreadsheet formula injection
    if ($v !== '' && !is_numeric($v) && strpos('=+-@', $v[0]) !== false) {
        $v = "'" . $v;
    }
    return '"' . str_replace('"', '""', $v) . '"';
}

function csv_money(int $p): string
{
    return number_format($p / 100, 2, '.', '');
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="upigram-' . preg_replace('/[^a-z]/', '', $type) . '-' . date('Ymd-His') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
if ($type === 'users') {
    fwrite($out, "tg_id,username,first_name,last_name,balance,total_in,total_out,payout_upi,blocked,joined,last_seen\n");
    foreach (db()->query('SELECT * FROM users ORDER BY created_at') as $u) {
        fwrite($out, implode(',', array_map('csv_cell', [$u['tg_id'], $u['username'], $u['first_name'], $u['last_name'], csv_money((int) $u['balance']), csv_money((int) $u['total_in']), csv_money((int) $u['total_out']), $u['payout_upi'], $u['blocked'], date('Y-m-d H:i', (int) $u['created_at']), date('Y-m-d H:i', (int) $u['last_seen'])])) . "\n");
    }
} elseif ($type === 'withdrawals') {
    fwrite($out, "id,requested,tg_id,amount,fee,net,upi_id,status,processed,payout_ref,note,admin\n");
    foreach (db()->query('SELECT * FROM withdrawals ORDER BY id') as $w) {
        fwrite($out, implode(',', array_map('csv_cell', [$w['id'], date('Y-m-d H:i', (int) $w['created_at']), $w['tg_id'], csv_money((int) $w['amount']), csv_money((int) $w['fee']), csv_money((int) $w['net']), $w['upi_id'], $w['status'], $w['processed_at'] ? date('Y-m-d H:i', (int) $w['processed_at']) : '', $w['payout_ref'], $w['admin_note'], $w['admin_user']])) . "\n");
    }
} elseif ($type === 'ledger') {
    fwrite($out, "id,time,tg_id,type,amount,balance_after,ref,note\n");
    foreach (db()->query('SELECT * FROM ledger ORDER BY id') as $l) {
        fwrite($out, implode(',', array_map('csv_cell', [$l['id'], date('Y-m-d H:i', (int) $l['created_at']), $l['tg_id'], $l['type'], csv_money((int) $l['amount']), csv_money((int) $l['balance_after']), $l['ref'], $l['note']])) . "\n");
    }
} elseif ($type === 'mails') {
    fwrite($out, "id,mail_date,amount,utr,payer,txn_id,from,status,reason,order_id,source\n");
    foreach (db()->query('SELECT * FROM mail_txns ORDER BY id') as $m) {
        fwrite($out, implode(',', array_map('csv_cell', [$m['id'], date('Y-m-d H:i', (int) $m['mail_date']), $m['amount'] !== null ? csv_money((int) $m['amount']) : '', $m['utr'], $m['payer'], $m['txn_id'], $m['from_addr'], $m['status'], $m['reason'], $m['order_id'], $m['source']])) . "\n");
    }
} else {
    $status = (string) ($_GET['status'] ?? '');
    $st = in_array($status, ['pending', 'paid', 'expired', 'cancelled'], true)
        ? db()->prepare('SELECT o.*, u.username FROM orders o LEFT JOIN users u ON u.tg_id = o.tg_id WHERE o.status = ? ORDER BY o.id')
        : db()->prepare('SELECT o.*, u.username FROM orders o LEFT JOIN users u ON u.tg_id = o.tg_id ORDER BY o.id');
    $st->execute(in_array($status, ['pending', 'paid', 'expired', 'cancelled'], true) ? [$status] : []);
    fwrite($out, "order_id,created,amount,status,utr,tg_id,username,paid_at,paid_by\n");
    while ($o = $st->fetch()) {
        fwrite($out, implode(',', array_map('csv_cell', [$o['id'], date('Y-m-d H:i', (int) $o['created_at']), csv_money((int) $o['amount']), $o['status'], $o['utr'], $o['tg_id'], $o['username'], $o['paid_at'] ? date('Y-m-d H:i', (int) $o['paid_at']) : '', $o['paid_by']])) . "\n");
    }
}
fclose($out);
