<?php
/** Secrets (bot token, mail password) are stored encrypted with the key in app/config.php. */

function app_key(): string
{
    $c = cfg();
    $k = (string) ($c['app_key'] ?? '');
    return hash('sha256', 'upigram|' . $k, true);
}

function secret_encrypt(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    if (function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct !== false) {
            return 'g1:' . base64_encode($iv . $tag . $ct);
        }
    }
    if (function_exists('sodium_crypto_secretbox')) {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, app_key()));
    }
    return 'p0:' . base64_encode($plain);
}

function secret_decrypt(string $stored): string
{
    if ($stored === '') {
        return '';
    }
    $type = substr($stored, 0, 3);
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false) {
        return '';
    }
    if ($type === 'g1:' && function_exists('openssl_decrypt') && strlen($raw) > 28) {
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        $p = openssl_decrypt($ct, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $p === false ? '' : $p;
    }
    if ($type === 's1:' && function_exists('sodium_crypto_secretbox_open')) {
        $n = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $n, app_key());
        return $p === false ? '' : $p;
    }
    if ($type === 'p0:') {
        return $raw;
    }
    return '';
}
