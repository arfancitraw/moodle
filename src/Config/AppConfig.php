<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

use DateTimeZone;
use Exception;
use RuntimeException;

/**
 * Immutable application configuration loaded and validated from environment variables.
 */
final readonly class AppConfig
{
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public string $institutionTimezone,
        public string $previewTokenSecret,
    ) {
        if ($this->dbHost === '') {
            throw new RuntimeException('Configuration error: DB_HOST must be a non-empty string.');
        }

        if ($this->dbPort < 1 || $this->dbPort > 65535) {
            throw new RuntimeException('Configuration error: DB_PORT must be between 1 and 65535.');
        }

        if ($this->dbName === '') {
            throw new RuntimeException('Configuration error: DB_NAME must be a non-empty string.');
        }

        if ($this->dbUser === '') {
            throw new RuntimeException('Configuration error: DB_USER must be a non-empty string.');
        }

        if ($this->dbPassword === '') {
            throw new RuntimeException('Configuration error: DB_PASSWORD (or DB_PASS) must be a non-empty string.');
        }

        if ($this->institutionTimezone === '') {
            throw new RuntimeException('Configuration error: INSTITUTION_TZ must be a non-empty IANA timezone.');
        }

        try {
            new DateTimeZone($this->institutionTimezone);
        } catch (Exception $e) {
            throw new RuntimeException(
                sprintf('Configuration error: invalid INSTITUTION_TZ "%s".', $this->institutionTimezone),
                0,
                $e
            );
        }

        if ($this->previewTokenSecret === '') {
            throw new RuntimeException('Configuration error: PREVIEW_TOKEN_SECRET must be a non-empty string.');
        }
    }

    /**
     * Build and validate configuration from an explicit map or process environment.
     *
     * @param array<string, string>|null $env Optional key-value override for testing.
     */
    public static function fromEnv(?array $env = null): self
    {
        $read = static function (string $key) use ($env): ?string {
            if ($env !== null) {
                return isset($env[$key]) ? trim($env[$key]) : null;
            }

            $value = getenv($key);
            if ($value !== false) {
                return trim($value);
            }

            if (isset($_ENV[$key]) && is_string($_ENV[$key])) {
                return trim($_ENV[$key]);
            }

            return null;
        };

        $dbHost = $read('DB_HOST') ?? '';
        $dbPortRaw = $read('DB_PORT') ?? '5432';
        if ($dbPortRaw === '' || !ctype_digit($dbPortRaw)) {
            throw new RuntimeException(sprintf('Configuration error: DB_PORT must be an integer, got "%s".', $dbPortRaw));
        }

        $dbName = $read('DB_NAME') ?? '';
        $dbUser = $read('DB_USER') ?? '';
        $dbPassword = $read('DB_PASSWORD') ?? $read('DB_PASS') ?? '';
        $institutionTz = $read('INSTITUTION_TZ');
        if ($institutionTz === null || $institutionTz === '') {
            $institutionTz = 'Pacific/Auckland';
        }
        $previewTokenSecret = $read('PREVIEW_TOKEN_SECRET') ?? '';

        return new self(
            dbHost: $dbHost,
            dbPort: (int) $dbPortRaw,
            dbName: $dbName,
            dbUser: $dbUser,
            dbPassword: $dbPassword,
            institutionTimezone: $institutionTz,
            previewTokenSecret: $previewTokenSecret,
        );
    }

    /**
     * Return the configured institution timezone as a DateTimeZone instance.
     */
    public function getInstitutionDateTimeZone(): DateTimeZone
    {
        return new DateTimeZone($this->institutionTimezone);
    }
}
