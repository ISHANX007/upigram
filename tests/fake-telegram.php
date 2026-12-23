<?php
/** Tiny stand-in for api.telegram.org used by the tests. Logs every call. */
$log = getenv('FAKE_TG_LOG') ?: sys_get_temp_dir() . '/upigram-fake-tg.log';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = preg_match('#/bot[^/]+/([A-Za-z]+)$#', (string) $path, $m) ? $m[1] : '';
$params = $_POST;
file_put_contents($log, json_encode(['method' => $method, 'params' => $params, 'files' => array_keys($_FILES)]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
static $id = 0;
$result = true;
if ($method === 'getMe') {
    $result = ['id' => 123456, 'is_bot' => true, 'first_name' => 'Test Bot', 'username' => 'upigram_test_bot'];
} elseif (in_array($method, ['sendMessage', 'sendPhoto', 'editMessageText', 'editMessageCaption'], true)) {
    $result = ['message_id' => random_int(1000, 999999), 'chat' => ['id' => (int) ($params['chat_id'] ?? 0)], 'date' => time()];
}
echo json_encode(['ok' => true, 'result' => $result]);
