<?php
/**
 * Upigram - core bootstrap
 * Works on PHP 7.3+ with pdo_sqlite. No Composer needed on the server.
 */

if (defined('UPIGRAM_ROOT')) {
    return;
}
define('UPIGRAM_ROOT', dirname(__DIR__));
define('UPIGRAM_APP', __DIR__);
define('UPIGRAM_VERSION', '1.0.0');

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once UPIGRAM_APP . '/helpers.php';
require_once UPIGRAM_APP . '/db.php';
require_once UPIGRAM_APP . '/crypto.php';
require_once UPIGRAM_APP . '/settings.php';
require_once UPIGRAM_APP . '/http.php';
require_once UPIGRAM_APP . '/telegram.php';
require_once UPIGRAM_APP . '/qr.php';
require_once UPIGRAM_APP . '/mime.php';
require_once UPIGRAM_APP . '/imap.php';
require_once UPIGRAM_APP . '/accounts.php';
require_once UPIGRAM_APP . '/payments.php';
require_once UPIGRAM_APP . '/presets.php';
require_once UPIGRAM_APP . '/wallet.php';
require_once UPIGRAM_APP . '/bot.php';

if (is_installed()) {
    $tz = setting('timezone', 'Asia/Kolkata');
    if (!@date_default_timezone_set($tz)) {
        date_default_timezone_set('Asia/Kolkata');
    }
} else {
    date_default_timezone_set('Asia/Kolkata');
}
