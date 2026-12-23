<?php
require __DIR__ . '/_inc.php';
$me = require_admin();
$a = account_get((int) ($_GET['id'] ?? 0));
if (!$a) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/png');
header('Cache-Control: no-store');
echo qr_png(upi_link(100, 'Test', (string) $a['upi_id'], (string) $a['payee_name']), 6);
