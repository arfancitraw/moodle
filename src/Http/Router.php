<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Config\AppConfig;
use Throwable;

/**
 * Lightweight HTTP API router for Enrolment Sync endpoints.
 */
final class Router
{
    private readonly ImportController $controller;

    public function __construct(
        private readonly AppConfig $config,
        ?ImportController $controller = null,
        ?string $storageDir = null,
    ) {
        if ($controller !== null) {
            $this->controller = $controller;
        } else {
            $dir = $storageDir ?? dirname(__DIR__, 2) . '/storage/tmp';
            $storage = new UploadStorage($dir, $this->config->previewTokenSecret);
            $this->controller = new ImportController($this->config, $storage);
        }
    }

    /**
     * Dispatch the current HTTP request and emit a JSON or CSV response.
     */
    public function dispatch(string $method, string $uriPath): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-Sync-Client-Rev');

        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        try {
            if ($method === 'GET' && ($uriPath === '/api/health' || $uriPath === '/health')) {
                $this->jsonResponse(200, $this->controller->health());
                return;
            }

            if ($method === 'POST' && $uriPath === '/api/imports/preview') {
                $this->jsonResponse(200, $this->controller->preview($_FILES));
                return;
            }

            if ($method === 'POST' && $uriPath === '/api/imports/apply') {
                $rawBody = file_get_contents('php://input');
                $this->jsonResponse(200, $this->controller->apply($rawBody !== false ? $rawBody : ''));
                return;
            }

            if ($method === 'GET' && preg_match('#^/api/imports/([^/]+)/rejects\.csv$#', $uriPath, $matches) === 1) {
                $this->controller->downloadRejects(urldecode($matches[1]));
                return;
            }

            $this->jsonResponse(404, ['error' => 'Not found']);
        } catch (HttpException $e) {
            $this->jsonResponse($e->statusCode, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $this->jsonResponse(500, ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
