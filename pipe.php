<?php
/**
 * Optional: cPanel "Pipe to a Program" target. Forward the payment mails to a
 * cPanel address and pipe them here, for example:
 *   |/usr/local/bin/php -q /home/USER/public_html/upigram/pipe.php
 * Works only from the command line, never over the web.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/app/bootstrap.php';
if (!is_installed()) {
    exit(0);
}
$raw = stream_get_contents(STDIN, 5 * 1024 * 1024);
if ($raw === false || trim($raw) === '') {
    exit(0);
}
try {
    $row = payment_ingest($raw, 'pipe');
    if (in_array('--verbose', $argv ?? [], true)) {
        fwrite(STDOUT, $row['status'] . ' ' . ($row['reason'] ?? '') . "\n");
    }
} catch (Throwable $e) {
    app_log('error', 'Pipe: ' . $e->getMessage());
}
// exit 0 so the mail server never bounces the mail
exit(0);
