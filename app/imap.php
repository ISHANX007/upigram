<?php
/**
 * Small IMAP client over sockets. It does not need the PHP imap extension
 * (which many hosts no longer ship). Works with Gmail + App Password.
 */

class ImapClient
{
    /** @var resource|null */
    private $fp = null;
    private $tag = 0;
    public $lastError = '';

    public function connect(string $host, int $port, string $secure, int $timeout = 15): bool
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $scheme = $secure === 'ssl' ? 'ssl' : 'tcp';
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("$scheme://$host:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            $this->lastError = "Could not connect to $host:$port ($errstr)";
            return false;
        }
        stream_set_timeout($fp, $timeout);
        $this->fp = $fp;
        $greet = $this->readLine();
        if ($greet === null || stripos($greet, '* OK') !== 0) {
            $this->lastError = 'Unexpected server greeting';
            return false;
        }
        if ($secure === 'tls') {
            $r = $this->cmd('STARTTLS');
            if ($r['status'] !== 'OK') {
                $this->lastError = 'STARTTLS refused';
                return false;
            }
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $this->lastError = 'TLS handshake failed';
                return false;
            }
        }
        return true;
    }

    public static function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    public function login(string $user, string $pass): bool
    {
        $r = $this->cmd('LOGIN ' . self::quote($user) . ' ' . self::quote($pass));
        if ($r['status'] !== 'OK') {
            $this->lastError = 'Login failed: ' . $r['text'];
            return false;
        }
        return true;
    }

    /** @return array{ok:bool, uidvalidity:string, exists:int} */
    public function select(string $folder): array
    {
        $r = $this->cmd('EXAMINE ' . self::quote($folder));
        $uv = '';
        $exists = 0;
        foreach ($r['untagged'] as $u) {
            if (preg_match('/UIDVALIDITY (\d+)/i', $u['line'], $m)) {
                $uv = $m[1];
            }
            if (preg_match('/^\* (\d+) EXISTS/i', $u['line'], $m)) {
                $exists = (int) $m[1];
            }
        }
        if ($r['status'] !== 'OK') {
            $this->lastError = 'Folder not found: ' . $folder;
        }
        return ['ok' => $r['status'] === 'OK', 'uidvalidity' => $uv, 'exists' => $exists];
    }

    /** @return int[] */
    public function uidSearch(string $criteria): array
    {
        $r = $this->cmd('UID SEARCH ' . $criteria);
        $uids = [];
        foreach ($r['untagged'] as $u) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $u['line'], $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $x) {
                    if ($x !== '' && ctype_digit($x)) {
                        $uids[] = (int) $x;
                    }
                }
            }
        }
        if ($r['status'] !== 'OK') {
            $this->lastError = 'Search failed: ' . $r['text'];
        }
        sort($uids);
        return $uids;
    }

    public function fetchRaw(int $uid): ?string
    {
        $r = $this->cmd('UID FETCH ' . $uid . ' (BODY.PEEK[])');
        foreach ($r['untagged'] as $u) {
            if (stripos($u['line'], 'FETCH') !== false && !empty($u['literals'])) {
                return $u['literals'][0];
            }
        }
        return null;
    }

    public function logout(): void
    {
        if ($this->fp) {
            @$this->cmd('LOGOUT');
            @fclose($this->fp);
            $this->fp = null;
        }
    }

    private function readLine(): ?string
    {
        if (!$this->fp) {
            return null;
        }
        $line = fgets($this->fp);
        if ($line === false) {
            return null;
        }
        return $line;
    }

    private function readBytes(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->fp, min(65536, $n - strlen($buf)));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->fp);
                if (!empty($meta['timed_out']) || feof($this->fp)) {
                    break;
                }
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /** @return array{status:string, text:string, untagged: array<int, array{line:string, literals:string[]}>} */
    public function cmd(string $command): array
    {
        $tag = 'U' . (++$this->tag);
        $res = ['status' => 'BAD', 'text' => 'connection lost', 'untagged' => []];
        if (!$this->fp) {
            return $res;
        }
        fwrite($this->fp, $tag . ' ' . $command . "\r\n");
        $current = null;
        $guard = 0;
        while (($line = $this->readLine()) !== null) {
            if (++$guard > 200000) {
                break;
            }
            // literal handling: line ends with {N}
            while (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
                $lit = $this->readBytes((int) $m[1]);
                if ($current === null) {
                    $current = ['line' => '', 'literals' => []];
                }
                $current['line'] .= rtrim($line, "\r\n");
                $current['literals'][] = $lit;
                $line = $this->readLine();
                if ($line === null) {
                    break 2;
                }
            }
            if ($current !== null) {
                $current['line'] .= rtrim($line, "\r\n");
                $res['untagged'][] = $current;
                $current = null;
                continue;
            }
            if (strncmp($line, $tag . ' ', strlen($tag) + 1) === 0) {
                $rest = trim(substr($line, strlen($tag) + 1));
                $sp = strpos($rest, ' ');
                $res['status'] = strtoupper($sp === false ? $rest : substr($rest, 0, $sp));
                $res['text'] = $sp === false ? '' : substr($rest, $sp + 1);
                return $res;
            }
            if ($line[0] === '*' || $line[0] === '+') {
                $res['untagged'][] = ['line' => rtrim($line, "\r\n"), 'literals' => []];
            }
        }
        return $res;
    }
}

/** IMAP date for SEARCH SINCE */
function imap_since_date(int $ts): string
{
    return date('d-M-Y', $ts);
}

/**
 * Check every account's mailbox (cron, admin "Check now").
 * @return array{ok:bool, message:string, fetched:int, new_ok:int}
 */
function imap_sync_all(bool $force = false): array
{
    $msgs = [];
    $fetched = 0;
    $newOk = 0;
    $okAll = true;
    $n = 0;
    foreach (accounts_all(true) as $a) {
        if ((int) $a['imap_enabled'] !== 1) {
            continue;
        }
        $n++;
        $r = imap_sync_account($a, $force);
        $okAll = $okAll && $r['ok'];
        $fetched += $r['fetched'];
        $newOk += $r['new_ok'];
        $msgs[] = account_label($a) . ': ' . $r['message'];
    }
    if ($n === 0) {
        return ['ok' => false, 'message' => 'No UPI account has mail checking turned on', 'fetched' => 0, 'new_ok' => 0];
    }
    return ['ok' => $okAll, 'message' => implode(' | ', $msgs), 'fetched' => $fetched, 'new_ok' => $newOk];
}

/**
 * Check one account's mailbox and ingest new payment mails.
 * At most one check per account every 5 seconds; parallel requests wait for each other.
 */
function imap_sync_account(array $a, bool $force = false): array
{
    $id = (int) $a['id'];
    $host = trim((string) $a['imap_host']);
    $user = trim((string) $a['imap_user']);
    $pass = account_pass($a);
    if ((int) $a['imap_enabled'] !== 1) {
        return ['ok' => false, 'message' => 'Mail check is off for this account', 'fetched' => 0, 'new_ok' => 0];
    }
    if ($host === '' || $user === '' || $pass === '') {
        return ['ok' => false, 'message' => 'IMAP server, email or app password is missing', 'fetched' => 0, 'new_ok' => 0];
    }
    $lockFile = rtrim((string) (cfg()['data_dir'] ?? sys_get_temp_dir()), '/') . '/imap-' . $id . '.lock';
    $lock = @fopen($lockFile, 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        flock($lock, LOCK_EX);
        flock($lock, LOCK_UN);
        fclose($lock);
        return ['ok' => true, 'message' => 'Checked by another request', 'fetched' => 0, 'new_ok' => 0];
    }
    try {
        $a = account_get($id); // fresh copy after waiting for the lock
        $gap = time() - (int) $a['last_run'];
        if (!$force && $gap >= 0 && $gap < 5) {
            sleep(5 - $gap);
        }
        db_exec('UPDATE upi_accounts SET last_run = ? WHERE id = ?', [time(), $id]);
        $r = imap_sync_inner($a, $host, (int) $a['imap_port'], (string) $a['imap_secure'], $user, $pass);
        if ($r['ok']) {
            db_exec("UPDATE upi_accounts SET last_ok = ?, last_error = '' WHERE id = ?", [time(), $id]);
        } else {
            db_exec('UPDATE upi_accounts SET last_error = ? WHERE id = ?', [mb_substr_safe($r['message'], 0, 300), $id]);
            app_log('error', 'IMAP ' . account_label($a) . ': ' . $r['message']);
        }
        return $r;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function imap_sync_inner(array $acc, string $host, int $port, string $secure, string $user, string $pass): array
{
    $c = new ImapClient();
    if (!$c->connect($host, $port, $secure)) {
        return ['ok' => false, 'message' => $c->lastError, 'fetched' => 0, 'new_ok' => 0];
    }
    if (!$c->login($user, $pass)) {
        $c->logout();
        return ['ok' => false, 'message' => $c->lastError . ' (for Gmail use an App Password, not your normal password)', 'fetched' => 0, 'new_ok' => 0];
    }
    $folder = trim((string) $acc['imap_folder']) ?: 'INBOX';
    $sel = $c->select($folder);
    if (!$sel['ok']) {
        $c->logout();
        return ['ok' => false, 'message' => $c->lastError, 'fetched' => 0, 'new_ok' => 0];
    }
    $lastUid = (int) $acc['last_uid'];
    if ((string) $acc['uidvalidity'] !== $sel['uidvalidity']) {
        $lastUid = 0;
        db_exec('UPDATE upi_accounts SET uidvalidity = ?, last_uid = 0 WHERE id = ?', [$sel['uidvalidity'], $acc['id']]);
    }

    $since = imap_since_date(time() - max(1, setting_int('imap_lookback_hours')) * 3600);
    $senders = csv_list((string) setting('allowed_senders'));
    $crit = 'SINCE ' . $since;
    if ($lastUid > 0) {
        $crit = 'UID ' . ($lastUid + 1) . ':* ' . $crit;
    }
    if ($senders) {
        $from = '';
        foreach ($senders as $i => $s) {
            $term = 'FROM ' . ImapClient::quote(ltrim($s, '@'));
            $from = $i === 0 ? $term : 'OR ' . $from . ' ' . $term;
        }
        $crit .= ' ' . (count($senders) > 1 ? '(' . $from . ')' : $from);
    }
    $uids = $c->uidSearch($crit);
    $uids = array_values(array_filter($uids, function ($u) use ($lastUid) {
        return $u > $lastUid;
    }));
    if (count($uids) > 100) {
        $uids = array_slice($uids, -100);
    }
    $fetched = 0;
    $newOk = 0;
    $maxUid = $lastUid;
    foreach ($uids as $uid) {
        $raw = $c->fetchRaw($uid);
        if ($raw === null) {
            continue;
        }
        $fetched++;
        $res = payment_ingest($raw, 'imap', (int) $acc['id']);
        if ($res['status'] === 'ok' && !empty($res['new'])) {
            $newOk++;
        }
        $maxUid = max($maxUid, $uid);
    }
    $c->logout();
    if ($maxUid > $lastUid) {
        db_exec('UPDATE upi_accounts SET last_uid = ? WHERE id = ?', [$maxUid, $acc['id']]);
    }
    return ['ok' => true, 'message' => "$fetched new mail(s), $newOk payment(s) added", 'fetched' => $fetched, 'new_ok' => $newOk];
}

/** Connection test used by the accounts page. */
function imap_test(string $host, int $port, string $secure, string $user, string $pass, string $folder): array
{
    $c = new ImapClient();
    if (!$c->connect($host, $port, $secure)) {
        return ['ok' => false, 'message' => $c->lastError];
    }
    if (!$c->login($user, $pass)) {
        $c->logout();
        return ['ok' => false, 'message' => $c->lastError . ' (for Gmail use an App Password)'];
    }
    $sel = $c->select($folder ?: 'INBOX');
    $c->logout();
    if (!$sel['ok']) {
        return ['ok' => false, 'message' => 'Login OK, but folder "' . $folder . '" was not found'];
    }
    return ['ok' => true, 'message' => 'Connected. Folder "' . $folder . '" has ' . $sel['exists'] . ' mails.'];
}
