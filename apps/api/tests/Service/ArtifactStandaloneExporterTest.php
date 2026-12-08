<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ArtifactDataService;
use App\Service\ArtifactService;
use App\Service\ArtifactStandaloneExporter;
use PHPUnit\Framework\TestCase;

final class ArtifactStandaloneExporterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/standalone-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/store', 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/store/*') ?: []);
        @rmdir($this->dir.'/store');
        @rmdir($this->dir);
    }

    private function exporter(?string $viewerDist = null): ArtifactStandaloneExporter
    {
        return new ArtifactStandaloneExporter(
            (new \ReflectionClass(ArtifactService::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ArtifactDataService::class))->newInstanceWithoutConstructor(),
            $this->dir.'/tool',
            $this->dir.'/store',
            $viewerDist,
        );
    }

    private function store(string $token, int $expiresAt): void
    {
        file_put_contents($this->dir.'/store/'.$token.'.html', '<!DOCTYPE html>');
        file_put_contents($this->dir.'/store/'.$token.'.json', json_encode(['filename' => 'demo-v3.html', 'slug' => 'demo', 'expiresAt' => $expiresAt]));
    }

    public function testFindReturnsValidExport(): void
    {
        $token = str_repeat('ab', 24);
        $this->store($token, time() + 60);

        self::assertSame(['path' => $this->dir.'/store/'.$token.'.html', 'filename' => 'demo-v3.html'], $this->exporter()->find($token));
    }

    public function testFindRejectsExpiredOrMalformedTokens(): void
    {
        $expired = str_repeat('cd', 24);
        $this->store($expired, time() - 1);
        $exporter = $this->exporter();

        self::assertNull($exporter->find($expired));
        self::assertNull($exporter->find('../'.$expired));
        self::assertNull($exporter->find(str_repeat('ef', 24)));
    }

    public function testPurgeRemovesOnlyExpiredExports(): void
    {
        $live = str_repeat('01', 24);
        $old = str_repeat('02', 24);
        $this->store($live, time() + 60);
        $this->store($old, time() - 60);

        $this->exporter()->purge();

        self::assertFileExists($this->dir.'/store/'.$live.'.html');
        self::assertFileDoesNotExist($this->dir.'/store/'.$old.'.html');
        self::assertFileDoesNotExist($this->dir.'/store/'.$old.'.json');
    }

    public function testUnavailableWithoutToolOrViewerPack(): void
    {
        self::assertNotNull($this->exporter()->available());

        mkdir($this->dir.'/tool/node_modules/playwright-core', 0700, true);
        touch($this->dir.'/tool/export-standalone.mjs');
        self::assertStringContainsString('RENDER_VIEWER_DIST', (string) $this->exporter($this->dir.'/dist')->available());

        mkdir($this->dir.'/dist/standalone', 0700, true);
        touch($this->dir.'/dist/standalone/manifest.json');
        self::assertNull($this->exporter($this->dir.'/dist')->available());

        foreach (['tool/export-standalone.mjs', 'dist/standalone/manifest.json'] as $f) {
            unlink($this->dir.'/'.$f);
        }
        foreach (['tool/node_modules/playwright-core', 'tool/node_modules', 'tool', 'dist/standalone', 'dist'] as $d) {
            rmdir($this->dir.'/'.$d);
        }
    }
}
