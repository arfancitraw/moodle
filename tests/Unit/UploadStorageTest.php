<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\UploadStorage;
use PHPUnit\Framework\TestCase;

final class UploadStorageTest extends TestCase
{
    private string $storageDir;
    private string $tempCsv;

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . '/enrol_storage_test_' . bin2hex(random_bytes(4));
        mkdir($this->storageDir, 0775, true);
        $this->tempCsv = $this->storageDir . '/source.csv';
        file_put_contents($this->tempCsv, "email\na@example.com\n");
    }

    protected function tearDown(): void
    {
        $files = glob($this->storageDir . '/*');
        if (is_array($files)) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        @rmdir($this->storageDir);
    }

    public function testStagesResolvesAndMarksTokenApplied(): void
    {
        $storage = new UploadStorage($this->storageDir, 'secret-key');
        $token = $storage->stageFile($this->tempCsv, 'test.csv');

        $resolved = $storage->resolveToken($token);
        self::assertSame('test.csv', $resolved['filename']);
        self::assertFalse($resolved['applied']);

        $storage->markApplied($token);
        $afterApply = $storage->resolveToken($token);
        self::assertTrue($afterApply['applied']);
    }

    public function testRejectsTamperedToken(): void
    {
        $storage = new UploadStorage($this->storageDir, 'secret-key');
        $token = $storage->stageFile($this->tempCsv, 'test.csv');
        $tampered = substr($token, 0, -1) . ($token[-1] === 'a' ? 'b' : 'a');

        $this->expectException(HttpException::class);
        $storage->resolveToken($tampered);
    }
}
