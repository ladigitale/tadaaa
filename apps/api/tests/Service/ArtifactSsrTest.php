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
        $files = glob($dir.'/cache/*.json') ?: [];
        self::assertCount(1, $files);
        self::assertSame('', file_get_contents($files[0]));
        self::assertNull($ssr->render('demo', ['views' => []]));

        array_map('unlink', [...$files, $dir.'/dist/ssr/ssr.mjs']);
        rmdir($dir.'/cache');
        rmdir($dir.'/dist/ssr');
        rmdir($dir.'/dist');
        rmdir($dir);
    }

    public function testAppRenderReturnsHtmlAndHead(): void
    {
        $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(4));
        mkdir($dir.'/dist/ssr', 0700, true);
        file_put_contents($dir.'/dist/ssr/ssr.mjs', 'export const renderApp = async (h) => ({html: "<p>" + h.path + " " + h.account + " " + h.apiBase + "</p>", head: "<link />"});');
        $ssr = new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', $dir.'/dist');

        $input = ['path' => '/admin', 'account' => 'moi@exemple.fr', 'records' => [], 'cards' => [], 'apiBase' => 'https://api.example.test'];
        self::assertSame(['html' => '<p>/admin moi@exemple.fr https://api.example.test</p>', 'head' => '<link />'], $ssr->renderApp($input));
        // Gardé en cache (un fichier) : relu sans relancer Node.
        self::assertCount(1, glob($dir.'/cache/*.json') ?: []);
        self::assertSame('<p>/admin moi@exemple.fr https://api.example.test</p>', $ssr->renderApp($input)['html'] ?? null);

        array_map('unlink', [...(glob($dir.'/cache/*.json') ?: []), $dir.'/dist/ssr/ssr.mjs']);
        rmdir($dir.'/cache');
        rmdir($dir.'/dist/ssr');
        rmdir($dir.'/dist');
        rmdir($dir);
    }

    public function testLoaderComesFromTheModule(): void
    {
        $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(4));
        mkdir($dir.'/dist/ssr', 0700, true);
        file_put_contents($dir.'/dist/ssr/ssr.mjs', 'export const renderLoader = async () => ({html: "<ssr-artifact-loader></ssr-artifact-loader>"});');
        $ssr = new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', $dir.'/dist');

        self::assertSame('<ssr-artifact-loader></ssr-artifact-loader>', $ssr->loader());
        // Module d'avant renderLoader : pas d'attente rendue.
        file_put_contents($dir.'/dist/ssr/ssr.mjs', 'export const renderArtifact = async () => ({skipped: "x"});');
        touch($dir.'/dist/ssr/ssr.mjs', time() + 5);
        self::assertNull($ssr->loader());

        array_map('unlink', [...(glob($dir.'/cache/*.json') ?: []), $dir.'/dist/ssr/ssr.mjs']);
        rmdir($dir.'/cache');
        rmdir($dir.'/dist/ssr');
        rmdir($dir.'/dist');
        rmdir($dir);
    }

    public function testPaletteComesWithOrWithoutRender(): void
    {
        $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(4));
        mkdir($dir.'/dist/ssr', 0700, true);
        file_put_contents($dir.'/dist/ssr/ssr.mjs', 'export const renderArtifact = async (d) => d.views.length ? {html: "<p>vue</p>", view: "v", head: "", palette: {bg: "#121416", ink: "#e8e8e3"}} : {skipped: "stage", palette: d.dark ? {bg: "#000"} : null};');
        $ssr = new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', $dir.'/dist');

        self::assertSame(['bg' => '#121416', 'ink' => '#e8e8e3'], $ssr->palette('page', ['views' => [1]]));
        self::assertSame('<p>vue</p>', $ssr->render('page', ['views' => [1]]));
        self::assertNull($ssr->palette('scene', ['views' => []]));
        self::assertNull($ssr->palette('incomplete', ['views' => [], 'dark' => true]));

        array_map('unlink', [...(glob($dir.'/cache/*.json') ?: []), $dir.'/dist/ssr/ssr.mjs']);
        rmdir($dir.'/cache');
        rmdir($dir.'/dist/ssr');
        rmdir($dir.'/dist');
        rmdir($dir);
    }

    public function testFontHeadComesWithOrWithoutRender(): void
    {
        $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(4));
        mkdir($dir.'/dist/ssr', 0700, true);
        // Vue non rendue (scène) : les polices restent données, d'une seule exécution de Node gardée en cache.
        file_put_contents($dir.'/dist/ssr/ssr.mjs', 'export const renderArtifact = async (d) => d.views.length ? {html: "<p>vue</p>", view: "v", head: "<link a />"} : {skipped: "stage", head: "<link b />"};');
        $ssr = new ArtifactSsr(\dirname(__DIR__, 2).'/tools/render-artifact', $dir.'/cache', $dir.'/dist');

        self::assertNull($ssr->render('scene', ['views' => []]));
        self::assertSame('<link b />', $ssr->fontHead('scene', ['views' => []]));
        self::assertSame('<p>vue</p>', $ssr->render('page', ['views' => [1]]));
        self::assertSame('<link a />', $ssr->fontHead('page', ['views' => [1]]));
        self::assertCount(2, glob($dir.'/cache/*.json') ?: []);

        array_map('unlink', [...(glob($dir.'/cache/*.json') ?: []), $dir.'/dist/ssr/ssr.mjs']);
        rmdir($dir.'/cache');
        rmdir($dir.'/dist/ssr');
        rmdir($dir.'/dist');
        rmdir($dir);
    }

    public function testPageLangOnlyWhenTheDocumentReadsIt(): void
    {
        $doc = ['views' => [['root' => ['nodes' => [['attributes' => ['formDataProvider' => 'artifactPage']]]]]]];
        self::assertSame('en', ArtifactSsr::pageLang($doc, 'en-US,en;q=0.9,fr;q=0.8'));
        self::assertSame('fr', ArtifactSsr::pageLang($doc, 'fr'));
        self::assertNull(ArtifactSsr::pageLang($doc, null));
        self::assertNull(ArtifactSsr::pageLang($doc, '*'));
        self::assertNull(ArtifactSsr::pageLang(['views' => []], 'en'));
    }
}
