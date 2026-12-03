<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\ArtifactVisibility;
use App\Entity\Dataset;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use App\Service\ArtifactApiSourceService;
use App\Service\ArtifactApisCatalog;
use App\Service\ArtifactRenderer;
use App\Service\DatasetAccessService;
use App\Service\PublicApiFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ArtifactApiSourceServiceTest extends TestCase
{
    /** @var list<string> */
    private array $requested = [];

    private const DOCUMENT = ['data' => ['sources' => [
        'meteo' => [
            'api' => 'open-meteo', 'endpoint' => 'forecast',
            'params' => ['latitude' => '48.85', 'longitude' => '2.35', 'current' => 'temperature_2m'],
            'vary' => ['latitude' => 'geo.lat', 'longitude' => 'geo.lon'],
        ],
        'scores' => ['collection' => 'scores'],
    ]]];

    public function testFetchesDeclaredSourceWithVisitorValuesAndCaches(): void
    {
        $service = $this->service(ArtifactVisibility::Public, [new MockResponse('{"current":{"temperature_2m":12.5}}')]);

        $data = $service->read('meteo-du-jour', null, null, 'meteo', ['latitude' => '43.3', 'longitude' => '5.4', 'current' => 'evil']);
        self::assertSame(12.5, $data->current->temperature_2m);
        self::assertSame(['https://api.open-meteo.com/v1/forecast?latitude=43.3&longitude=5.4&current=temperature_2m'], $this->requested);

        // Même URL : servie par le cache, aucun nouvel appel.
        $service->read('meteo-du-jour', null, null, 'meteo', ['latitude' => '43.3', 'longitude' => '5.4']);
        self::assertCount(1, $this->requested);
    }

    public function testPrivateArtifactNeedsLinkToken(): void
    {
        $service = $this->service(ArtifactVisibility::Link, [new MockResponse('{}')]);
        self::assertEquals(new \stdClass(), $service->read('meteo-du-jour', 'secret-token', null, 'meteo', []));

        $this->expectException(NotFoundHttpException::class);
        $service->read('meteo-du-jour', 'mauvais', null, 'meteo', []);
    }

    public function testOnlyApiSourcesAreServed(): void
    {
        $service = $this->service(ArtifactVisibility::Public, []);
        $this->expectException(NotFoundHttpException::class);
        $service->read('meteo-du-jour', null, null, 'scores', []);
    }

    public function testRejectsBadVisitorValue(): void
    {
        $service = $this->service(ArtifactVisibility::Public, []);
        $this->expectException(BadRequestHttpException::class);
        $service->read('meteo-du-jour', null, null, 'meteo', ['latitude' => "1\r\nHost: x"]);
    }

    public function testUpstreamErrorAndNonJsonAreBadGateway(): void
    {
        $service = $this->service(ArtifactVisibility::Public, [new MockResponse('nope', ['http_code' => 500]), new MockResponse('<html>')]);
        foreach (['1', '2'] as $lat) {
            try {
                $service->read('meteo-du-jour', null, null, 'meteo', ['latitude' => $lat]);
                self::fail('502 attendu');
            } catch (HttpException $e) {
                self::assertSame(502, $e->getStatusCode());
            }
        }
    }

    public function testRendererCallsEachApiSourceWithItsFixedValues(): void
    {
        $service = $this->service(ArtifactVisibility::Public, [new MockResponse('{"current":{"temperature_2m":12.5}}')]);
        $renderer = new ArtifactRenderer(sys_get_temp_dir(), apiSources: $service);
        $doc = ['data' => ['sources' => [
            ...self::DOCUMENT['data']['sources'],
            // Position du visiteur obligatoire, sans valeur fixe : rien à appeler.
            'ici' => ['api' => 'open-meteo', 'endpoint' => 'forecast', 'params' => ['current' => 'temperature_2m'], 'vary' => ['latitude' => 'geo.lat', 'longitude' => 'geo.lon']],
        ]]];

        // L'outil MCP passe le document en objets (json_decode sans tableaux).
        $asObjects = json_decode((string) json_encode($doc), false);
        $asArray = (new \ReflectionMethod(ArtifactRenderer::class, 'documentArray'))->invoke(null, $asObjects);
        self::assertSame($doc, $asArray);
        $out = (new \ReflectionMethod($renderer, 'apiSourceResponses'))->invoke($renderer, $asArray);

        self::assertSame(['meteo', 'ici'], array_keys($out), 'les collections ne sont pas des sources d’API');
        self::assertSame(12.5, $out['meteo']['data']->current->temperature_2m);
        self::assertSame(['latitude' => '48.85', 'longitude' => '2.35'], $out['meteo']['fixed']);
        self::assertSame(400, $out['ici']['status']);
        self::assertSame([], $out['ici']['fixed']);
        self::assertSame(['https://api.open-meteo.com/v1/forecast?latitude=48.85&longitude=2.35&current=temperature_2m'], $this->requested);
    }

    /** @param list<MockResponse> $responses */
    private function service(ArtifactVisibility $visibility, array $responses): ArtifactApiSourceService
    {
        $user = new User('auteur@example.test');
        $artifact = new Artifact(new Dataset('jeu'), $user, 'meteo-du-jour', 'Météo');
        $artifact->setVisibility($visibility);
        $artifact->setLiveVersion(1);
        if ($visibility === ArtifactVisibility::Link) {
            $prop = new \ReflectionProperty(Artifact::class, 'linkToken');
            $prop->setValue($artifact, 'secret-token');
        }
        $version = new ArtifactVersion($artifact, 1, self::DOCUMENT, $user);

        $artifacts = $this->createMock(ArtifactRepository::class);
        $artifacts->method('findOneBySlug')->willReturnCallback(static fn (string $slug) => $slug === 'meteo-du-jour' ? $artifact : null);
        $versions = $this->createMock(ArtifactVersionRepository::class);
        $versions->method('findOneForArtifactVersion')->willReturn($version);
        // Aucun visiteur connecté dans ces tests : le contrôle d'appartenance n'est jamais appelé.
        $access = (new \ReflectionClass(DatasetAccessService::class))->newInstanceWithoutConstructor();

        $this->requested = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->requested[] = $url;

            return array_shift($responses) ?? new MockResponse('{}');
        });
        $catalog = new ArtifactApisCatalog(\dirname(__DIR__, 2).'/config/artifacts/apis-catalog.json');

        return new ArtifactApiSourceService($artifacts, $versions, $access, $catalog, new PublicApiFetcher($catalog, $http, new ArrayAdapter(), false));
    }
}
