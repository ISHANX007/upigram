<?php
/**
 * UPI link + QR PNG. The QR matrix comes from the bundled chillerlan/php-qrcode
 * 3.4 library (MIT, in /vendor, works on PHP 7.2 to 8.x). The PNG is written here in pure PHP,
 * so the GD extension is not needed.
 */

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

function upi_link(int $amountPaise, string $note, string $upiId, string $payee): string
{
    $q = [
        'pa' => trim($upiId),
        'pn' => trim($payee) !== '' ? trim($payee) : (string) setting('brand_name'),
        'am' => number_format($amountPaise / 100, 2, '.', ''),
        'cu' => 'INR',
    ];
    if ($note !== '') {
        $q['tn'] = $note;
    }
    $parts = [];
    foreach ($q as $k => $v) {
        $parts[] = $k . '=' . str_replace('%40', '@', rawurlencode($v));
    }
    return 'upi://pay?' . implode('&', $parts);
}

/** UPI link for an order, using the account the order was given. */
function order_upi_link(array $order): string
{
    $a = $order['account_id'] ? account_get((int) $order['account_id']) : null;
    if (!$a) {
        return '';
    }
    return upi_link((int) $order['amount'], order_note($order), (string) $a['upi_id'], (string) $a['payee_name']);
}

function order_note(array $order): string
{
    $n = (string) setting('txn_note', 'Order {id}');
    $n = str_replace(['{id}', '{brand}'], [(string) $order['id'], (string) setting('brand_name')], $n);
    // UPI apps dislike odd characters in the note
    $n = preg_replace('/[^A-Za-z0-9 #\-_.]/', '', $n);
    return trim(substr($n, 0, 50));
}

/** @return bool[][] true = dark module, quiet zone included */
function qr_matrix(string $data): array
{
    static $loaded = false;
    if (!$loaded) {
        require_once UPIGRAM_ROOT . '/vendor/autoload.php';
        $loaded = true;
    }
    $opt = new QROptions([
        'eccLevel' => QRCode::ECC_M,
        'version' => QRCode::VERSION_AUTO,
        'addQuietzone' => true,
        'quietzoneSize' => 4,
    ]);
    return (new QRCode($opt))->getMatrix($data)->matrix(true);
}

/** Pure PHP grayscale PNG of a QR code. */
function qr_png(string $data, int $scale = 10): string
{
    $m = qr_matrix($data);
    $n = count($m);
    $raw = '';
    foreach ($m as $row) {
        $line = '';
        foreach ($row as $dark) {
            $line .= str_repeat($dark ? "\x00" : "\xFF", $scale);
        }
        $line = "\x00" . $line; // filter type 0
        $raw .= str_repeat($line, $scale);
    }
    $w = $n * $scale;
    $png = "\x89PNG\r\n\x1a\n";
    $png .= png_chunk('IHDR', pack('NNCCCCC', $w, $w, 8, 0, 0, 0, 0));
    $png .= png_chunk('IDAT', zlib_compress($raw));
    $png .= png_chunk('IEND', '');
    return $png;
}

function png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/** zlib stream; falls back to stored (uncompressed) deflate blocks without ext-zlib. */
function zlib_compress(string $raw): string
{
    if (function_exists('gzcompress')) {
        return gzcompress($raw, 9);
    }
    $out = "\x78\x01";
    $len = strlen($raw);
    $pos = 0;
    do {
        $chunk = substr($raw, $pos, 65535);
        $pos += 65535;
        $final = $pos >= $len ? 1 : 0;
        $l = strlen($chunk);
        $out .= chr($final) . pack('v', $l) . pack('v', $l ^ 0xFFFF) . $chunk;
    } while ($pos < $len);
    // adler32
    $a = 1;
    $b = 0;
    for ($i = 0; $i < $len; $i++) {
        $a = ($a + ord($raw[$i])) % 65521;
        $b = ($b + $a) % 65521;
    }
    return $out . pack('N', ($b << 16) | $a);
}

/**
 * QR "card": brand on top, QR in the middle, the amount in big digits below.
 * Needs GD; without GD it returns the plain QR.
 */
function qr_card_png(string $data, string $amountText, string $topText, string $bottomText): string
{
    if (setting('qr_card') !== '1' || !function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        return qr_png($data);
    }
    $m = qr_matrix($data);
    $n = count($m);
    $scale = max(6, (int) floor(440 / $n));
    $qrW = $n * $scale;
    $pad = 28;
    $W = $qrW + $pad * 2;
    $H = $qrW + 230;
    $im = imagecreatetruecolor($W, $H);
    $white = imagecolorallocate($im, 255, 255, 255);
    $black = imagecolorallocate($im, 17, 17, 17);
    $brand = imagecolorallocate($im, 79, 70, 229);
    $muted = imagecolorallocate($im, 110, 112, 130);
    imagefilledrectangle($im, 0, 0, $W, $H, $white);
    imagefilledrectangle($im, 0, 0, $W, 74, $brand);
    qr_card_text($im, $topText, (int) ($W / 2), 22, 3, $white);
    $y0 = 92;
    foreach ($m as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                imagefilledrectangle($im, $pad + $x * $scale, $y0 + $y * $scale, $pad + ($x + 1) * $scale - 1, $y0 + ($y + 1) * $scale - 1, $black);
            }
        }
    }
    qr_card_text($im, $amountText, (int) ($W / 2), $y0 + $qrW + 14, 5, $black);
    qr_card_text($im, $bottomText, (int) ($W / 2), $y0 + $qrW + 84, 2, $muted);
    ob_start();
    imagepng($im, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($im);
    return $png;
}

/** Centered text, built-in GD font scaled up (no font files needed). */
function qr_card_text($im, string $text, int $cx, int $y, int $zoom, int $color): void
{
    $text = preg_replace('/[^\x20-\x7E]/', '', $text); // GD built-in fonts are ASCII only
    if ($text === '') {
        return;
    }
    $font = 5;
    $fw = imagefontwidth($font) * strlen($text);
    $fh = imagefontheight($font);
    $tmp = imagecreatetruecolor($fw, $fh);
    $bg = imagecolorallocate($tmp, 255, 0, 255);
    imagefilledrectangle($tmp, 0, 0, $fw, $fh, $bg);
    imagecolortransparent($tmp, $bg);
    imagestring($tmp, $font, 0, 0, $text, imagecolorallocate($tmp, ($color >> 16) & 255, ($color >> 8) & 255, $color & 255));
    $w = $fw * $zoom / 2;
    $h = $fh * $zoom / 2;
    imagecopyresized($im, $tmp, (int) ($cx - $w / 2), $y, 0, 0, (int) $w, (int) $h, $fw, $fh);
    imagedestroy($tmp);
}
