<?php
declare(strict_types=1);

final class ApiRateLimiter {
    public static function enforce(PDO $pdo, int $clientId, int $limit = 60): void {
        // Fixed one-minute window. Atomic upsert prevents concurrent requests bypassing the limit.
        $window = date('Y-m-d H:i:00');
        $stmt = $pdo->prepare('INSERT INTO api_rate_limits (client_id, window_start, request_count) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE request_count = request_count + 1');
        $stmt->execute([$clientId, $window]);
        $read = $pdo->prepare('SELECT request_count FROM api_rate_limits WHERE client_id = ? AND window_start = ?');
        $read->execute([$clientId, $window]);
        if ((int)$read->fetchColumn() > $limit) {
            header('Retry-After: 60');
            ApiResponse::error(429, 'RATE_LIMITED', 'Request limit exceeded. Try again in one minute.');
        }
        // Opportunistic cleanup; keep only recent windows.
        $pdo->exec('DELETE FROM api_rate_limits WHERE window_start < (NOW() - INTERVAL 2 DAY)');
    }
}
