<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\TicketFilesAttachmentService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TicketFilesAttachmentServiceTest extends TestCase
{
    private function makeService(IRootFolder $root): TicketFilesAttachmentService
    {
        return $this->makeServiceWithUpload($root)[0];
    }

    /** @return array{0:TicketFilesAttachmentService,1:AttachmentUploadService&\PHPUnit\Framework\MockObject\MockObject} */
    private function makeServiceWithUpload(IRootFolder $root, ?\OCA\Ticketcheck\Service\TicketService $ticketService = null): array
    {
        $upload = $this->createMock(AttachmentUploadService::class);
        $upload->method('getMaxUploadBytes')->willReturn(10 * 1024 * 1024);
        $upload->method('isFileNameAndSizePotentiallyAllowed')->willReturnCallback(
            static fn(string $name, int $size): bool => $size <= 10 * 1024 * 1024 && str_ends_with(strtolower($name), '.pdf')
        );
        $upload->method('validateUploadedFile')->willReturnCallback(
            static fn(array $file): array => [
                'success' => true,
                'mimeType' => 'application/pdf',
                'originalName' => (string)($file['name'] ?? 'attachment'),
            ]
        );
        $safe = $this->createMock(SafeFilenameService::class);
        $logger = $this->createMock(LoggerInterface::class);
        return [new TicketFilesAttachmentService($root, $upload, $safe, $logger, $ticketService), $upload];
    }

    public function testListDirectoryRejectsPathTraversal(): void
    {
        $root = $this->createMock(IRootFolder::class);
        $userFolder = $this->createMock(Folder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($userFolder);
        $svc = $this->makeService($root);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('files_attach_invalid_path');
        $svc->listDirectory('alice', '../secrets');
    }

    public function testListDirectoryReturnsCompanionWireShapeAndFiltersFiles(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getName')->willReturn('report.pdf');
        $file->method('getPath')->willReturn('/alice/files/report.pdf');
        $file->method('getSize')->willReturn(123);
        $file->method('getMimeType')->willReturn('application/pdf');
        $file->method('getId')->willReturn(123);

        $blocked = $this->createMock(File::class);
        $blocked->method('getName')->willReturn('payload.exe');
        $blocked->method('getPath')->willReturn('/alice/files/payload.exe');
        $blocked->method('getSize')->willReturn(10);
        $blocked->method('getMimeType')->willReturn('application/octet-stream');
        $blocked->method('getId')->willReturn(124);

        $dir = $this->createMock(Folder::class);
        $dir->method('getName')->willReturn('docs');
        $dir->method('getPath')->willReturn('/alice/files/docs');

        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getPath')->willReturn('/alice/files');
        $userFolder->method('getDirectoryListing')->willReturn([$file, $blocked, $dir]);

        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($userFolder);

        $svc = $this->makeService($root);
        $result = $svc->listDirectory('alice', '');
        $this->assertSame('', $result['path']);
        $this->assertNull($result['parent']);
        $this->assertSame([['name' => 'docs', 'path' => 'docs']], $result['folders']);
        $this->assertCount(1, $result['files']);
        $this->assertSame(123, $result['files'][0]['id']);
        $this->assertSame('report.pdf', $result['files'][0]['name']);
        $this->assertSame('application/pdf', $result['files'][0]['mime']);
        $this->assertSame(123, $result['files'][0]['size']);
        $this->assertSame('report.pdf', $result['files'][0]['path']);
    }

    public function testCopyToTempByIdRejectsTruncatedSourceStream(): void
    {
        $stream = fopen('php://memory', 'rb+');
        $this->assertIsResource($stream);
        fwrite($stream, 'short');
        rewind($stream);

        $file = $this->createMock(File::class);
        $file->method('isReadable')->willReturn(true);
        $file->method('getSize')->willReturn(16);
        $file->method('fopen')->with('rb')->willReturn($stream);
        $file->method('getName')->willReturn('report.pdf');
        $file->method('getMimeType')->willReturn('application/pdf');

        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getById')->with(123)->willReturn([$file]);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($userFolder);

        $before = glob(sys_get_temp_dir() . '/tc-ncfile-*') ?: [];
        $svc = $this->makeService($root);
        try {
            $svc->copyToTempById('alice', 123);
            $this->fail('expected truncated stream rejection');
        } catch (\RuntimeException $e) {
            $this->assertSame('files_attach_read_failed', $e->getMessage());
        }
        $after = glob(sys_get_temp_dir() . '/tc-ncfile-*') ?: [];
        $this->assertSame([], array_values(array_diff($after, $before)), 'truncated copy must not leak a temp file');
    }

    public function testCopyToTempByIdRejectsInaccessibleOrForeignId(): void
    {
        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getById')->with(123)->willReturn([]);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($userFolder);
        $svc = $this->makeService($root);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('files_attach_not_found');
        $svc->copyToTempById('alice', 123);
    }

    public function testCopyToTempByIdRejectsInvalidId(): void
    {
        $root = $this->createMock(IRootFolder::class);
        $svc = $this->makeService($root);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('files_attach_invalid_file_id');
        $svc->copyToTempById('alice', 0);
    }

    public function testCopyToTempByIdCopiesVisibleFileBytes(): void
    {
        $stream = fopen('php://memory', 'rb+');
        $this->assertIsResource($stream);
        fwrite($stream, 'hello attachment');
        rewind($stream);

        $file = $this->createMock(File::class);
        $file->method('isReadable')->willReturn(true);
        $file->method('getSize')->willReturn(16);
        $file->method('fopen')->with('rb')->willReturn($stream);
        $file->method('getName')->willReturn('report.pdf');
        $file->method('getMimeType')->willReturn('application/pdf');

        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getById')->with(123)->willReturn([$file]);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($userFolder);

        $svc = $this->makeService($root);
        $copy = $svc->copyToTempById('alice', 123);
        $this->assertSame(123, $copy['fileId']);
        $this->assertSame('report.pdf', $copy['originalName']);
        $this->assertSame('hello attachment', (string)file_get_contents($copy['tmpPath']));
        @unlink($copy['tmpPath']);
    }
    public function testParseFileIdsJsonStrictContract(): void
    {
        $root = $this->createMock(IRootFolder::class);
        $svc = $this->makeService($root);
        $this->assertSame([], $svc->parseFileIdsJson(null));
        $this->assertSame([], $svc->parseFileIdsJson(''));
        $this->assertSame([1, 23], $svc->parseFileIdsJson('[1,23]'));
    }

    /**
     * @dataProvider invalidFileIdsJsonProvider
     */
    public function testParseFileIdsJsonRejectsInvalidInput(string $json): void
    {
        $root = $this->createMock(IRootFolder::class);
        $svc = $this->makeService($root);
        $this->expectException(\InvalidArgumentException::class);
        $svc->parseFileIdsJson($json);
    }

    public static function invalidFileIdsJsonProvider(): array
    {
        return [
            'malformed' => ['[1,'],
            'object' => ['{"fileId":1}'],
            'duplicate' => ['[1,1]'],
            'zero' => ['[0]'],
            'string id' => ['["1"]'],
            'cap overflow' => ['[1,2,3,4,5,6,7,8,9,10,11]'],
        ];
    }

    private function readableFile(string $name, string $bytes, ?int $size = null): File
    {
        $stream = fopen('php://memory', 'rb+');
        $this->assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);
        $file = $this->createMock(File::class);
        $file->method('isReadable')->willReturn(true);
        $file->method('getSize')->willReturn($size ?? strlen($bytes));
        $file->method('fopen')->with('rb')->willReturn($stream);
        $file->method('getName')->willReturn($name);
        $file->method('getMimeType')->willReturn('application/pdf');
        return $file;
    }

    /** @return array{0:TicketFilesAttachmentService,1:Folder&\PHPUnit\Framework\MockObject\MockObject} */
    private function serviceForFiles(array $filesById, ?\OCA\Ticketcheck\Service\TicketService $ticketService = null): array
    {
        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getById')->willReturnCallback(
            static fn(int $id): array => isset($filesById[$id]) ? [$filesById[$id]] : []
        );
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($userFolder);
        return [$this->makeServiceWithUpload($root, $ticketService)[0], $userFolder];
    }

    public function testCopyBatchToTempCopiesEachFileOnceAndReturnsValidatedMetadata(): void
    {
        [$svc] = $this->serviceForFiles([
            11 => $this->readableFile('a.pdf', 'aaa'),
            12 => $this->readableFile('b.pdf', 'bbbb'),
        ]);

        $staged = $svc->copyBatchToTemp('alice', [11, 12], 0, 0);

        $this->assertCount(2, $staged);
        $this->assertSame('a.pdf', $staged[0]['originalName']);
        $this->assertSame('aaa', file_get_contents($staged[0]['tmpPath']));
        $this->assertSame('b.pdf', $staged[1]['originalName']);
        $this->assertSame('bbbb', file_get_contents($staged[1]['tmpPath']));
        foreach ($staged as $row) {
            @unlink($row['tmpPath']);
        }
    }

    public function testCopyBatchToTempIncludesExistingDeviceBytesInTotalCap(): void
    {
        [$svc] = $this->serviceForFiles([
            11 => $this->readableFile('a.pdf', 'aaa'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('upload_limit_exceeded');
        $svc->copyBatchToTemp('alice', [11], 0, 25 * 1024 * 1024 - 1);
    }

    public function testCopyBatchToTempIncludesExistingDeviceCountInBatchCap(): void
    {
        [$svc] = $this->serviceForFiles([
            11 => $this->readableFile('a.pdf', 'aaa'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('upload_limit_exceeded');
        $svc->copyBatchToTemp('alice', [11], 10, 0);
    }

    public function testCopyBatchToTempCleansEarlierCopiesWhenLaterFileFails(): void
    {
        [$svc] = $this->serviceForFiles([
            11 => $this->readableFile('a.pdf', 'aaa'),
            12 => $this->readableFile('b.pdf', str_repeat('x', 11 * 1024 * 1024), 11 * 1024 * 1024),
        ]);
        $before = glob(sys_get_temp_dir() . '/tc-ncfile-*') ?: [];
        try {
            $svc->copyBatchToTemp('alice', [11, 12], 0, 0);
            $this->fail('expected file_too_large');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('file_too_large', $e->getMessage());
        }
        $after = glob(sys_get_temp_dir() . '/tc-ncfile-*') ?: [];
        $this->assertSame([], array_values(array_diff($after, $before)), 'failed batch must not leak newly copied temp files');
    }

    public function testAttachBatchCompensatesEarlierRowsWhenLaterPersistFails(): void
    {
        $tmp1 = tempnam(sys_get_temp_dir(), 'tc-test-');
        $tmp2 = tempnam(sys_get_temp_dir(), 'tc-test-');
        file_put_contents($tmp1, 'a');
        file_put_contents($tmp2, 'b');
        $first = new \OCA\Ticketcheck\Db\Attachment();
        $first->setId(91);

        $ticketService = $this->createMock(\OCA\Ticketcheck\Service\TicketService::class);
        $persistCalls = 0;
        $ticketService->expects(self::exactly(2))->method('addAttachmentFromStoredFile')
            ->willReturnCallback(static function () use (&$persistCalls, $first) {
                $persistCalls++;
                if ($persistCalls === 2) {
                    throw new \Exception('second failed');
                }
                return $first;
            });
        $ticketService->expects(self::once())->method('deleteAttachmentWherever')->with(91);
        $root = $this->createMock(IRootFolder::class);
        [$svc] = $this->makeServiceWithUpload($root, $ticketService);

        try {
            $svc->attachBatchToTicket(7, [
                ['fileId' => 11, 'tmpPath' => $tmp1, 'originalName' => 'a.pdf', 'size' => 1, 'mimeType' => 'application/pdf'],
                ['fileId' => 12, 'tmpPath' => $tmp2, 'originalName' => 'b.pdf', 'size' => 1, 'mimeType' => 'application/pdf'],
            ], 44, null, false, false);
            $this->fail('expected persistence failure');
        } catch (\Exception $e) {
            $this->assertSame('second failed', $e->getMessage());
        }
        $this->assertFileDoesNotExist($tmp2);
    }

}
