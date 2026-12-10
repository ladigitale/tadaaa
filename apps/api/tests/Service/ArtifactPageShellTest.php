<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ArtifactPageShell;
use PHPUnit\Framework\TestCase;

final class ArtifactPageShellTest extends TestCase
{
    private const INDEX = <<<'HTML'
        <!doctype html>
        <html lang="fr">
          <head>
            <title>Artefacts</title>
            <meta name="description" content="Pages publiées à artifacts.tadaaa.space/<slug>." />
            <link rel="canonical" href="https://artifacts.tadaaa.space/" />
            <link rel="alternate" type="text/markdown" href="/index.md" />
            <meta property="og:title" content="Artefacts" />
            <meta property="og:image" content="https://artifacts.tadaaa.space/og.png" />
            <meta name="twitter:card" content="summary_large_image" />
            <!-- Données structurées -->
            <script type="application/ld+json">{"@type":"WebSite"}</script>
            <script type="module" src="/assets/index.js"></script>
          </head>
          <body>
            <main id="static-intro"><h1>Artefacts</h1></main>
            <app-router-host></app-router-host>
          </body>
        </html>
        HTML;

    private static function page(array $over = []): array
    {
        return $over + [
            'title' => 'Le <jeu>',
            'description' => 'Un "jeu".',
            'url' => 'https://artifacts.tadaaa.space/le-jeu',
            'image' => 'https://api.tadaaa.space/a.png',
            'imageAlt' => 'Le jeu',
            'imageSize' => null,
            'icon' => null,
            'indexable' => true,
            'colors' => ['bg' => '#0e0c0d', 'ink' => null],
            'updatedAt' => '2026-12-01T10:00:00+00:00',
            'siteUrl' => 'https://artifacts.tadaaa.space',
            'type' => 'VideoGame',
        ];
    }

    public function testReplacesSiteIdentity(): void
    {
        $html = ArtifactPageShell::render(self::INDEX, self::page());

        self::assertStringContainsString('<title data-site-title="Artefacts">Le &lt;jeu&gt;</title>', $html);
        self::assertSame(1, substr_count($html, 'rel="canonical"'));
        self::assertStringContainsString('<link rel="canonical" href="https://artifacts.tadaaa.space/le-jeu" data-artifact-page />', $html);
        self::assertSame(1, substr_count($html, 'property="og:title"'));
        self::assertSame(1, substr_count($html, 'name="description"'));
        self::assertStringNotContainsString('og.png', $html);
        self::assertStringNotContainsString('/index.md', $html);
        self::assertStringNotContainsString('WebSite"}', $html);
        // Description du site avec `>` dans ses guillemets : retirée en entier.
        self::assertStringNotContainsString('<slug>', $html);
        self::assertStringNotContainsString('." />', $html);
        self::assertStringNotContainsString('noindex', $html);
        self::assertStringContainsString('<script type="module" src="/assets/index.js"></script>', $html);
    }

    public function testColorsStaticIntroAndJsonLd(): void
    {
        $html = ArtifactPageShell::render(self::INDEX, self::page());

        self::assertStringContainsString('<meta name="theme-color" content="#0e0c0d" data-artifact-page />', $html);
        self::assertStringContainsString(':root{background-color:#0e0c0d}', $html);
        // Fond sombre sans encre déclarée : texte clair.
        self::assertStringContainsString('color:#f2efe8', $html);
        self::assertStringContainsString('<h1>Le &lt;jeu&gt;</h1>', $html);
        self::assertStringNotContainsString('<h1>Artefacts</h1>', $html);
        self::assertMatchesRegularExpression('#<script type="application/ld\+json" data-artifact-page>(.*?)</script>#', $html);
        preg_match('#<script type="application/ld\+json" data-artifact-page>(.*?)</script>#', $html, $m);
        self::assertStringNotContainsString('<', $m[1]);
        $data = json_decode($m[1], true);
        self::assertSame('VideoGame', $data['@type']);
        self::assertSame('Le <jeu>', $data['name']);
    }

    public function testServerRenderedViewCoversPageUntilViewer(): void
    {
        $ssr = '<ssr-sonic-button data-ssr-bind="x"><template shadowrootmode="open"><b>OK</b></template>$1 \\1 €</ssr-sonic-button>';
        $html = ArtifactPageShell::render(self::INDEX, self::page(['ssr' => $ssr]));

        self::assertStringContainsString('<main id="static-intro" data-ssr style="position:fixed;inset:0;', $html);
        self::assertStringContainsString($ssr, $html);
        // Titre et description gardés pour les lecteurs, masqués à l'écran.
        self::assertMatchesRegularExpression('#<h1 style="position:absolute;[^"]*">Le &lt;jeu&gt;</h1>#', $html);
        self::assertStringNotContainsString('<img src="https://api.tadaaa.space/a.png"', $html);
    }

    public function testServerRenderedHomeCoversPageUntilLanding(): void
    {
        $ssr = '<ssr-artifact-landing><template shadowrootmode="open"><h1>Décrivez</h1></template>$1</ssr-artifact-landing>';
        $fonts = '<link id="art-fonts" rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif&amp;display=swap" />';
        $html = ArtifactPageShell::renderApp(self::INDEX, $ssr, $fonts);

        self::assertStringContainsString('<main id="static-intro" data-ssr="home" style="position:fixed;inset:0;', $html);
        self::assertStringContainsString($ssr, $html);
        // Contenu sans JS du site gardé, masqué à l'écran ; polices dans <head>.
        self::assertMatchesRegularExpression('#<div style="position:absolute;[^"]*"><h1>Artefacts</h1></div>#', $html);
        self::assertMatchesRegularExpression('#'.preg_quote($fonts, '#').'\s*</head>#', $html);
        // Autre chose qu'un lien de polices Google : jamais placé dans <head>.
        self::assertStringNotContainsString('evil', ArtifactPageShell::renderApp(self::INDEX, $ssr, '<script src="https://evil.example/x.js"></script>'));
    }

    public function testServerRenderedAppPageWaitsForAppReady(): void
    {
        $html = ArtifactPageShell::renderApp(self::INDEX, '<ssr-artifact-shell>Bibliothèque</ssr-artifact-shell>', '', false);

        self::assertStringContainsString('<main id="static-intro" data-ssr="app" style="position:fixed;', $html);
        self::assertStringNotContainsString('art-fonts', $html);
    }

    public function testNoServerRenderKeepsStaticIntro(): void
    {
        $html = ArtifactPageShell::render(self::INDEX, self::page(['ssr' => null]));

        self::assertStringNotContainsString('data-ssr', $html);
        self::assertStringContainsString('<h1>Le &lt;jeu&gt;</h1>', $html);
    }

    public function testLoaderCoversPageWhenViewIsNotRendered(): void
    {
        $loader = '<ssr-artifact-loader><template shadowrootmode="open"><div class="stage"></div></template></ssr-artifact-loader>';
        $html = ArtifactPageShell::render(self::INDEX, self::page(['ssr' => null, 'loader' => $loader]));

        self::assertStringContainsString('<main id="static-intro" data-ssr style="position:fixed;', $html);
        self::assertStringContainsString('<div style="display:grid;place-items:center;min-height:100svh">'.$loader.'</div>', $html);
        // Vue rendue : elle passe avant l'attente.
        $view = ArtifactPageShell::render(self::INDEX, self::page(['ssr' => '<b>Vue</b>', 'loader' => $loader]));
        self::assertStringNotContainsString('ssr-artifact-loader', $view);
    }

    public function testInlineDocumentCannotCloseItsTag(): void
    {
        $json = '{"slug":"le-jeu","document":{"t":"</script><script>alert(1)</script>"}}';
        $html = ArtifactPageShell::render(self::INDEX, self::page(['data' => ['slug' => 'le-jeu', 'k' => 'a"b', 'json' => $json]]));

        self::assertStringContainsString('<script type="application/json" id="artifact-data" data-slug="le-jeu" data-k="a&quot;b">', $html);
        self::assertStringNotContainsString('</script><script>alert', $html);
        self::assertStringContainsString('\u003C/script>\u003Cscript>', $html);
        $inline = preg_match('#id="artifact-data"[^>]*>(.*?)</script>#s', $html, $m) === 1 ? json_decode($m[1], true) : null;
        self::assertSame('</script><script>alert(1)</script>', $inline['document']['t'] ?? null);
    }

    public function testPendingPageShowsLoaderInsteadOfSiteText(): void
    {
        $loader = '<ssr-artifact-loader><template shadowrootmode="open"><div class="stage"></div></template></ssr-artifact-loader>';
        $html = ArtifactPageShell::renderPending(self::INDEX, $loader);

        self::assertStringContainsString('<main id="static-intro" data-ssr style="position:fixed;', $html);
        self::assertStringContainsString($loader, $html);
        // Texte du site gardé pour les lecteurs, masqué à l'écran.
        self::assertMatchesRegularExpression('#<div style="position:absolute;[^"]*"><h1>Artefacts</h1></div>#', $html);
        self::assertSame(self::INDEX, ArtifactPageShell::renderPending(self::INDEX, ''));
    }

    public function testNotIndexableAndUnsafeColor(): void
    {
        $html = ArtifactPageShell::render(self::INDEX, self::page([
            'indexable' => false,
            'colors' => ['bg' => 'red;}</style><script>', 'ink' => null],
            'imageSize' => [1200, 630],
        ]));

        self::assertStringContainsString('<meta name="robots" content="noindex" data-artifact-page />', $html);
        self::assertStringNotContainsString('<style data-artifact-page>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('<meta property="og:image:width" content="1200" data-artifact-page />', $html);
    }

    public function testDocumentColors(): void
    {
        $doc = ['defaultView' => 'b', 'views' => [
            ['id' => 'a', 'root' => ['attributes' => ['style' => 'background:#fff']]],
            ['id' => 'b', 'root' => ['nodes' => [['attributes' => ['style' => 'color: #eee; background-color: #111 !important']]]]],
        ]];
        self::assertSame(['bg' => '#111', 'ink' => '#eee'], ArtifactPageShell::documentColors($doc));
        self::assertSame(['bg' => '#123456', 'ink' => null], ArtifactPageShell::documentColors(['views' => [], 'icon' => ['background' => '#123456']]));
        self::assertNull(ArtifactPageShell::documentColors(['views' => [['root' => ['attributes' => ['style' => 'background:url(x.png)']]]]]));
        self::assertNull(ArtifactPageShell::documentColors(null));
        // Sans le module : seul `page.background` peint la page, jamais une carte intérieure ni l'icône.
        self::assertSame(['bg' => '#0b1a10', 'ink' => null], ArtifactPageShell::pageBackground(['page' => ['background' => '#0b1a10'], 'icon' => ['background' => '#333']]));
        self::assertNull(ArtifactPageShell::pageBackground(['page' => ['background' => 'var(--sc-base-100)']]));
        self::assertNull(ArtifactPageShell::pageBackground(['views' => [], 'icon' => ['background' => '#123456']]));
    }

    public function testPageColors(): void
    {
        $doc = static fn (string $style): array => ['views' => [['root' => ['attributes' => ['style' => $style]]]]];
        self::assertSame(['bg' => '#0e0c0d', 'ink' => '#f2efe8'], ArtifactPageShell::pageColors($doc('background:#0e0c0d')));
        self::assertSame(['bg' => '#fff', 'ink' => '#141414'], ArtifactPageShell::pageColors($doc('background:#fff')));
        self::assertSame(['bg' => '#222', 'ink' => '#0f0'], ArtifactPageShell::pageColors($doc('background:#222;color:#0f0')));
        self::assertNull(ArtifactPageShell::pageColors($doc('color:#000')));
    }

    public function testDocumentFontsGoInHeadAndNothingElse(): void
    {
        $fonts = implode("\n", [
            '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />',
            '<link id="artifact-doc-fonts" rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Newsreader:ital,wght@0,400;1,400&amp;display=swap" />',
            '<link rel="preload" as="font" type="font/woff2" href="https://api.example.test/a.woff2" crossorigin />',
            '<script>alert(1)</script>',
            '<link id="artifact-doc-fonts" rel="stylesheet" href="https://evil.example/x.css" />',
            '<link rel="preload" as="font" type="font/woff2" href="javascript:x" crossorigin />',
        ]);
        $html = ArtifactPageShell::render(self::INDEX, self::page(['fonts' => $fonts]));
        $head = explode('</head>', $html)[0];

        self::assertStringContainsString('id="artifact-doc-fonts" rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Newsreader', $head);
        self::assertStringContainsString('href="https://api.example.test/a.woff2" crossorigin', $head);
        self::assertStringContainsString('<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />', $head);
        self::assertStringNotContainsString('alert(1)', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertSame([], ArtifactPageShell::fontTags(null));
    }
}
