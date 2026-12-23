<?php
/**
 * Optional cron job (every 1-2 minutes): checks mail and expires old orders,
 * so payments get confirmed even if a user does not tap "Check again".
 *   CLI:  /usr/local/bin/php -q /home/USER/public_html/upigram/cron.php
 *   URL:  https://your-site/upigram/cron.php?key=CRON_KEY  (key is in Admin > Settings)
 */
require __DIR__ . '/app/bootstrap.php';
if (!is_installed()) {
    exit;
}
if (PHP_SAPI !== 'cli') {
    $key = (string) setting('cron_key', '');
    if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
        http_response_code(403);
        exit('forbidden');
    }
    header('Content-Type: text/plain');
}
set_time_limit(120);
$n = orders_expire();
$r = imap_sync_all(true);
echo date('c') . " expired=$n " . $r['message'] . "\n";
