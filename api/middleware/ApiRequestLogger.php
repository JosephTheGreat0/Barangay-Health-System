<?php
declare(strict_types=1);

final class ApiRequestLogger {
    public static function record(PDO $pdo, ?int $clientId, string $method, string $route, int $status, int $durationMs): void {
        $stmt = $pdo->prepare('INSERT INTO api_request_logs (request_id, client_id, method, route, http_status, duration_ms) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$GLOBALS['bhims_request_id'], $clientId, $method, substr($route, 0, 190), $status, max(0, $durationMs)]);
    }
}
