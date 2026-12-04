<?php

declare(strict_types=1);

namespace App\Tests\Service\Devices;

use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\ArtifactVisibility;
use App\Entity\Dataset;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use App\Service\DatasetAccessService;
use App\Service\Devices\ArtifactDeviceService;
use App\Service\Devices\DeviceAccountService;
use App\Service\Devices\DeviceException;
use App\Service\Devices\LgThinqClient;
use App\Service\Devices\LgThinqCredentials;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ArtifactDeviceServiceTest extends TestCase
{
    private const DOCUMENT = ['data' => ['devices' => [
        'clim' => ['provider' => 'lg-thinq', 'type' => 'DEVICE_AIR_CONDITIONER'],
    ]]];

    private const DEVICES = '{"response":[
        {"deviceId":"lave1","deviceInfo":{"deviceType":"DEVICE_WASHER","modelName":"W","alias":"Lave-linge"}},
        {"deviceId":"clim1","deviceInfo":{"deviceType":"DEVICE_AIR_CONDITIONER","modelName":"S3","alias":"Salon"}}
    ]}';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    public function testAnonymousVisitorGetsNothing(): void
    {
        $service = $this->service(ArtifactVisibility::Public, null, []);
        try {
            $service->read('telecommande', null, null, 'clim', null);
            self::fail('401 attendu');
        } catch (DeviceException $e) {
            self::assertSame(401, $e->getHttpStatus());
        }
        self::assertSame([], $this->requests, 'aucun appel à LG sans visiteur connecté');
    }

    public function testVisitorWithoutTokenIsAskedToLinkAccount(): void
    {
        $service = $this->service(ArtifactVisibility::Public, null, []);
        try {
            $service->read('telecommande', null, new User('visiteur@example.test'), 'clim', null);
            self::fail('409 attendu');
        } catch (DeviceException $e) {
            self::assertSame(409, $e->getHttpStatus());
        }
    }

    public function testReadsTheVisitorsOwnDeviceOfTheDeclaredType(): void
    {
        $visitor = new User('visiteur@example.test');
        $service = $this->service(ArtifactVisibility::Public, new LgThinqCredentials('jeton-du-visiteur', 'FR', 'cid'), [
            new MockResponse(self::DEVICES),
            new MockResponse('{"response":{"operation":{"airConOperationMode":"POWER_OFF"}}}'),
            new MockResponse('{"response":{"operation":{"airConOperationMode":"POWER_ON"}}}'),
        ]);

        $out = $service->read('telecommande', null, $visitor, 'clim', null);
        self::assertSame('clim1', $out['device']);
        self::assertCount(2, $out['devices']);
        self::assertSame('POWER_OFF', $out['state']['operation']['airConOperationMode']);
        self::assertSame('https://api-eic.lgthinq.com/devices/clim1/state', $this->requests[1][1]);
        self::assertContains('Authorization: Bearer jeton-du-visiteur', $this->requests[1][2]['headers']);

        // Liste des appareils en cache : seul l'état est relu.
        $service->read('telecommande', null, $visitor, 'clim', null);
        self::assertCount(3, $this->requests);
    }

    public function testControlSendsCommandToAnOwnedDeviceOnly(): void
    {
        $visitor = new User('visiteur@example.test');
        $service = $this->service(ArtifactVisibility::Public, new LgThinqCredentials('jeton', 'FR', 'cid'), [
            new MockResponse(self::DEVICES),
            new MockResponse('{"response":{}}'),
        ]);

        $out = $service->control('telecommande', null, $visitor, 'clim', 'clim1', ['operation' => ['airConOperationMode' => 'POWER_ON']]);
        self::assertSame(['ok' => true, 'device' => 'clim1'], $out);
        self::assertSame('POST', $this->requests[1][0]);
        self::assertSame('https://api-eic.lgthinq.com/devices/clim1/control', $this->requests[1][1]);
        self::assertSame('{"operation":{"airConOperationMode":"POWER_ON"}}', $this->requests[1][2]['body']);

        try {
            $service->control('telecommande', null, $visitor, 'clim', 'appareil-d-un-autre', ['operation' => ['airConOperationMode' => 'POWER_ON']]);
            self::fail('404 attendu');
        } catch (DeviceException $e) {
            self::assertSame(404, $e->getHttpStatus());
        }
        self::assertCount(2, $this->requests, 'pas de commande vers un appareil absent du compte');
    }

    public function testMalformedCommandIsRefusedBeforeAnyCall(): void
    {
        $service = $this->service(ArtifactVisibility::Public, new LgThinqCredentials('jeton', 'FR', 'cid'), []);
        $this->expectException(DeviceException::class);
        try {
            $service->control('telecommande', null, new User('v@example.test'), 'clim', null, ['operation' => ['airConOperationMode' => ['POWER_ON']]]);
        } finally {
            self::assertSame([], $this->requests);
        }
    }

    public function testUndeclaredDeviceAndClosedArtifactAreNotFound(): void
    {
        $service = $this->service(ArtifactVisibility::Link, new LgThinqCredentials('jeton', 'FR', 'cid'), []);
        foreach ([['clim', 'mauvais'], ['inconnu', 'secret-token']] as [$name, $k]) {
            try {
                $service->read('telecommande', $k, null, $name, null);
                self::fail('404 attendu');
            } catch (DeviceException $e) {
                self::assertSame(404, $e->getHttpStatus());
            }
        }
    }

    public function testRefusedLgTokenIsNotReportedAsTadaaaLogin(): void
    {
        $service = $this->service(ArtifactVisibility::Public, new LgThinqCredentials('jeton', 'FR', 'cid'), [
            new MockResponse('{"error":{"code":"1218","message":"Invalid token"}}', ['http_code' => 401]),
        ]);
        try {
            $service->read('telecommande', null, new User('v@example.test'), 'clim', null);
            self::fail('403 attendu');
        } catch (DeviceException $e) {
            self::assertSame(403, $e->getHttpStatus());
        }
    }

    /** @param list<MockResponse> $responses */
    private function service(ArtifactVisibility $visibility, ?LgThinqCredentials $credentials, array $responses): ArtifactDeviceService
    {
        $author = new User('auteur@example.test');
        $artifact = new Artifact(new Dataset('jeu'), $author, 'telecommande', 'Télécommande');
        $artifact->setVisibility($visibility);
        $artifact->setLiveVersion(1);
        if ($visibility === ArtifactVisibility::Link) {
            (new \ReflectionProperty(Artifact::class, 'linkToken'))->setValue($artifact, 'secret-token');
        }
        $version = new ArtifactVersion($artifact, 1, self::DOCUMENT, $author);

        $artifacts = $this->createStub(ArtifactRepository::class);
        $artifacts->method('findOneBySlug')->willReturnCallback(static fn (string $slug) => $slug === 'telecommande' ? $artifact : null);
        $versions = $this->createStub(ArtifactVersionRepository::class);
        $versions->method('findOneForArtifactVersion')->willReturn($version);
        // Artefacts publics ou à lien dans ces tests : le contrôle d'appartenance n'est jamais appelé.
        $access = (new \ReflectionClass(DatasetAccessService::class))->newInstanceWithoutConstructor();
        $accounts = $this->createStub(DeviceAccountService::class);
        $accounts->method('lgThinq')->willReturn($credentials);

        $this->requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return array_shift($responses) ?? new MockResponse('{"response":null}');
        });

        return new ArtifactDeviceService($artifacts, $versions, $access, $accounts, new LgThinqClient($http, false), new ArrayAdapter());
    }
}
