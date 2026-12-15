<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

Response::cors();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

Auth::requireApiKey();

require_once dirname(__DIR__) . '/Core/BillService.php';
require_once dirname(__DIR__) . '/Core/Gemini.php';
