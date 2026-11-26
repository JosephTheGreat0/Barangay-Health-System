<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../api/middleware/ApiResponse.php';
require_once __DIR__ . '/../api/middleware/ApiAuthenticator.php';
require_once __DIR__ . '/../api/middleware/ApiRateLimiter.php';
require_once __DIR__ . '/../api/middleware/ApiRequestLogger.php';
require_once __DIR__ . '/../api/controllers/HealthController.php';

$GLOBALS['bhims_request_id'] = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095)|16384, random_int(0,16383)|32768, random_int(0,65535), random_int(0,65535), random_int(0,65535));
$started = microtime(true);
$pdo = getDB();
$clientId = null;
$status = 500;
register_shutdown_function(static function () use ($pdo, &$clientId, &$status, $started): void {
    $last = error_get_last();
    if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $status = 500;
    } else {
        $status = http_response_code() ?: $status;
    }
    try {
        ApiRequestLogger::record($pdo, $clientId, $_SERVER['REQUEST_METHOD'] ?? 'GET', parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', $status, (int)((microtime(true) - $started) * 1000));
    } catch (Throwable $logError) {
        error_log('BHIMS API logging failed: ' . $logError->getMessage());
    }
});
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        ApiResponse::error(405, 'METHOD_NOT_ALLOWED', 'This endpoint only accepts GET requests.');
    }
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($path !== '/api/v1/health') {
        ApiResponse::error(404, 'NOT_FOUND', 'The requested API endpoint was not found.');
    }
    $client = ApiAuthenticator::authenticate($pdo);
    $clientId = (int)$client['id'];
    ApiAuthenticator::requireScope($client, 'health:read');
    ApiRateLimiter::enforce($pdo, $clientId, 60);
    $status = 200;
    HealthController::show();
} catch (Throwable $e) {
    error_log('BHIMS API error [' . $GLOBALS['bhims_request_id'] . ']: ' . $e->getMessage());
    $status = 500;
    ApiResponse::error(500, 'INTERNAL_ERROR', 'The API could not complete the request.');
}
