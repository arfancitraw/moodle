<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * Manages staged CSV uploads, HMAC-signed import tokens, applied-state tracking, and TTL cleanup.
 */
final class UploadStorage
{
    public function __construct(
        private readonly string $storageDir,
        private readonly string $secret,
        private readonly int $ttlSeconds = 7200,
    ) {
        if (!is_dir($this->storageDir) && !mkdir($this->storageDir, 0775, true) && !is_dir($this->storageDir)) {
            throw new HttpException(500, sprintf('Unable to create upload staging directory: %s', $this->storageDir));
        }
    }

    /**
     * Stage a temporary CSV file and return an HMAC-signed import token.
     */
    public function stageFile(string $sourcePath, string $originalFilename): string
    {
        $this->purgeExpired();

        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new HttpException(400, 'Uploaded CSV file could not be read.');
        }

        $id = bin2hex(random_bytes(16));
        $csvPath = $this->csvPath($id);
        $metaPath = $this->metaPath($id);

        if (!copy($sourcePath, $csvPath)) {
            throw new HttpException(500, 'Failed to stage uploaded CSV file.');
        }

        $sha256 = hash_file('sha256', $csvPath);
        if ($sha256 === false) {
            @unlink($csvPath);
            throw new HttpException(500, 'Failed to hash staged CSV file.');
        }

        $meta = [
            'id' => $id,
            'filename' => basename($originalFilename),
            'sha256' => $sha256,
            'created_at' => time(),
            'applied' => false,
        ];

        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);

        return $this->signToken($id, $sha256);
    }

    /**
     * Verify a signed import token and return its staged file metadata.
     *
     * @return array{id: string, path: string, filename: string, sha256: string, applied: bool}
     */
    public function resolveToken(string $token): array
    {
        $parts = explode('.', trim($token), 2);
        if (count($parts) !== 2) {
            throw new HttpException(404, 'Invalid or unknown import token.');
        }

        [$id, $signature] = $parts;
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            throw new HttpException(404, 'Invalid or unknown import token.');
        }

        $csvPath = $this->csvPath($id);
        $metaPath = $this->metaPath($id);
        if (!is_file($csvPath) || !is_file($metaPath)) {
            throw new HttpException(404, 'Import token has expired or does not exist.');
        }

        $metaRaw = file_get_contents($metaPath);
        if ($metaRaw === false) {
            throw new HttpException(404, 'Import token metadata could not be read.');
        }

        $meta = json_decode($metaRaw, true);
        if (!is_array($meta) || !isset($meta['sha256'], $meta['created_at'])) {
            throw new HttpException(404, 'Import token metadata is corrupted.');
        }

        if (((int) $meta['created_at'] + $this->ttlSeconds) < time()) {
            @unlink($csvPath);
            @unlink($metaPath);
            throw new HttpException(404, 'Import token has expired.');
        }

        $expectedSig = hash_hmac('sha256', $id . '|' . (string) $meta['sha256'], $this->secret);
        if (!hash_equals($expectedSig, $signature)) {
            throw new HttpException(404, 'Invalid import token signature.');
        }

        $actualHash = hash_file('sha256', $csvPath);
        if ($actualHash === false || !hash_equals((string) $meta['sha256'], $actualHash)) {
            throw new HttpException(404, 'Staged CSV integrity check failed.');
        }

        return [
            'id' => $id,
            'path' => $csvPath,
            'filename' => (string) ($meta['filename'] ?? 'upload.csv'),
            'sha256' => (string) $meta['sha256'],
            'applied' => (bool) ($meta['applied'] ?? false),
        ];
    }

    /**
     * Mark a staged import token as applied to prevent duplicate submissions.
     */
    public function markApplied(string $token): void
    {
        $resolved = $this->resolveToken($token);
        $metaPath = $this->metaPath($resolved['id']);
        $metaRaw = file_get_contents($metaPath);
        if ($metaRaw === false) {
            return;
        }

        $meta = json_decode($metaRaw, true);
        if (!is_array($meta)) {
            return;
        }

        $meta['applied'] = true;
        $meta['applied_at'] = time();
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    public function purgeExpired(): void
    {
        $files = glob($this->storageDir . '/*.meta.json');
        if ($files === false) {
            return;
        }

        $now = time();
        foreach ($files as $metaPath) {
            $raw = @file_get_contents($metaPath);
            $meta = is_string($raw) ? json_decode($raw, true) : null;
            $createdAt = is_array($meta) ? (int) ($meta['created_at'] ?? 0) : 0;

            if ($createdAt === 0 || ($createdAt + $this->ttlSeconds) < $now) {
                $id = basename($metaPath, '.meta.json');
                @unlink($metaPath);
                @unlink($this->csvPath($id));
            }
        }
    }

    private function signToken(string $id, string $sha256): string
    {
        $sig = hash_hmac('sha256', $id . '|' . $sha256, $this->secret);
        return $id . '.' . $sig;
    }

    private function csvPath(string $id): string
    {
        return $this->storageDir . '/' . $id . '.csv';
    }

    private function metaPath(string $id): string
    {
        return $this->storageDir . '/' . $id . '.meta.json';
    }
}
