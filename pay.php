<?php
/** Old web pay links now open the QR inside the Telegram bot. */
require __DIR__ . '/app/bootstrap.php';
if (!is_installed()) {
    http_response_code(404);
    exit;
}
$o = order_by_token((string) ($_GET['t'] ?? ''));
$bot = trim((string) setting('bot_username'));
if ($bot !== '') {
    header('Location: https://t.me/' . rawurlencode($bot) . ($o ? '?start=qr_' . $o['token'] : ''), true, 302);
    exit;
}
http_response_code(404);
security_headers();
echo 'Open the payment in Telegram.';
