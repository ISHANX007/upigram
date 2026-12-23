<?php
/** Receiving UPI accounts. Each one has its own mailbox for payment mails. */

function accounts_all(bool $enabledOnly = false): array
{
    return db_all('SELECT * FROM upi_accounts' . ($enabledOnly ? ' WHERE enabled = 1' : '') . ' ORDER BY id');
}

function account_get(int $id): ?array
{
    return db_one('SELECT * FROM upi_accounts WHERE id = ?', [$id]);
}

function account_pass(array $a): string
{
    return secret_decrypt((string) $a['imap_pass']);
}

function account_today_total(int $id): int
{
    return (int) db_val("SELECT COALESCE(SUM(amount),0) FROM orders WHERE account_id = ? AND status = 'paid' AND paid_at >= ?", [$id, strtotime('today')]);
}

/** A mailbox counts as healthy if it worked in the last hour, or was never tried yet. */
function account_healthy(array $a): bool
{
    if ((int) $a['imap_enabled'] !== 1) {
        return true; // uses email piping
    }
    if ((string) $a['last_error'] === '') {
        return true;
    }
    return (int) $a['last_ok'] > time() - 3600;
}

/**
 * Pick a receiving account at random (by weight), skipping accounts that are
 * off, over their daily limit, or whose mail check keeps failing.
 */
function account_pick(int $amount): ?array
{
    $ok = [];
    foreach (accounts_all(true) as $a) {
        if (trim((string) $a['upi_id']) === '') {
            continue;
        }
        $lim = (int) $a['daily_limit'];
        if ($lim > 0 && account_today_total((int) $a['id']) + $amount > $lim) {
            continue;
        }
        $ok[] = $a;
    }
    if (!$ok) {
        return null;
    }
    $healthy = array_values(array_filter($ok, 'account_healthy'));
    $pool = $healthy ? $healthy : $ok;
    $total = 0;
    foreach ($pool as $a) {
        $total += max(1, (int) $a['weight']);
    }
    $r = random_int(1, $total);
    foreach ($pool as $a) {
        $r -= max(1, (int) $a['weight']);
        if ($r <= 0) {
            return $a;
        }
    }
    return $pool[0];
}

function account_label(?array $a): string
{
    if (!$a) {
        return '-';
    }
    return trim((string) $a['label']) !== '' ? (string) $a['label'] : (string) $a['upi_id'];
}

/** Which account a piped mail belongs to, from its To / Delivered-To headers. */
function account_for_headers(array $headers): ?int
{
    $addrs = [];
    foreach (['delivered-to', 'x-original-to', 'x-forwarded-to', 'to', 'envelope-to'] as $h) {
        foreach (mime_header_all($headers, $h) as $v) {
            foreach (preg_split('/,/', $v) as $part) {
                $a = mime_address($part);
                if ($a !== '') {
                    $addrs[] = $a;
                }
            }
        }
    }
    if (!$addrs) {
        return null;
    }
    foreach (accounts_all() as $acc) {
        if ($acc['imap_user'] !== '' && in_array(strtolower((string) $acc['imap_user']), $addrs, true)) {
            return (int) $acc['id'];
        }
    }
    return null;
}
