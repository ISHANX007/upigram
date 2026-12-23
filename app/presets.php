<?php
/**
 * Mail format presets. Each file in presets/*.json tells Upigram how to read the
 * "payment received" mail of one UPI app or bank. Add your own: see presets/README.md.
 */

function preset_keys(): array
{
    return ['allowed_senders', 'trusted_authserv', 'regex_must', 'regex_amount', 'regex_utr', 'regex_payer', 'regex_txn'];
}

/** @return array<string,array> slug => preset (only valid files) */
function presets_list(): array
{
    $out = [];
    foreach (glob(UPIGRAM_ROOT . '/presets/*.json') ?: [] as $file) {
        $slug = basename($file, '.json');
        if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,40}$/', $slug) || $slug === 'template') {
            continue;
        }
        $p = preset_load($file);
        if ($p !== null) {
            $out[$slug] = $p;
        }
    }
    ksort($out);
    return $out;
}

function preset_load(string $file): ?array
{
    $raw = @file_get_contents($file, false, null, 0, 65536);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || !isset($j['name'], $j['allowed_senders'], $j['regex_must'], $j['regex_amount'])) {
        return null;
    }
    $p = [
        'name' => mb_substr_safe((string) $j['name'], 0, 60),
        'description' => mb_substr_safe((string) ($j['description'] ?? ''), 0, 300),
        'verified' => !empty($j['verified']),
    ];
    foreach (preset_keys() as $k) {
        if (!isset($j[$k])) {
            continue;
        }
        $v = trim((string) $j[$k]);
        if (strpos($k, 'regex_') === 0 && $v !== '' && !regex_valid($v)) {
            return null;
        }
        $p[$k] = $v;
    }
    // a preset may never trust a public mail service as the sender
    foreach (csv_list(strtolower($p['allowed_senders'])) as $s) {
        $d = strpos($s, '@') !== false ? email_domain($s) : $s;
        if ($d === '' || in_array($d, public_mail_domains(), true)) {
            return null;
        }
    }
    return $p;
}

function public_mail_domains(): array
{
    return ['gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.in', 'outlook.com', 'hotmail.com', 'live.com', 'icloud.com', 'me.com', 'rediffmail.com', 'proton.me', 'protonmail.com', 'zoho.com', 'aol.com', 'gmx.com', 'mail.com', 'yandex.com'];
}

/** Copy a preset into the settings. Keys the preset leaves out go back to their defaults. */
function preset_apply(string $slug): bool
{
    $all = presets_list();
    if (!isset($all[$slug])) {
        return false;
    }
    $p = $all[$slug];
    $d = settings_defaults();
    $save = ['mail_preset' => $slug];
    foreach (preset_keys() as $k) {
        $save[$k] = array_key_exists($k, $p) ? $p[$k] : $d[$k];
    }
    $save['allowed_senders'] = implode(', ', csv_list(strtolower($save['allowed_senders'])));
    set_settings($save);
    return true;
}
