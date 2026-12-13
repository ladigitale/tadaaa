<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\PhotoReconstructionStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class PhotoReconstructionStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/reco-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function store(int $maxDisk = 1 << 30): PhotoReconstructionStore
    {
        return new PhotoReconstructionStore($this->dir, $maxDisk, 24.0);
    }

    private function zip(int $images, string $content = "\xFF\xD8\xFFdata"): string
    {
        $path = $this->dir.'/src-'.bin2hex(random_bytes(3)).'.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        for ($i = 0; $i < $images; ++$i) {
            $zip->addFromString(sprintf('images/objet/%04d.jpg', $i), $content);
        }
        $zip->addFromString('images/metadata.jsonl', '{"file_name":"objet/0000.jpg"}');
        $zip->addFromString('__MACOSX/._0000.jpg', 'x');
        $zip->close();

        return $path;
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $h = fopen('php://memory', 'r+b');
        fwrite($h, $bytes);
        rewind($h);

        return $h;
    }

    public function testUploadQueuesJob(): void
    {
        $bytes = (string) file_get_contents($this->zip(12));
        $store = $this->store();
        $start = $store->start('art-1', 'mon-atelier', \strlen($bytes));
        self::assertSame(1, $start['parts']);
        self::assertSame('uploading', $store->status('art-1', $start['id'])['state']);

        $done = $store->addPart('art-1', $start['id'], 0, $this->stream($bytes));
        self::assertSame('queued', $done['state']);
        self::assertSame(12, $done['images']);
        self::assertSame(1, $done['position']);
        self::assertFileExists($this->dir.'/jobs/'.$start['id'].'/input.zip');
        self::assertFileExists($this->dir.'/jobs/'.$start['id'].'/job.json');
        self::assertDirectoryDoesNotExist($this->dir.'/jobs/.up-'.$start['id']);
    }

    public function testJobIsBoundToItsArtifact(): void
    {
        $bytes = (string) file_get_contents($this->zip(9));
        $store = $this->store();
        $start = $store->start('art-1', 'a', \strlen($bytes));
        $store->addPart('art-1', $start['id'], 0, $this->stream($bytes));
        $this->expectException(NotFoundHttpException::class);
        $store->status('art-2', $start['id']);
    }

    public function testWorkerStatusAndFiles(): void
    {
        $bytes = (string) file_get_contents($this->zip(9));
        $store = $this->store();
        $id = $store->start('art-1', 'a', \strlen($bytes))['id'];
        $store->addPart('art-1', $id, 0, $this->stream($bytes));
        $job = $this->dir.'/jobs/'.$id;
        file_put_contents($job.'/status.json', json_encode(['state' => 'done', 'step' => 'done', 'progress' => 1, 'stats' => ['registered' => 9]]));
        mkdir($job.'/out');
        file_put_contents($job.'/out/points.ply', "ply\n");
        $st = $store->status('art-1', $id);
        self::assertSame('done', $st['state']);
        self::assertSame(['points.ply'], $st['files']);
        self::assertSame(['registered' => 9], $st['stats']);
        self::assertSame($job.'/out/points.ply', $store->file('art-1', $id, 'points.ply')['path']);
        $this->expectException(NotFoundHttpException::class);
        $store->file('art-1', $id, 'dataset.zip');
    }

    public function testPartsMustArriveInOrderWithExactSize(): void
    {
        $store = $this->store();
        $start = $store->start('art-1', 'a', PhotoReconstructionStore::PART_BYTES + 10);
        self::assertSame(2, $start['parts']);
        try {
            $store->addPart('art-1', $start['id'], 1, $this->stream('0123456789'));
            self::fail('ordre');
        } catch (BadRequestHttpException $e) {
            self::assertStringContainsString('Morceau 0 attendu', $e->getMessage());
        }
        $this->expectException(BadRequestHttpException::class);
        $store->addPart('art-1', $start['id'], 0, $this->stream('trop court'));
    }

    public function testRejectsTooFewPhotosAndCleansUp(): void
    {
        $bytes = (string) file_get_contents($this->zip(3));
        $store = $this->store();
        $id = $store->start('art-1', 'a', \strlen($bytes))['id'];
        try {
            $store->addPart('art-1', $id, 0, $this->stream($bytes));
            self::fail('trop peu de photos');
        } catch (BadRequestHttpException $e) {
            self::assertStringContainsString('au moins 8', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->dir.'/jobs/.up-'.$id);
    }

    public function testRejectsNonZip(): void
    {
        $path = $this->dir.'/x.zip';
        file_put_contents($path, 'pas un zip');
        $this->expectException(BadRequestHttpException::class);
        PhotoReconstructionStore::inspectZip($path);
    }

    public function testQueueAndDiskLimits(): void
    {
        $store = $this->store();
        for ($i = 0; $i < PhotoReconstructionStore::MAX_PENDING; ++$i) {
            $store->start('art-1', 'a', 100);
        }
        try {
            $store->start('art-1', 'a', 100);
            self::fail('file pleine');
        } catch (ServiceUnavailableHttpException) {
        }
        $small = new PhotoReconstructionStore($this->dir.'/autre', 1000, 24.0);
        $this->expectException(ServiceUnavailableHttpException::class);
        $small->start('art-1', 'a', 2000);
    }

    public function testRejectsBadSizesAndIds(): void
    {
        try {
            $this->store()->start('art-1', 'a', PhotoReconstructionStore::MAX_ZIP_BYTES + 1);
            self::fail('taille');
        } catch (BadRequestHttpException) {
        }
        $this->expectException(NotFoundHttpException::class);
        $this->store()->status('art-1', '../../etc');
    }
}
