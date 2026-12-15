<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';
Response::cors();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$geminiConfigured = GEMINI_API_KEY !== '' && !str_starts_with(GEMINI_API_KEY, 'REPLACE_ME');
$dbOk = false;
try {
    $db->pdo()->query('SELECT 1');
    $dbOk = true;
} catch (Throwable $e) {
    $dbOk = false;
}

Response::ok([
    'service' => 'bill-digitisation',
    'db' => $dbOk,
    'gemini_configured' => $geminiConfigured,
]);
