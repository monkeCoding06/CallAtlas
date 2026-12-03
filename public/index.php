<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

$configPath = getenv('CALLATLAS_CONFIG') ?: '/etc/callatlas/callatlas.ini';

try {
    $api = new CallAtlas\Api(CallAtlas\Config::load($configPath));
    $response = $api->handle($_SERVER);
} catch (Throwable $e) {
    error_log('callatlas: cannot start: ' . $e->getMessage());
    $response = new CallAtlas\Response(500, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], "{\"error\":{\"code\":\"internal_error\",\"message\":\"Something went wrong on our side.\"}}\n");
}

$response->send(($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD');
