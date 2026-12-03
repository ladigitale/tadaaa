<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ArtifactApisCatalog;
use PHPUnit\Framework\TestCase;

final class ArtifactApisCatalogTest extends TestCase
{
    private ArtifactApisCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = new ArtifactApisCatalog(\dirname(__DIR__, 2).'/config/artifacts/apis-catalog.json');
    }

    public function testEveryEntryIsWellFormed(): void
    {
        $raw = json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/config/artifacts/apis-catalog.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNotSame([], $raw['apis']);
        foreach ($raw['apis'] as $id => $api) {
            $base = parse_url($api['baseUrl']);
            self::assertSame('https', $base['scheme'], $id);
            self::assertArrayNotHasKey('path', $base, $id);
            self::assertArrayNotHasKey('query', $base, $id);
            self::assertArrayHasKey($api['category'], $raw['categories'], $id);
            foreach ($api['endpoints'] as $eid => $endpoint) {
                self::assertStringStartsWith('/', $endpoint['path'], "$id/$eid");
                // Chaque exemple doit produire une URL valide : le catalogue ne ment pas.
                $example = $endpoint['example'] ?? [];
                $pathNames = $endpoint['pathParams'] ?? [];
                $built = $this->catalog->buildUrl(
                    $id,
                    $eid,
                    array_intersect_key($example, array_flip($pathNames)),
                    array_diff_key($example, array_flip($pathNames)),
                );
                self::assertStringStartsWith($api['baseUrl'].'/', $built['url'], "$id/$eid");
            }
        }
    }

    public function testBuildsUrlWithEncodedPathAndQuery(): void
    {
        $built = $this->catalog->buildUrl('wikipedia-fr', 'summary', ['title' => 'Léonard de Vinci']);
        self::assertSame('https://fr.wikipedia.org/api/rest_v1/page/summary/L%C3%A9onard%20de%20Vinci', $built['url']);

        $built = $this->catalog->buildUrl('open-meteo', 'forecast', [], ['latitude' => 48.85, 'longitude' => '2.35', 'current' => 'temperature_2m,wind_speed_10m']);
        self::assertSame('https://api.open-meteo.com/v1/forecast?latitude=48.85&longitude=2.35&current=temperature_2m%2Cwind_speed_10m', $built['url']);
        self::assertSame('api.open-meteo.com', $built['host']);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>}> */
    public static function rejectedCalls(): iterable
    {
        yield 'api inconnue' => ['evil', 'x', [], []];
        yield 'endpoint inconnu' => ['open-meteo', 'admin', [], []];
        yield 'paramètre non listé' => ['open-meteo', 'forecast', [], ['latitude' => '1', 'longitude' => '2', 'callback' => 'x']];
        yield 'paramètre obligatoire absent' => ['open-meteo', 'forecast', [], ['latitude' => '1']];
        yield 'variable de chemin absente' => ['wikipedia-fr', 'summary', [], []];
        yield 'variable de chemin inconnue' => ['wikipedia-fr', 'summary', ['title' => 'a', 'host' => 'b'], []];
        yield 'traversée de chemin' => ['wikipedia-fr', 'summary', ['title' => '..'], []];
        yield 'barre oblique dans le chemin' => ['wikipedia-fr', 'summary', ['title' => 'a/../../x'], []];
        yield 'encodage déjà appliqué' => ['wikipedia-fr', 'summary', ['title' => '%2e%2e'], []];
        yield 'hors liste fermée' => ['usgs-earthquakes', 'feed', ['feed' => 'all_month'], []];
        yield 'valeur non scalaire' => ['open-meteo', 'forecast', [], ['latitude' => ['1'], 'longitude' => '2']];
        yield 'valeur trop longue' => ['open-meteo', 'forecast', [], ['latitude' => str_repeat('9', 300), 'longitude' => '2']];
        yield 'caractère de contrôle' => ['open-meteo', 'forecast', [], ['latitude' => "1\r\nHost: x", 'longitude' => '2']];
    }

    /**
     * @dataProvider rejectedCalls
     *
     * @param array<string, mixed> $pathParams
     * @param array<string, mixed> $params
     */
    public function testRejectsUnsafeCalls(string $api, string $endpoint, array $pathParams, array $params): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->catalog->buildUrl($api, $endpoint, $pathParams, $params);
    }

    public function testSearchReturnsIndexThenDetail(): void
    {
        $index = $this->catalog->search();
        self::assertGreaterThan(10, $index['count']);
        self::assertArrayHasKey('hint', $index);
        self::assertIsArray($index['apis'][0]['endpoints']);
        self::assertIsString($index['apis'][0]['endpoints'][0]);

        $detail = $this->catalog->search('météo');
        self::assertSame('open-meteo', $detail['apis'][0]['id']);
        self::assertArrayHasKey('example', $detail['apis'][0]['endpoints'][0]);

        self::assertSame(0, $this->catalog->search('zzzinconnu')['count']);
    }

    public function testValidatesArtifactSource(): void
    {
        $ok = [
            'api' => 'open-meteo', 'endpoint' => 'forecast',
            'params' => ['current' => 'temperature_2m', 'timezone' => 'auto'],
            'vary' => ['latitude' => 'geo.lat', 'longitude' => 'geo.lon'],
            'key' => 'current', 'refresh' => 600,
        ];
        self::assertSame([], $this->catalog->validateSource($ok));
        // Chemin de page variable : wikipedia, titre pris dans un champ.
        self::assertSame([], $this->catalog->validateSource(['api' => 'wikipedia-fr', 'endpoint' => 'summary', 'vary' => ['title' => 'choix.titre']]));
        // Valeur fixe d'un paramètre obligatoire, sans vary.
        self::assertSame([], $this->catalog->validateSource(['api' => 'open-meteo', 'endpoint' => 'forecast', 'params' => ['latitude' => '48.85', 'longitude' => '2.35']]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function rejectedSources(): iterable
    {
        yield 'api inconnue' => [['api' => 'evil', 'endpoint' => 'x']];
        yield 'endpoint inconnu' => [['api' => 'open-meteo', 'endpoint' => 'admin']];
        yield 'obligatoire absent' => [['api' => 'open-meteo', 'endpoint' => 'forecast', 'params' => ['latitude' => '1']]];
        yield 'paramètre non listé' => [['api' => 'open-meteo', 'endpoint' => 'forecast', 'params' => ['latitude' => '1', 'longitude' => '2', 'callback' => 'x']]];
        yield 'vary inconnu' => [['api' => 'open-meteo', 'endpoint' => 'forecast', 'params' => ['latitude' => '1', 'longitude' => '2'], 'vary' => ['host' => 'a.b']]];
        yield 'vary pas un chemin' => [['api' => 'open-meteo', 'endpoint' => 'forecast', 'vary' => ['latitude' => 'https://x', 'longitude' => 'geo.lon']]];
        yield 'vary en liste' => [['api' => 'open-meteo', 'endpoint' => 'forecast', 'vary' => ['latitude']]];
        yield 'clé en trop' => [['api' => 'open-meteo', 'endpoint' => 'forecast', 'params' => ['latitude' => '1', 'longitude' => '2'], 'url' => 'https://x']];
        yield 'chemin fixe dangereux' => [['api' => 'wikipedia-fr', 'endpoint' => 'summary', 'pathParams' => ['title' => '..']]];
    }

    /**
     * @dataProvider rejectedSources
     *
     * @param array<string, mixed> $src
     */
    public function testRejectsBadSources(array $src): void
    {
        self::assertNotSame([], $this->catalog->validateSource($src));
    }

    public function testVisitorOnlyChangesVaryParams(): void
    {
        $src = [
            'api' => 'open-meteo', 'endpoint' => 'forecast',
            'params' => ['latitude' => '48.85', 'longitude' => '2.35', 'current' => 'temperature_2m'],
            'vary' => ['latitude' => 'geo.lat', 'longitude' => 'geo.lon'],
        ];
        // Valeurs du visiteur pour vary ; « current » et un paramètre inconnu sont ignorés.
        $built = $this->catalog->buildSourceUrl($src, ['latitude' => '43.3', 'longitude' => '5.4', 'current' => 'evil', 'callback' => 'x']);
        self::assertSame('https://api.open-meteo.com/v1/forecast?latitude=43.3&longitude=5.4&current=temperature_2m', $built['url']);
        // Valeur vide : la valeur fixe reste.
        $built = $this->catalog->buildSourceUrl($src, ['latitude' => '', 'longitude' => null]);
        self::assertStringContainsString('latitude=48.85&longitude=2.35', $built['url']);
        // Le chemin d'une page varie, mais reste encodé et vérifié.
        $wiki = ['api' => 'wikipedia-fr', 'endpoint' => 'summary', 'vary' => ['title' => 'choix.titre']];
        self::assertSame('https://fr.wikipedia.org/api/rest_v1/page/summary/Tours', $this->catalog->buildSourceUrl($wiki, ['title' => 'Tours'])['url']);
        $this->expectException(\InvalidArgumentException::class);
        $this->catalog->buildSourceUrl($wiki, ['title' => '../../admin']);
    }

    public function testVisitorValueStillChecked(): void
    {
        $src = ['api' => 'open-meteo', 'endpoint' => 'forecast', 'vary' => ['latitude' => 'geo.lat', 'longitude' => 'geo.lon']];
        $this->expectException(\InvalidArgumentException::class);
        $this->catalog->buildSourceUrl($src, ['latitude' => "1\r\nHost: x", 'longitude' => '2']);
    }
}
