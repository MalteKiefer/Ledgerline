<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Services\Backup\ArchiveUpload;
use App\Services\Backup\BackupCancelled;
use App\Services\Backup\BucketFilesystem;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use Tests\TestCase;

class BucketStreamingTest extends TestCase
{
    private function bucket(MockHandler $handler): BucketFilesystem
    {
        config(['backup.part_mib' => 5]);

        return new BucketFilesystem(new S3Client([
            'version' => 'latest', 'region' => 'us-east-1', 'credentials' => false,
            'handler' => $handler,
        ]), 'backup-test', 'root');
    }

    public function test_parts_upload_before_the_source_finishes_and_the_stored_bytes_are_hashed(): void
    {
        $handler = new MockHandler;
        $handler->append(new Result(['UploadId' => 'id']));
        $parts = [];
        foreach ([1, 2] as $part) {
            $handler->append(static function (CommandInterface $command) use (&$parts, $part) {
                $parts[] = [$command->getName(), $command['Key'], $command['Body']->getSize()];

                return new Result(['ETag' => 'part'.$part]);
            });
        }
        $handler->append(new Result);
        $chunks = (function () use (&$parts) {
            for ($i = 0; $i < 81; $i++) {
                yield str_repeat('x', 65536);
            }
            $this->assertCount(1, $parts);
            yield 'end';
        })();
        [$size, $hash] = ArchiveUpload::send($this->bucket($handler), 'archive', $chunks, static fn () => null);

        $this->assertSame(81 * 65536 + 3, $size);
        $this->assertSame(hash('sha256', str_repeat('x', $size - 3).'end'), $hash);
        $this->assertSame([['UploadPart', 'root/archive', 5242880], ['UploadPart', 'root/archive', 65539]], $parts);
        $this->assertSame('CompleteMultipartUpload', $handler->getLastCommand()->getName());
    }

    public function test_cancellation_after_a_part_aborts_the_remote_upload(): void
    {
        $handler = new MockHandler;
        $handler->append(new Result(['UploadId' => 'id']), new Result(['ETag' => 'part1']), new Result);
        $chunks = (static function () {
            yield str_repeat('x', 5242881);
            throw new BackupCancelled;
        })();

        try {
            ArchiveUpload::send($this->bucket($handler), 'archive', $chunks, static fn () => null);
            $this->fail('Cancellation was swallowed.');
        } catch (BackupCancelled) {
            $this->assertSame('AbortMultipartUpload', $handler->getLastCommand()->getName());
            $this->assertSame('id', $handler->getLastCommand()['UploadId']);
        }
    }
}
