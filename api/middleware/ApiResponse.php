<?php
declare(strict_types=1);

final class ApiResponse {
    public static function send(int $status, array $payload): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Request-ID: ' . ($GLOBALS['bhims_request_id'] ?? 'unknown'));
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function error(int $status, string $code, string $message): never {
        self::send($status, ['success' => false, 'error' => ['code' => $code, 'message' => $message], 'request_id' => $GLOBALS['bhims_request_id'] ?? null]);
    }
}
