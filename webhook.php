<?php
/** Telegram sends every update here (set from Admin > Settings > Telegram). */
require __DIR__ . '/app/bootstrap.php';

if (!is_installed()) {
    http_response_code(503);
    exit('not installed');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(200);
    exit('Upigram webhook is running.');
}
$secret = (string) setting('webhook_secret', '');
$given = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($secret === '' || !hash_equals($secret, $given)) {
    http_response_code(403);
    exit('forbidden');
}
$raw = file_get_contents('php://input');
$update = json_decode((string) $raw, true);
http_response_code(200);
header('Content-Type: text/plain');
if (!is_array($update)) {
    exit('ok');
}
ignore_user_abort(true);
set_time_limit(60);
try {
    bot_handle_update($update);
} catch (Throwable $e) {
    app_log('error', 'Webhook: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}
echo 'ok';
