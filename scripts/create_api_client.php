<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$name = trim((string)(getenv('BHIMS_API_CLIENT_NAME') ?: ''));
$scopesRaw = trim((string)(getenv('BHIMS_API_CLIENT_SCOPES') ?: 'health:read'));
if ($name === '' || strlen($name) > 120) {
    fwrite(STDERR, "Set BHIMS_API_CLIENT_NAME (1-120 characters).\n"); exit(1);
}
$allowedScopes = ['health:read']; // Add scopes only alongside reviewed, implemented endpoints.
$scopes = array_values(array_unique(array_filter(array_map('trim', explode(',', $scopesRaw)))));
if (!$scopes || array_diff($scopes, $allowedScopes)) {
    fwrite(STDERR, "Only currently implemented scope is health:read.\n"); exit(1);
}
$keyId = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
$secret = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
$token = 'bhims_live_' . $keyId . '.' . $secret;
$hash = password_hash($secret, PASSWORD_DEFAULT);
$pdo = getDB();
$stmt = $pdo->prepare("INSERT INTO api_clients (client_name, key_id, secret_hash, scopes, created_by) VALUES (?, ?, ?, ?, NULL)");
$stmt->execute([$name, $keyId, $hash, json_encode($scopes, JSON_THROW_ON_ERROR)]);
fwrite(STDOUT, "API client created. Copy this token now; it cannot be retrieved later:\n\n" . $token . "\n\nStore it in a secret manager or the integration server's environment.\n");
