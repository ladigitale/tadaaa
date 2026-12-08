<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ArtifactSsr;
use PHPUnit\Framework\TestCase;

final class ArtifactSsrTest extends TestCase
{
    public function testNoViewerModuleMeansNoServerRender(): void
    {
        $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(4));
        $ssr = new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', $dir.'/dist');

        self::assertNull($ssr->render('demo', ['views' => []]));
        self::assertDirectoryDoesNotExist($dir.'/cache');
        self::assertNull((new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', null))->render('demo', []));
    }

    public function testFailedRenderIsCachedAsEmpty(): void
    {
        $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(4));
        mkdir($dir.'/dist/ssr', 0700, true);
        // Module qui échoue à l'import : rendu nul, gardé (fichier vide) pour ne pas relancer Node à chaque page.
        file_put_contents($dir.'/dist/ssr/ssr.mjs', 'throw new Error("cassé");');
        $ssr = new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', $dir.'/dist');

        self::assertNull($ssr->render('demo', ['views' => []]));
        $files = glob($dir.'/cache/*.html') ?: [];
        self::assertCount(1, $files);
        self::assertSame('', file_get_contents($files[0]));
        self::assertNull($ssr->render('demo', ['views' => []]));

        array_map('unlink', [...$files, $dir.'/dist/ssr/ssr.mjs']);
        rmdir($dir.'/cache');
        rmdir($dir.'/dist/ssr');
        rmdir($dir.'/dist');
        rmdir($dir);
    }
}
