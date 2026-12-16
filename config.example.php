<?php
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'bill_digitisation');

// Change this to a long random string before deploying anywhere public.
define('BACKEND_API_KEY', 'change-me-to-a-long-random-string');
define('GEMINI_API_KEY', 'REPLACE_ME__GEMINI_API_KEY');
define('GEMINI_MODEL', 'gemini-2.0-flash');

// Set to true only on your own machine: it shows error details in API responses.
define('Debug_Mode', false);
define('FRONTEND_ORIGIN', 'http://localhost:5180');
define('UPLOAD_MAX_BYTES', 5 * 1024 * 1024);
define('MAX_IMAGES_PER_BILL', 3);
define('TOTALS_TOLERANCE', 1.00);

date_default_timezone_set('Asia/Kolkata');

if (Debug_Mode) {
    error_reporting(E_ALL);
} else {
    error_reporting(E_ERROR | E_PARSE);
}

require_once __DIR__ . '/Core/Database.php';
require_once __DIR__ . '/Core/Response.php';
require_once __DIR__ . '/Core/Auth.php';

$db = new Database();
