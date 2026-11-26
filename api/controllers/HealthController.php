<?php
declare(strict_types=1);

final class HealthController {
    public static function show(): never {
        ApiResponse::send(200, [
            'success' => true,
            'data' => [
                'service' => 'BHIMS API',
                'version' => 'v1',
                'status' => 'operational',
                'timestamp' => gmdate('c'),
            ],
            'request_id' => $GLOBALS['bhims_request_id'],
        ]);
    }
}
