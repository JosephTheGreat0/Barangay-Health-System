<?php
declare(strict_types=1);

final class ApiAuthenticator {
    public static function authenticate(PDO $pdo): array {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+bhims_live_([A-Za-z0-9_-]{8,32})\.([A-Za-z0-9_-]{32,128})$/', $header, $m)) {
            ApiResponse::error(401, 'UNAUTHORIZED', 'A valid BHIMS API bearer token is required.');
        }
        $stmt = $pdo->prepare("SELECT * FROM api_clients WHERE key_id = ? AND status = 'active' AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1");
        $stmt->execute([$m[1]]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$client || !password_verify($m[2], $client['secret_hash'])) {
            ApiResponse::error(401, 'UNAUTHORIZED', 'The API credential is invalid or revoked.');
        }
        $scopes = json_decode((string)$client['scopes'], true);
        $client['scopes'] = is_array($scopes) ? $scopes : [];
        $pdo->prepare('UPDATE api_clients SET last_used_at = NOW() WHERE id = ?')->execute([$client['id']]);
        return $client;
    }

    public static function requireScope(array $client, string $scope): void {
        if (!in_array($scope, $client['scopes'], true)) {
            ApiResponse::error(403, 'INSUFFICIENT_SCOPE', 'This API client is not authorized for this operation.');
        }
    }
}
