<?php
declare(strict_types=1);

class Response
{
    public static function cors(): void
    {
        $origin = FRONTEND_ORIGIN;
        header("Access-Control-Allow-Origin: {$origin}");
        header('Access-Control-Allow-Headers: Content-Type, X-API-KEY');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Max-Age: 86400');
    }

    public static function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function error(string $message, int $status = 400, array $extra = []): void
    {
        self::json(array_merge(['ok' => false, 'error' => $message], $extra), $status);
    }

    public static function ok(array $data = [], int $status = 200): void
    {
        self::json(array_merge(['ok' => true], $data), $status);
    }

    /**
     * Log the real error on the server and send the client a safe message.
     * The exception detail is only included when Debug_Mode is on.
     */
    public static function serverError(Throwable $e, string $publicMessage = 'Something went wrong. Please try again.'): void
    {
        error_log('[bill-digitisation] ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        $extra = (defined('Debug_Mode') && Debug_Mode) ? ['detail' => $e->getMessage()] : [];
        self::error($publicMessage, 500, $extra);
    }
}
