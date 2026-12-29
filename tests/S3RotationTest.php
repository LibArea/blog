<?php

declare(strict_types=1);

use App\Services\Backup\S3Storage;
use PHPUnit\Framework\TestCase;

/**
 * Ротация в S3-хранилище: свежий архив не удаляется, старые копии уходят
 * сверх лимита keep − 1, одинаковые даты упорядочиваются стабильно.
 */
final class S3RotationTest extends TestCase
{
    /** @param array<int, array{key:string,lastModified:int,size:int}> $objects */
    private function objects(int $count, int $time = 1000): array
    {
        $list = [];
        for ($i = 1; $i <= $count; $i++) {
            $list[] = [
                'key' => 'prefix/backup-20260101-100000-' . $i . '.tar.gz',
                'lastModified' => $time,
                'size' => 10,
            ];
        }

        return $list;
    }

    public function testFreshArchiveIsNeverDeletedAtKeepOne(): void
    {
        $fresh = 'prefix/backup-20260101-100000.tar.gz';
        $objects = array_merge($this->objects(1, 2000), [['key' => $fresh, 'lastModified' => 1000, 'size' => 10]]);

        $excess = S3Storage::excessKeys($objects, $fresh, 1);

        $this->assertSame(['prefix/backup-20260101-100000-1.tar.gz'], $excess);
    }

    public function testKeepsNewestAndDeletesOnlyExcess(): void
    {
        $fresh = 'prefix/backup-20260101-100000.tar.gz';
        $objects = [['key' => $fresh, 'lastModified' => 1000, 'size' => 10]];
        for ($i = 1; $i <= 7; $i++) {
            $objects[] = [
                'key' => 'prefix/backup-20260101-100000-' . $i . '.tar.gz',
                'lastModified' => 1000 + $i,
                'size' => 10,
            ];
        }

        $excess = S3Storage::excessKeys($objects, $fresh, 7);

        $this->assertSame(['prefix/backup-20260101-100000-1.tar.gz'], $excess);
        $this->assertNotContains($fresh, $excess);
    }

    public function testEqualTimestampsUseSuffixTieBreaker(): void
    {
        $fresh = 'prefix/backup-20260101-100000.tar.gz';
        $objects = [
            ['key' => $fresh, 'lastModified' => 1000, 'size' => 10],
            ['key' => 'prefix/backup-20260101-100000-2.tar.gz', 'lastModified' => 1000, 'size' => 10],
            ['key' => 'prefix/backup-20260101-100000-3.tar.gz', 'lastModified' => 1000, 'size' => 10],
        ];

        $excess = S3Storage::excessKeys($objects, $fresh, 2);

        $this->assertSame(['prefix/backup-20260101-100000-2.tar.gz'], $excess);
        $this->assertNotContains($fresh, $excess);
        $this->assertNotContains('prefix/backup-20260101-100000-3.tar.gz', $excess);
    }

    public function testNestedObjectsWithSameBasenameAreNotRotationCandidates(): void
    {
        $fresh = 'snap/backup-X.tar.gz';
        $objects = [
            ['key' => $fresh, 'lastModified' => 1000, 'size' => 10],
            ['key' => 'snap/old/backup-X.tar.gz', 'lastModified' => 500, 'size' => 10],
            ['key' => 'snap/backup-old.tar.gz', 'lastModified' => 2000, 'size' => 10],
        ];

        $excess = S3Storage::excessKeys($objects, $fresh, 1);

        $this->assertSame(['snap/backup-old.tar.gz'], $excess);
        $this->assertNotContains($fresh, $excess);
        $this->assertNotContains('snap/old/backup-X.tar.gz', $excess);
    }

    public function testRotationOnlyUsesDirectChildrenOfCurrentKeyDirectory(): void
    {
        $fresh = 'snap/2026/backup-X.tar.gz';
        $objects = [
            ['key' => $fresh, 'lastModified' => 1000, 'size' => 10],
            ['key' => 'snap/backup-old.tar.gz', 'lastModified' => 500, 'size' => 10],
            ['key' => 'snap/2026/backup-old.tar.gz', 'lastModified' => 600, 'size' => 10],
        ];

        $excess = S3Storage::excessKeys($objects, $fresh, 1);

        $this->assertSame(['snap/2026/backup-old.tar.gz'], $excess);
        $this->assertNotContains($fresh, $excess);
        $this->assertNotContains('snap/backup-old.tar.gz', $excess);
    }
}
