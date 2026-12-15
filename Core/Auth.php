<?php
declare(strict_types=1);

class Auth
{
    public static function requireApiKey(): void
    {
        $key = $_SERVER['HTTP_X_API_KEY'] ?? '';
        if (!hash_equals(BACKEND_API_KEY, $key)) {
            Response::error('Unauthorized', 401);
        }
    }
}
