<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$loadConfig = require dirname(__DIR__) . '/config/config.php';

try {
    $config = $loadConfig();
    $router = new EnrolmentSync\Http\Router($config);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH);
    $router->dispatch($method, is_string($path) ? $path : '/');
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR);
}
