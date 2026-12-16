<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Config\AppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AppConfigTest extends TestCase
{
    public function testLoadsValidConfigurationWithDbPassFallback(): void
    {
        $config = AppConfig::fromEnv([
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASS' => 'secret-pass',
            'INSTITUTION_TZ' => 'Pacific/Auckland',
            'PREVIEW_TOKEN_SECRET' => 'token-secret',
        ]);

        self::assertSame('127.0.0.1', $config->dbHost);
        self::assertSame(5432, $config->dbPort);
        self::assertSame('secret-pass', $config->dbPassword);
        self::assertSame('Pacific/Auckland', $config->institutionTimezone);
    }

    public function testThrowsOnMissingRequiredDbHost(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_HOST');

        AppConfig::fromEnv([
            'DB_PORT' => '5432',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'PREVIEW_TOKEN_SECRET' => 'token-secret',
        ]);
    }

    public function testThrowsOnInvalidTimezone(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('INSTITUTION_TZ');

        AppConfig::fromEnv([
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'INSTITUTION_TZ' => 'Invalid/Zone',
            'PREVIEW_TOKEN_SECRET' => 'token-secret',
        ]);
    }
}
