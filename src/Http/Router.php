<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Config\AppConfig;

/**
 * Minimal HTTP API router skeleton.
 */
final class Router
{
    public function __construct(
        private readonly AppConfig $config,
    ) {
    }

    /**
     * Dispatch the current HTTP request and emit a JSON response.
     */
    public function dispatch(string $method, string $uriPath): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');

        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        if ($method === 'GET' && $uriPath === '/health') {
            http_response_code(200);
            echo json_encode([
                'status' => 'ok',
                'timezone' => $this->config->institutionTimezone,
            ], JSON_THROW_ON_ERROR);
            return;
        }

        http_response_code(404);
        echo json_encode(['error' => 'Not found'], JSON_THROW_ON_ERROR);
    }
}
