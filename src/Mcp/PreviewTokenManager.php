<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use Closure;
use RuntimeException;

/**
 * Issues and verifies stateless HMAC-SHA256 preview tokens bound to canonical path and SHA-256 content hash.
 */
final class PreviewTokenManager
{
    /**
     * @param Closure(): int|null $clock Optional Unix timestamp clock for deterministic testing.
     */
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 1800,
        private readonly ?Closure $clock = null,
    ) {
        if ($this->secret === '') {
            throw new RuntimeException('Preview token secret must be non-empty.');
        }
    }

    /**
     * Issue a signed preview token for the exact canonical path and current SHA-256 content of a CSV file.
     */
    public function issue(string $filePath): string
    {
        $realPath = $this->resolveReadableRealPath($filePath);
        $fileHash = hash_file('sha256', $realPath);
        if ($fileHash === false) {
            throw new RuntimeException(sprintf('Failed to compute SHA-256 hash for file: %s', $filePath));
        }

        $payload = [
            'v' => 1,
            'path' => $realPath,
            'hash' => $fileHash,
            'iat' => $this->now(),
            'nonce' => bin2hex(random_bytes(8)),
        ];

        $encodedPayload = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $encodedPayload, $this->secret);

        return $encodedPayload . '.' . $signature;
    }

    /**
     * Verify that a preview token is authentic, unexpired, and matches the file's canonical path and current hash.
     */
    public function verify(string $token, string $filePath): void
    {
        $trimmedToken = trim($token);
        if ($trimmedToken === '') {
            throw new RuntimeException('preview_token is required; run preview_import first.');
        }

        $parts = explode('.', $trimmedToken, 2);
        if (count($parts) !== 2) {
            throw new RuntimeException('Invalid preview_token format.');
        }

        [$encodedPayload, $signature] = $parts;
        if (preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            throw new RuntimeException('Invalid preview_token signature format.');
        }

        $expectedSignature = hash_hmac('sha256', $encodedPayload, $this->secret);
        if (!hash_equals($expectedSignature, $signature)) {
            throw new RuntimeException('Invalid preview_token signature.');
        }

        $decodedJson = $this->base64UrlDecode($encodedPayload);
        $payload = json_decode($decodedJson, true);
        if (
            !is_array($payload)
            || ($payload['v'] ?? null) !== 1
            || !is_string($payload['path'] ?? null)
            || !is_string($payload['hash'] ?? null)
            || !is_int($payload['iat'] ?? null)
        ) {
            throw new RuntimeException('Malformed preview_token payload.');
        }

        $now = $this->now();
        $issuedAt = $payload['iat'];
        if ($issuedAt > ($now + 60) || ($now - $issuedAt) > $this->ttlSeconds) {
            throw new RuntimeException('preview_token has expired; run preview_import again.');
        }

        $realPath = $this->resolveReadableRealPath($filePath);
        if (!hash_equals($payload['path'], $realPath)) {
            throw new RuntimeException('preview_token was issued for a different file path.');
        }

        $currentHash = hash_file('sha256', $realPath);
        if ($currentHash === false || !hash_equals($payload['hash'], $currentHash)) {
            throw new RuntimeException('Target file has changed since preview_import ran; run preview_import again.');
        }
    }

    private function resolveReadableRealPath(string $filePath): string
    {
        $realPath = realpath($filePath);
        if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
            throw new RuntimeException(sprintf('CSV file is missing or unreadable: %s', $filePath));
        }

        return $realPath;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $padded = strtr($data, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new RuntimeException('Failed to decode preview_token payload.');
        }

        return $decoded;
    }
}
