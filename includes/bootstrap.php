<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_start();
}

// Bezpečnostní hlavičky i z PHP – fungují, i když hosting nemá mod_headers (.htaccess je nastaví stejně pro statické soubory)
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    if ($https) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    // 'unsafe-inline' kvůli inline skriptům/handlerům (GA, admin) a style atributům
    header('Content-Security-Policy: ' . implode('; ', [
        "default-src 'self'",
        "script-src 'self' 'unsafe-inline' https://www.googletagmanager.com https://www.google.com https://www.gstatic.com https://cdnjs.cloudflare.com",
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
        "font-src 'self' https://fonts.gstatic.com data:",
        "img-src 'self' data: blob: https:",
        "connect-src 'self' https://www.google.com https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com",
        "frame-src 'self' https://www.google.com https://recaptcha.google.com https://www.openstreetmap.org",
        "object-src 'none'", "base-uri 'self'", "form-action 'self'", "frame-ancestors 'self'", 'upgrade-insecure-requests',
    ]));
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), magnetometer=(), gyroscope=(), accelerometer=(), browsing-topics=()');
}

$CONFIG = require __DIR__ . '/../config.php';

// Základní URL webu (podpora umístění v podadresáři)
if ($CONFIG['base_url'] !== null) {
    define('BASE_URL', rtrim($CONFIG['base_url'], '/'));
} else {
    $docRoot = str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $root    = str_replace('\\', '/', (string) realpath(__DIR__ . '/..'));
    $base    = ($docRoot !== '' && stripos($root, $docRoot) === 0) ? substr($root, strlen($docRoot)) : '';
    // Hosting typu Vedos (/www/domains/<doména>/ + interní rewrite): adresa v prohlížeči podadresář neobsahuje
    $reqUri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($base !== '' && PHP_SAPI !== 'cli' && stripos($reqUri, rtrim($base, '/') . '/') !== 0 && strcasecmp($reqUri, $base) !== 0) {
        $base = '';
    }
    define('BASE_URL', rtrim($base, '/'));
}

define('ROOT_DIR', dirname(__DIR__));
define('UPLOAD_DIR', ROOT_DIR . '/uploads');

// Nedostupná databáze → srozumitelná chybová stránka místo fatální chyby
set_exception_handler(function (Throwable $ex) {
    error_log((string) $ex);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }
    $db = $ex instanceof PDOException;
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . ($db ? 'Chyba databáze' : 'Chyba') . '</title><link rel="stylesheet" href="' . BASE_URL . '/assets/css/error.css?v=1"><p>'
       . ($db ? 'Nepodařilo se připojit k databázi. Zkontrolujte nastavení v <code>config.php</code> a import <code>database/schema.sql</code>.'
              : 'Omlouváme se, došlo k chybě. Zkuste to prosím později.')
       . '</p>';
});

require __DIR__ . '/db.php';
require __DIR__ . '/functions.php';
require __DIR__ . '/schema.php';
require __DIR__ . '/icons.php';
require __DIR__ . '/customer.php';
require __DIR__ . '/facebook.php';
require __DIR__ . '/invoice.php';
require __DIR__ . '/recaptcha.php';
require __DIR__ . '/mailer.php';
require __DIR__ . '/mail-template.php';
require __DIR__ . '/inquiry-files.php';
require __DIR__ . '/migrate.php';

// Po nahrání nové verze doplní chybějící tabulky / texty (jednou, pak už jen porovná číslo verze)
if (PHP_SAPI !== 'cli' || getenv('BS_MIGRATE')) db_migrate();
