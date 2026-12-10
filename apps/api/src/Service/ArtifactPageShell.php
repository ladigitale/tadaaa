<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Coquille HTML d'une page d'artefact (`artifacts.tadaaa.space/<slug>`) : le vrai `index.html` du viewer, servi
 * à tous (visiteurs, moteurs de recherche, robots d'aperçu), avec l'identité de l'artefact écrite dans le HTML
 * au lieu de celle du site Artefacts : titre, description, URL canonique, Open Graph / Twitter, données
 * structurées, couleur du navigateur, et un contenu lisible sans JavaScript (titre, description, image) aux
 * couleurs de l'artefact, retiré par le viewer au démarrage (`#static-intro`). Les balises écrites ici portent
 * `data-artifact-page` et `<title>` le titre du site (`data-site-title`) : le viewer les retire et rend celui-ci
 * quand on quitte l'artefact sans recharger (`clearAppIdentity`).
 *
 * Fonctions pures (aucun accès au disque ni à la base) : le contrôleur fournit `index.html` et les métadonnées.
 */
final class ArtifactPageShell
{
    private const COLOR = '/^(#[0-9a-fA-F]{3,8}|(?:rgb|rgba|hsl|hsla)\([0-9.,%\s\/deg+-]{1,60}\))$/';

    /**
     * @param array{
     *   title: string,
     *   description: string,
     *   url: string,
     *   image: string,
     *   imageAlt: string,
     *   imageSize?: ?array{0: int, 1: int},
     *   icon?: ?string,
     *   indexable: bool,
     *   colors?: ?array{bg: string, ink: ?string},
     *   updatedAt?: ?string,
     *   siteUrl: string,
     *   type?: string,
     *   ssr?: ?string,
     *   loader?: ?string,
     *   fonts?: ?string,
     *   data?: ?array{slug: string, k: ?string, json: string},
     * } $page
     */
    public static function render(string $indexHtml, array $page): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $title = $page['title'];
        $description = $page['description'];

        // Identité du site retirée : titre, description, canonique, Open Graph / Twitter, données structurées.
        $siteTitle = preg_match('#<title>(.*?)</title>#s', $indexHtml, $m) === 1 ? html_entity_decode($m[1], \ENT_QUOTES | \ENT_HTML5, 'UTF-8') : 'Artefacts';
        $titleTag = '<title data-site-title="'.$esc($siteTitle).'">'.$esc($title).'</title>';
        $html = preg_replace_callback('#<title>.*?</title>#s', static fn (): string => $titleTag, $indexHtml, 1) ?? $indexHtml;
        $html = preg_replace([
            // Valeurs entre guillemets lues en entier : une description peut contenir `>` (« /<slug> »).
            '#\s*<meta\s+name="description"(?:"[^"]*"|[^">])*>#i',
            '#\s*<link\s+rel="canonical"(?:"[^"]*"|[^">])*>#i',
            '#\s*<meta\s+(?:property|name)="(?:og|twitter):[^"]*"(?:"[^"]*"|[^">])*>#i',
            '#\s*<meta\s+name="theme-color"(?:"[^"]*"|[^">])*>#i',
            // Jumeau markdown du site (/index.md) : il décrit Artefacts, pas cet artefact.
            '#\s*<link\s+rel="alternate"\s+type="text/markdown"(?:"[^"]*"|[^">])*>#i',
            '#\s*<!--[^>]*[Dd]onnées structurées[^>]*-->#',
            '#\s*<script\s+type="application/ld\+json">.*?</script>#s',
        ], '', $html) ?? $html;

        $meta = [
            ['name', 'description', $description],
            ['property', 'og:type', 'website'],
            ['property', 'og:site_name', 'Artefacts'],
            ['property', 'og:title', $title],
            ['property', 'og:description', $description],
            ['property', 'og:url', $page['url']],
            ['property', 'og:image', $page['image']],
            ['property', 'og:image:alt', $page['imageAlt']],
            ['name', 'twitter:card', 'summary_large_image'],
            ['name', 'twitter:title', $title],
            ['name', 'twitter:description', $description],
            ['name', 'twitter:image', $page['image']],
            ['name', 'twitter:image:alt', $page['imageAlt']],
        ];
        if (($size = $page['imageSize'] ?? null) !== null) {
            $meta[] = ['property', 'og:image:width', (string) $size[0]];
            $meta[] = ['property', 'og:image:height', (string) $size[1]];
        }
        $colors = self::safeColors($page['colors'] ?? null);
        $meta[] = ['name', 'theme-color', $colors['bg'] ?? '#111111'];
        if (!$page['indexable']) {
            $meta[] = ['name', 'robots', 'noindex'];
        }

        $head = "\n";
        foreach ($meta as [$attr, $name, $content]) {
            $head .= '    <meta '.$attr.'="'.$name.'" content="'.$esc($content).'" data-artifact-page />'."\n";
        }
        $head .= '    <link rel="canonical" href="'.$esc($page['url']).'" data-artifact-page />'."\n";
        if (($icon = $page['icon'] ?? null) !== null) {
            $head .= '    <link rel="icon" href="'.$esc($icon).'" data-artifact-page />'."\n";
        }
        if ($colors['bg'] !== null) {
            // Couleurs de l'artefact dès la première image (avant le viewer) : plus d'éclair aux couleurs du site.
            $head .= '    <style data-artifact-page>:root{background-color:'.$colors['bg'].'}</style>'."\n";
        }
        foreach (self::fontTags($page['fonts'] ?? null) as $tag) {
            $head .= '    '.$tag."\n";
        }
        $head .= '    <script type="application/ld+json" data-artifact-page>'.self::jsonLd($page).'</script>'."\n";
        $html = preg_replace_callback('#\s*</head>#', static fn (): string => $head.'  </head>', $html, 1) ?? $html;

        // Contenu lisible sans JavaScript (moteurs, lecteurs, agents) : remplace celui du site.
        $style = 'max-width:44rem;margin:0 auto;padding:2.5rem 1rem;font-family:system-ui,sans-serif;line-height:1.6'
            .($colors['ink'] !== null ? ';color:'.$colors['ink'] : '');
        $intro = '<main id="static-intro" style="'.$esc($style).'">'
            .'<h1>'.$esc($title).'</h1>'
            .($description !== '' ? '<p>'.$esc($description).'</p>' : '')
            .'<p><img src="'.$esc($page['image']).'" alt="'.$esc($page['imageAlt']).'" width="600" style="max-width:100%;height:auto" /></p>'
            .'<p><a href="'.$esc($page['siteUrl']).'/" style="color:inherit">Artefacts</a></p>'
            .'</main>';
        $ssr = $page['ssr'] ?? null;
        $loader = $page['loader'] ?? null;
        if ((!\is_string($ssr) || $ssr === '') && \is_string($loader) && $loader !== '') {
            // Vue non rendue par le serveur (scène, page dessinée, trop lourde) : l'attente du viewer dès la
            // première image, au centre de l'écran, aux couleurs de la page, jusqu'à ce que la vue soit là.
            $ssr = '<div style="display:grid;place-items:center;min-height:100svh">'.$loader.'</div>';
        }
        if (\is_string($ssr) && $ssr !== '') {
            // Rendu serveur de la vue par défaut (ArtifactSsr) : par-dessus la page jusqu'à ce que le viewer ait
            // rendu la vue (main.ts du viewer, `data-ssr`) ; titre et description gardés pour les lecteurs.
            $hidden = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap';
            $cover = 'position:fixed;inset:0;overflow:auto;z-index:2147483000;background:'.($colors['bg'] ?? 'var(--sc-base,Canvas)')
                .($colors['ink'] !== null ? ';color:'.$colors['ink'] : '');
            $intro = '<main id="static-intro" data-ssr style="'.$esc($cover).'">'
                .'<h1 style="'.$hidden.'">'.$esc($title).'</h1>'
                .($description !== '' ? '<p style="'.$hidden.'">'.$esc($description).'</p>' : '')
                .$ssr
                .'</main>';
        }

        $data = $page['data'] ?? null;
        if (\is_array($data) && $data['json'] !== '') {
            // Lecture publique du document jointe à la page (viewer : `fetchPublicArtifact`) : pas d'aller-retour
            // vers l'API après le JavaScript. JSON encodé avec `<`, `>`, `&` et guillemets en \uXXXX (JsonResponse) :
            // rien ne peut fermer la balise.
            $intro .= "\n    ".'<script type="application/json" id="artifact-data" data-slug="'.$esc($data['slug']).'"'
                .($data['k'] !== null ? ' data-k="'.$esc($data['k']).'"' : '').'>'.str_replace('<', '\\u003C', $data['json']).'</script>';
        }

        // Callback : `$1` ou `\\1` d'un titre ou d'une expression JSONata du rendu ne sont pas des références.
        return preg_replace_callback('#<main id="static-intro".*?</main>#s', static fn (): string => $intro, $html, 1) ?? $html;
    }

    /**
     * Polices du document pour <head> (`ArtifactSsr::fontHead`, `fontHead` du viewer) : seules passent, une par ligne,
     * la préconnexion à fonts.gstatic.com, les feuilles Google Fonts sous les `id` du viewer (qu'il garde au lieu de
     * les recharger) et le préchargement d'une police woff2 en http(s). Les polices arrivent avec la première image.
     *
     * @return list<string>
     */
    public static function fontTags(?string $fonts): array
    {
        $allowed = [
            '#^<link rel="preconnect" href="https://fonts\.gstatic\.com" crossorigin />$#',
            '#^<link id="artifact-(?:doc|theme)-fonts" rel="stylesheet" href="https://fonts\.googleapis\.com/css2\?[A-Za-z0-9+:;,@.&=_-]{1,1500}" />$#',
            '#^<link rel="preload" as="font" type="font/woff2" href="https?://[^\s"\'()\\\\<>]{1,500}" crossorigin />$#',
        ];
        $tags = [];
        foreach (explode("\n", (string) $fonts) as $line) {
            foreach ($allowed as $re) {
                if (preg_match($re, $line) === 1) {
                    $tags[] = $line;
                    break;
                }
            }
        }

        return \array_slice($tags, 0, 8);
    }

    /**
     * Page d'artefact que le serveur ne peut pas lire (privé, par lien sans sa clé, inconnu) : le viewer la lira avec
     * le compte du visiteur. L'attente du viewer (`$loader`) couvre la page dès la première image, jusqu'à ce que la
     * vue ou l'erreur soit affichée (`data-ssr` : `artifact-rendered`), au lieu du texte du site qui clignoterait ;
     * ce texte reste dans la page, masqué, pour les lecteurs et les agents.
     */
    public static function renderPending(string $indexHtml, string $loader): string
    {
        if ($loader === '' || !preg_match('#<main id="static-intro"[^>]*>(.*?)</main>#s', $indexHtml, $m)) {
            return $indexHtml;
        }
        $hidden = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap';
        $cover = 'position:fixed;inset:0;overflow:auto;z-index:2147483000;background:var(--sc-base,Canvas)';
        $intro = '<main id="static-intro" data-ssr style="'.$cover.'"><div style="'.$hidden.'">'.$m[1].'</div>'
            .'<div style="display:grid;place-items:center;min-height:100svh">'.$loader.'</div></main>';

        return preg_replace_callback('#<main id="static-intro".*?</main>#s', static fn (): string => $intro, $indexHtml, 1) ?? $indexHtml;
    }

    /**
     * Page de l'app rendue par le serveur (`ArtifactSsr::renderApp`) : par-dessus la page jusqu'à ce que celle du
     * viewer soit prête (main.ts du viewer : `data-ssr="home"` pour l'accueil, `"app"` sinon) ; le contenu sans JS
     * du site reste dans la page pour les lecteurs et les agents, masqué à l'écran ; `head` (polices) va dans <head>.
     */
    public static function renderApp(string $indexHtml, string $ssrHtml, string $head = '', bool $home = true): string
    {
        if (!preg_match('#<main id="static-intro"[^>]*>(.*?)</main>#s', $indexHtml, $m)) {
            return $indexHtml;
        }
        $hidden = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap';
        $cover = 'position:fixed;inset:0;overflow:auto;z-index:2147483000;background:var(--sc-base,Canvas)';
        $intro = '<main id="static-intro" data-ssr="'.($home ? 'home' : 'app').'" style="'.$cover.'"><div style="'.$hidden.'">'.$m[1].'</div>'.$ssrHtml.'</main>';
        $html = preg_replace_callback('#<main id="static-intro".*?</main>#s', static fn (): string => $intro, $indexHtml, 1) ?? $indexHtml;
        if ($head !== '' && preg_match('#^<link id="art-fonts" rel="stylesheet" href="https://fonts\.googleapis\.com/[^"<>]*" />$#', $head)) {
            $html = preg_replace_callback('#\s*</head>#', static fn (): string => "\n    ".$head."\n  </head>", $html, 1) ?? $html;
        }

        return $html;
    }

    /**
     * Fond et encre de page déclarés par le document : `icon.background`, sinon le style (`background`, `color`)
     * de la racine de la vue par défaut, deux niveaux au plus (même règle que le viewer, `page-color.ts`).
     *
     * @return ?array{bg: string, ink: ?string}
     */
    public static function documentColors(mixed $document): ?array
    {
        if (!\is_array($document)) {
            return null;
        }
        $views = \is_array($document['views'] ?? null) ? array_values($document['views']) : [];
        $view = null;
        foreach ($views as $v) {
            if (\is_array($v) && ($v['id'] ?? null) === ($document['defaultView'] ?? null)) {
                $view = $v;
                break;
            }
        }
        $view ??= \is_array($views[0] ?? null) ? $views[0] : null;
        $level = \is_array($view['root'] ?? null) ? [$view['root']] : [];
        for ($depth = 0; $depth < 3 && $level !== []; ++$depth) {
            $next = [];
            foreach (\array_slice($level, 0, 8) as $node) {
                if (!\is_array($node)) {
                    continue;
                }
                $style = \is_array($node['attributes'] ?? null) && \is_string($node['attributes']['style'] ?? null) ? $node['attributes']['style'] : '';
                $bg = self::styleColor($style, 'background');
                if ($bg !== null) {
                    return ['bg' => $bg, 'ink' => self::styleColor($style, 'color')];
                }
                if (\is_array($node['nodes'] ?? null)) {
                    array_push($next, ...array_values($node['nodes']));
                }
            }
            $level = $next;
        }
        $iconBg = \is_array($document['icon'] ?? null) && \is_string($document['icon']['background'] ?? null) ? trim($document['icon']['background']) : '';

        return preg_match(self::COLOR, $iconBg) === 1 ? ['bg' => $iconBg, 'ink' => null] : null;
    }

    /**
     * `page.background` du document s'il est une couleur unie (sans le module du viewer : seul fond sûr de la page).
     *
     * @return ?array{bg: string, ink: null}
     */
    public static function pageBackground(mixed $document): ?array
    {
        $bg = \is_array($document) && \is_array($document['page'] ?? null) && \is_string($document['page']['background'] ?? null) ? trim($document['page']['background']) : '';

        return preg_match(self::COLOR, $bg) === 1 && !str_starts_with($bg, 'var(') ? ['bg' => $bg, 'ink' => null] : null;
    }

    private static function styleColor(string $style, string $prop): ?string
    {
        $re = $prop === 'color' ? '/(?:^|;)\s*color\s*:\s*([^;]+)/i' : '/(?:^|;)\s*background(?:-color)?\s*:\s*([^;]+)/i';
        if (preg_match($re, $style, $m) !== 1) {
            return null;
        }
        $v = trim(preg_replace('/\s*!important$/i', '', $m[1]) ?? '');

        return preg_match(self::COLOR, $v) === 1 ? $v : null;
    }

    /**
     * @param ?array{bg?: mixed, ink?: mixed} $colors
     *
     * @return array{bg: ?string, ink: ?string}
     */
    private static function safeColors(?array $colors): array
    {
        $ok = static fn (mixed $c): ?string => \is_string($c) && preg_match(self::COLOR, $c) === 1 ? $c : null;
        $bg = $ok($colors['bg'] ?? null);
        $ink = $ok($colors['ink'] ?? null);
        if ($bg !== null && $ink === null) {
            $ink = self::isDark($bg) ? '#f2efe8' : null;
        }

        return ['bg' => $bg, 'ink' => $ink];
    }

    /**
     * Fond et encre lisibles d'un artefact (carte de partage) : encre déclarée, sinon claire sur fond sombre et
     * sombre sur fond clair ; `null` sans fond déclaré ou valide.
     *
     * @return ?array{bg: string, ink: string}
     */
    public static function pageColors(mixed $document): ?array
    {
        $colors = self::safeColors(self::documentColors($document));
        if ($colors['bg'] === null) {
            return null;
        }

        return ['bg' => $colors['bg'], 'ink' => $colors['ink'] ?? (self::isDark($colors['bg']) ? '#f2efe8' : '#141414')];
    }

    private static function isDark(string $color): bool
    {
        if (preg_match('/^#([0-9a-f]{3,8})$/i', $color, $m) === 1) {
            $hex = \strlen($m[1]) < 6 ? implode('', array_map(static fn (string $c): string => $c.$c, str_split(substr($m[1], 0, 3)))) : $m[1];
            [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
        } elseif (preg_match('/^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $color, $m) === 1) {
            [$r, $g, $b] = [(float) $m[1], (float) $m[2], (float) $m[3]];
        } else {
            return false;
        }

        return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255 < 0.5;
    }

    /** Données structurées (bloc JSON non exécuté, compatible avec la CSP sans script en ligne). */
    private static function jsonLd(array $page): string
    {
        $data = array_filter([
            '@context' => 'https://schema.org',
            '@type' => $page['type'] ?? 'CreativeWork',
            'name' => $page['title'],
            'description' => $page['description'] !== '' ? $page['description'] : null,
            'url' => $page['url'],
            'image' => $page['image'],
            'inLanguage' => 'fr',
            'dateModified' => $page['updatedAt'] ?? null,
            'isAccessibleForFree' => true,
            'isPartOf' => ['@type' => 'WebSite', 'name' => 'Artefacts', 'url' => $page['siteUrl'].'/'],
        ], static fn (mixed $v): bool => $v !== null);

        return (string) json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_AMP);
    }
}
