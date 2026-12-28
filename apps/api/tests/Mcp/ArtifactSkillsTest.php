<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Mcp\Skill\SkillLoader;
use App\Mcp\Skill\SkillsRequestListener;
use App\Service\ArtifactDocumentValidator;
use App\Service\ArtifactScriptsCatalog;
use App\Service\ArtifactSkills;
use Mcp\Capability\Registry;
use PHPUnit\Framework\TestCase;

/**
 * Skills servies sur MCP (extension io.modelcontextprotocol/skills, SEP-2640) : frontmatter YAML valide, nom =
 * dernier segment de l'URI, manifeste complet avec empreintes, ressources enregistrées, skills/list et skills/get.
 */
final class ArtifactSkillsTest extends TestCase
{
    private static function config(): string
    {
        return \dirname(__DIR__, 2).'/config/artifacts';
    }

    private static function skills(): ArtifactSkills
    {
        $dir = self::config();
        $validator = new ArtifactDocumentValidator($dir.'/catalog.json', $dir.'/sdui.schema.json', new ArtifactScriptsCatalog($dir.'/scripts-catalog.json'));

        return new ArtifactSkills($validator, $dir.'/skills');
    }

    public function testEverySkillFollowsTheAgentSkillsFormat(): void
    {
        $all = self::skills()->all();
        self::assertArrayHasKey('demarrer', $all);
        foreach (['creer-artefact', 'modifier-artefact', 'tester-artefact', 'publier-artefact', 'corriger-erreurs', 'design', 'jeu', '3d', 'audio', 'donnees'] as $name) {
            self::assertArrayHasKey($name, $all, $name);
        }

        foreach ($all as $name => $skill) {
            // Frontmatter : YAML strict (un « : » non cité casse les lecteurs de skills), name et description.
            $front = ArtifactSkills::frontmatter($skill['files']['SKILL.md']);
            self::assertSame($skill['frontmatter'], $front, $name.' : frontmatter relu identique');
            self::assertSame($name, $front['name'] ?? null);
            self::assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name);
            self::assertLessThanOrEqual(64, \strlen($name));
            self::assertIsString($front['description'] ?? null, $name);
            self::assertGreaterThan(40, mb_strlen($front['description']), $name.' : description trop courte pour décider');
            self::assertLessThanOrEqual(1024, mb_strlen($front['description']), $name);
            // Dernier segment du chemin = nom.
            self::assertSame($name, basename($skill['path']));
            self::assertNotSame('', ArtifactSkills::body($skill['files']['SKILL.md']));
        }
    }

    public function testEntriesCarryACompleteManifest(): void
    {
        $skills = self::skills();
        $entry = ArtifactSkills::entry($skills->byName('demarrer') ?? []);
        self::assertSame('skill://demarrer/SKILL.md', $entry['uri']);
        $uris = array_column($entry['resources'], 'uri');
        self::assertSame('skill://demarrer/SKILL.md', $uris[0]);
        self::assertContains('skill://demarrer/references/outils.md', $uris);
        foreach ($entry['resources'] as $r) {
            $content = $skills->read($r['uri']);
            self::assertNotNull($content);
            self::assertSame('sha256:'.hash('sha256', $content), $r['digest']);
            self::assertSame(\strlen($content), $r['size']);
        }
        self::assertSame('briques/3d', $skills->byName('3d')['path'] ?? null);
        self::assertNotNull($skills->byUri('skill://actions/modifier-artefact/SKILL.md'));
    }

    /** Fiches de direction : toutes au sommaire, polices valides, palette de zone complète et lisible. */
    public function testDirectionsAreCompleteAndReadable(): void
    {
        $files = self::skills()->byName('directions')['files'] ?? [];
        preg_match_all('/^\| `([a-z-]+)` \|/m', $files['SKILL.md'], $m);
        $ids = $m[1];
        sort($ids);
        $sheets = array_map(static fn (string $f): string => basename($f, '.md'), array_values(array_diff(array_keys($files), ['SKILL.md', 'references/importer-design-md.md'])));
        self::assertGreaterThanOrEqual(12, \count($ids));
        self::assertSame($ids, $sheets);

        foreach ($ids as $id) {
            $text = $files['references/'.$id.'.md'];
            foreach (['À poser', 'Typographie', 'Forme', 'Motif signature', 'Mouvement', 'À éviter ici'] as $title) {
                self::assertStringContainsString('## '.$title."\n", $text, $id);
            }
            self::assertSame(1, preg_match('/```json\n(.+)\n```/', $text, $json), $id);
            $fonts = json_decode($json[1], true, 4, \JSON_THROW_ON_ERROR);
            self::assertLessThanOrEqual(4, \count($fonts));
            foreach ($fonts as $font) {
                self::assertMatchesRegularExpression(ArtifactDocumentValidator::FONT_SPEC, $font, $id);
                self::assertGreaterThan(1, substr_count($text, explode(':', $font)[0]), $id.' : police déclarée mais inutilisée');
            }
            preg_match_all('/(--sc-[a-z0-9-]+):([^;\n]+)/', (string) strstr($text, '```css'), $vars);
            $v = array_combine($vars[1], $vars[2]);
            self::assertStringContainsString('`page.background` : `'.$v['--sc-base'].'`', $text, $id);
            foreach ([50, 100, 200, 300, 400, 500, 600, 700, 800, 900] as $n) {
                self::assertArrayHasKey('--sc-base-'.$n, $v, $id);
            }
            foreach (['bg', 'color', 'c', 'border-color'] as $n) {
                self::assertArrayHasKey('--sc-input-'.$n, $v, $id);
            }
            self::assertGreaterThanOrEqual(7, self::contrast($v['--sc-base-content'], $v['--sc-base']), $id.' : texte');
            self::assertGreaterThanOrEqual(4.5, self::contrast($v['--sc-input-color'], $v['--sc-input-bg']), $id.' : champ');
            foreach (['primary' => 4.5, 'secondary' => 4.5, 'info' => 3, 'success' => 3, 'warning' => 3, 'danger' => 3] as $n => $min) {
                self::assertGreaterThanOrEqual($min, self::contrast($v['--sc-'.$n], $v['--sc-base']), $id.' : '.$n);
                self::assertGreaterThanOrEqual(4.5, self::contrast($v['--sc-'.$n.'-content'], $v['--sc-'.$n]), $id.' : texte sur '.$n);
            }
        }
    }

    /** Rapport de contraste WCAG de deux couleurs `#rrggbb`. */
    private static function contrast(string $a, string $b): float
    {
        $lum = static function (string $hex): float {
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $hex);
            $l = 0.0;
            foreach ([0.2126, 0.7152, 0.0722] as $i => $w) {
                $u = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
                $l += $w * ($u <= 0.04045 ? $u / 12.92 : (($u + 0.055) / 1.055) ** 2.4);
            }

            return $l;
        };
        [$x, $y] = [$lum($a), $lum($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    public function testSkillsReferencedByThePilotExist(): void
    {
        $skills = self::skills();
        $root = \dirname(__DIR__, 2);
        $texts = [
            'mcp.yaml' => (string) file_get_contents($root.'/config/packages/mcp.yaml'),
            'prompts' => (string) file_get_contents($root.'/src/Mcp/Prompt/ArtifactPrompts.php'),
            'demarrer' => $skills->byName('demarrer')['files']['SKILL.md'] ?? '',
        ];
        $seen = 0;
        foreach ($texts as $source => $text) {
            preg_match_all('#skill://([a-z0-9/-]+?)(?:/SKILL\.md)?(?=[\s,;)."`]|$)#', $text, $m);
            foreach ($m[1] as $path) {
                ++$seen;
                self::assertNotNull($skills->byUri('skill://'.$path.'/SKILL.md'), $source.' cite skill://'.$path);
            }
        }
        self::assertGreaterThan(10, $seen);

        // Noms cités dans les tableaux et listes du pilote (`nom`).
        $pilot = ArtifactSkills::body($texts['demarrer']);
        $sections = preg_split('/^## /m', $pilot) ?: [];
        foreach ($sections as $section) {
            if (!preg_match('/^(1|2|3)\./', $section)) {
                continue;
            }
            preg_match_all('/`([a-z0-9-]+)`/', $section, $m);
            foreach ($m[1] as $name) {
                self::assertNotNull($skills->byName($name), 'demarrer cite '.$name);
            }
        }
    }

    public function testAtelierPromptNamesExistingSkills(): void
    {
        $prompt = \App\Agent\SystemPrompt::artifacts(new \DateTimeImmutable(), [], '', '');
        self::assertStringContainsString('get_artifact_skill', $prompt);
        preg_match('/get_artifact_skill\(name=(.*?)…\)/s', $prompt, $m);
        preg_match_all('/"([a-z0-9-]+)"/', $m[1] ?? '', $names);
        preg_match_all('/\b(modifier-artefact|tester-artefact|corriger-erreurs)\b/', $prompt, $actions);
        $skills = self::skills();
        self::assertGreaterThan(10, \count($names[1]));
        foreach ([...$names[1], ...$actions[1]] as $name) {
            self::assertNotNull($skills->byName($name), 'prompt de l\'atelier : '.$name);
        }
        self::assertContains(\App\Mcp\Tool\GetArtifactSkillTool::class, \App\Agent\ToolboxFactory::ARTIFACT_TOOLS);
    }

    public function testLoaderRegistersOneResourcePerFile(): void
    {
        $skills = self::skills();
        $registry = new Registry();
        (new SkillLoader($skills))->load($registry);
        $count = 0;
        foreach ($skills->all() as $skill) {
            $count += \count($skill['files']);
        }
        $resources = $registry->getResources();
        self::assertCount($count, $resources->references);
        $main = $registry->getResource('skill://design/SKILL.md');
        self::assertSame('design', $main->resource->name);
        self::assertSame('text/markdown', $main->resource->mimeType);
    }

    public function testSkillsListAndGet(): void
    {
        $listener = new SkillsRequestListener(self::skills());
        $list = $listener->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'skills/list']);
        self::assertSame('complete', $list['result']['resultType']);
        self::assertGreaterThan(30, \count($list['result']['skills']));
        self::assertArrayHasKey('ttlMs', $list['result']);

        $get = $listener->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'skills/get', 'params' => ['uri' => 'skill://briques/audio/SKILL.md']]);
        self::assertSame('audio', $get['result']['skill']['frontmatter']['name']);

        $dir = $listener->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/directory/read', 'params' => ['uri' => 'skill://demarrer']]);
        self::assertSame(['SKILL.md', 'references'], array_column($dir['result']['resources'], 'name'));
        self::assertSame('inode/directory', $dir['result']['resources'][1]['mimeType']);
        $refs = $listener->handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/directory/read', 'params' => ['uri' => 'skill://demarrer/references']]);
        self::assertSame('skill://demarrer/references/outils.md', $refs['result']['resources'][0]['uri']);
        $prefix = $listener->handle(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/directory/read', 'params' => ['uri' => 'skill://actions']]);
        self::assertContains('modifier-artefact', array_column($prefix['result']['resources'], 'name'));
        $file = $listener->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/directory/read', 'params' => ['uri' => 'skill://demarrer/SKILL.md']]);
        self::assertSame(-32602, $file['error']['code']);

        $missing = $listener->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'skills/get', 'params' => ['uri' => 'skill://inconnue/SKILL.md']]);
        self::assertSame(-32602, $missing['error']['code']);
    }

    public function testCatalogRulesServeActionSkills(): void
    {
        $dir = self::config();
        $validator = new ArtifactDocumentValidator($dir.'/catalog.json', $dir.'/sdui.schema.json', new ArtifactScriptsCatalog($dir.'/scripts-catalog.json'));
        $payload = $validator->mcpCatalogPayload(true, ['__none__'], ['design', 'modifier-artefact'], false);
        self::assertArrayHasKey('design', $payload['skills']);
        self::assertArrayHasKey('modifier-artefact', $payload['skills']);
        // Le sommaire de l'atelier ne liste que les skills de conception.
        self::assertSame(ArtifactDocumentValidator::SKILLS, array_values(array_intersect(ArtifactDocumentValidator::SKILLS, array_keys($validator->skills()))));
        self::assertArrayNotHasKey('modifier-artefact', $validator->skills());
    }
}
