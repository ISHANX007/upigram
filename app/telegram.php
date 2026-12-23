<?php
/** Telegram Bot API wrapper. */

function tg_api_base(): string
{
    $b = trim((string) setting('tg_api_base', 'https://api.telegram.org'));
    return rtrim($b === '' ? 'https://api.telegram.org' : $b, '/');
}

/**
 * Call a Bot API method. $files: field => [filename, mime, bytes]
 * Returns the decoded response, always an array with an "ok" key.
 */
function tg_call(string $method, array $params = [], array $files = [], ?string $token = null, int $timeout = 20): array
{
    $token = $token ?? (string) setting('bot_token', '');
    if ($token === '') {
        return ['ok' => false, 'description' => 'Bot token is not set'];
    }
    $url = tg_api_base() . '/bot' . $token . '/' . $method;
    foreach ($params as $k => $v) {
        if (is_array($v)) {
            $params[$k] = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (is_bool($v)) {
            $params[$k] = $v ? 'true' : 'false';
        }
    }
    if ($files) {
        $ct = '';
        $body = http_multipart($params, $files, $ct);
        $r = http_request('POST', $url, $body, ['Content-Type: ' . $ct], $timeout);
    } else {
        $r = http_request('POST', $url, http_build_query($params), ['Content-Type: application/x-www-form-urlencoded'], $timeout);
    }
    if ($r['body'] === '') {
        return ['ok' => false, 'description' => 'No response from Telegram: ' . $r['error']];
    }
    $j = json_decode($r['body'], true);
    if (!is_array($j)) {
        return ['ok' => false, 'description' => 'Bad response from Telegram (HTTP ' . $r['code'] . ')'];
    }
    if (empty($j['ok'])) {
        $d = (string) ($j['description'] ?? 'error');
        // "message is not modified" is harmless
        if (stripos($d, 'not modified') === false) {
            app_log('warn', "Telegram $method failed: $d");
        }
    }
    return $j;
}

function tg_send(int $chatId, string $text, ?array $keyboard = null, array $extra = []): array
{
    $p = array_merge([
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ], $extra);
    if ($keyboard !== null) {
        $p['reply_markup'] = ['inline_keyboard' => $keyboard];
    }
    return tg_call('sendMessage', $p);
}

function tg_edit(int $chatId, int $msgId, string $text, ?array $keyboard = null): array
{
    $p = [
        'chat_id' => $chatId,
        'message_id' => $msgId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($keyboard !== null) {
        $p['reply_markup'] = ['inline_keyboard' => $keyboard];
    }
    return tg_call('editMessageText', $p);
}

function tg_edit_caption(int $chatId, int $msgId, string $caption, ?array $keyboard = null): array
{
    $p = [
        'chat_id' => $chatId,
        'message_id' => $msgId,
        'caption' => $caption,
        'parse_mode' => 'HTML',
    ];
    $p['reply_markup'] = ['inline_keyboard' => $keyboard ?? []];
    return tg_call('editMessageCaption', $p);
}

function tg_answer_cb(string $cbId, string $text = '', bool $alert = false): void
{
    tg_call('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => $text, 'show_alert' => $alert], [], null, 8);
}

function tg_send_photo_bytes(int $chatId, string $png, string $caption, ?array $keyboard = null): array
{
    $p = ['chat_id' => $chatId, 'caption' => $caption, 'parse_mode' => 'HTML'];
    if ($keyboard !== null) {
        $p['reply_markup'] = ['inline_keyboard' => $keyboard];
    }
    return tg_call('sendPhoto', $p, ['photo' => ['upi-qr.png', 'image/png', $png]], null, 30);
}

function webhook_url(): string
{
    return base_url() . '/webhook.php';
}

/** Sets the webhook with a secret token and the bot's command menu. */
function tg_setup_webhook(): array
{
    $secret = (string) setting('webhook_secret', '');
    if ($secret === '') {
        $secret = rand_token(24);
        set_setting('webhook_secret', $secret);
    }
    $r = tg_call('setWebhook', [
        'url' => webhook_url(),
        'secret_token' => $secret,
        'allowed_updates' => ['message', 'callback_query'],
        'max_connections' => 20,
    ]);
    if (!empty($r['ok'])) {
        tg_call('setMyCommands', ['commands' => [
            ['command' => 'start', 'description' => 'Open the menu'],
            ['command' => 'pay', 'description' => 'Generate a UPI QR'],
            ['command' => 'history', 'description' => 'My payments'],
            ['command' => 'help', 'description' => 'How to pay'],
            ['command' => 'cancel', 'description' => 'Cancel current step'],
        ]]);
    }
    return $r;
}
