<?php

declare(strict_types=1);

use EnrolmentSync\Config\AppConfig;

/**
 * Load environment variables from a local .env file (without overriding existing env vars)
 * and return a validated AppConfig instance.
 */
return static function (?string $envFilePath = null): AppConfig {
    $path = $envFilePath ?? dirname(__DIR__) . '/.env';

    if (is_file($path) && is_readable($path)) {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines !== false) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                $separatorPos = strpos($trimmed, '=');
                if ($separatorPos === false) {
                    continue;
                }

                $key = trim(substr($trimmed, 0, $separatorPos));
                $value = trim(substr($trimmed, $separatorPos + 1));

                if ($key === '') {
                    continue;
                }

                if (
                    (str_starts_with($value, '"') && str_ends_with($value, '"'))
                    || (str_starts_with($value, "'") && str_ends_with($value, "'"))
                ) {
                    $value = substr($value, 1, -1);
                }

                // Preserve process-level environment variables (e.g. Docker Compose / CI overrides).
                if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                    putenv(sprintf('%s=%s', $key, $value));
                    $_ENV[$key] = $value;
                }
            }
        }
    }

    return AppConfig::fromEnv();
};
