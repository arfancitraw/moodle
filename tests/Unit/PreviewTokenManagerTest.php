<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Mcp\PreviewTokenManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PreviewTokenManagerTest extends TestCase
{
    private string $fileA;
    private string $fileB;

    protected function setUp(): void
    {
        $a = tempnam(sys_get_temp_dir(), 'mcp_a_');
        $b = tempnam(sys_get_temp_dir(), 'mcp_b_');
        self::assertIsString($a);
        self::assertIsString($b);
        $this->fileA = $a;
        $this->fileB = $b;
        file_put_contents($this->fileA, "email\na@example.com\n");
        file_put_contents($this->fileB, "email\nb@example.com\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->fileA);
        @unlink($this->fileB);
    }

    public function testIssuesAndVerifiesValidToken(): void
    {
        $manager = new PreviewTokenManager('test-secret');
        $token = $manager->issue($this->fileA);

        $manager->verify($token, $this->fileA);
        $this->addToAssertionCount(1);
    }

    public function testRejectsTokenIssuedForDifferentFile(): void
    {
        $manager = new PreviewTokenManager('test-secret');
        $token = $manager->issue($this->fileA);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('different file');
        $manager->verify($token, $this->fileB);
    }

    public function testRejectsTokenWhenFileContentIsModifiedAfterPreview(): void
    {
        $manager = new PreviewTokenManager('test-secret');
        $token = $manager->issue($this->fileA);

        file_put_contents($this->fileA, "email\nmodified@example.com\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed since preview_import');
        $manager->verify($token, $this->fileA);
    }

    public function testRejectsForgedAndExpiredTokens(): void
    {
        $now = 1_700_000_000;
        $manager = new PreviewTokenManager('test-secret', 60, static function () use (&$now): int {
            return $now;
        });

        $token = $manager->issue($this->fileA);

        $forged = substr($token, 0, -1) . ($token[-1] === '0' ? '1' : '0');
        try {
            $manager->verify($forged, $this->fileA);
            self::fail('Expected forged token to be rejected.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('signature', $e->getMessage());
        }

        $now += 61;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expired');
        $manager->verify($token, $this->fileA);
    }
}
