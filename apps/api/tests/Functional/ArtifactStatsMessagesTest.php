<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\ArtifactVisibility;
use App\Entity\Dataset;
use App\Entity\User;
use App\Entity\UserStatus;
use App\Service\AccessTokenService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Statistiques d'usage et messages des visiteurs, de bout en bout (routes publiques du viewer, lecture des
 * membres, suppression en cascade). Base de test PostgreSQL migrée requise
 * (`bin/console doctrine:migrations:migrate --env=test`) : sinon les tests sont ignorés.
 */
final class ArtifactStatsMessagesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $owner;
    private string $token;
    private int $ip = 0;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Même noyau (et même EntityManager) pour toutes les requêtes du test.
        $this->client->disableReboot();
        $container = self::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $this->em = $em;
        try {
            $this->em->getConnection()->executeQuery('SELECT 1 FROM artifact_stat_days LIMIT 1');
        } catch (\Throwable $e) {
            self::markTestSkipped('Base de test indisponible ou non migrée : '.$e->getMessage());
        }

        $this->owner = new User('stats-'.bin2hex(random_bytes(6)).'@example.test', UserStatus::Active);
        $this->em->persist($this->owner);
        $this->em->flush();
        /** @var AccessTokenService $tokens */
        $tokens = $container->get(AccessTokenService::class);
        $this->token = $tokens->create($this->owner, 'tests')['plainToken'];
    }

    public function testOpenTimeAndTrackAreCounted(): void
    {
        $artifact = $this->artifact(['stats' => ['track' => ['niveau' => 'game.depth']]]);
        $slug = $artifact->getSlug();

        // Corps JSON en text/plain (envoi keepalive du viewer, sans requête préliminaire CORS).
        self::assertSame(204, $this->stats($slug, ['kind' => 'open', 'device' => 'mobile', 'ref' => 'Instagram.com'])->getStatusCode());
        $this->stats($slug, ['kind' => 'open', 'device' => 'desktop']);
        $this->stats($slug, ['kind' => 'open', 'device' => 'mobile', 'ref' => '']);
        $this->stats($slug, ['kind' => 'time', 'ms' => 5_000]);
        $this->stats($slug, ['kind' => 'time', 'ms' => 90_000]);
        $this->stats($slug, ['kind' => 'time', 'ms' => 120_000]);
        $this->stats($slug, ['kind' => 'track', 'name' => 'niveau', 'value' => '4']);
        $this->stats($slug, ['kind' => 'track', 'name' => 'niveau', 'value' => 4]);
        $this->stats($slug, ['kind' => 'track', 'name' => 'niveau', 'value' => str_repeat('x', 40)]);
        // Nom non déclaré : 204 silencieux, rien de compté.
        self::assertSame(204, $this->stats($slug, ['kind' => 'track', 'name' => 'secret', 'value' => '1'])->getStatusCode());
        // Aperçu d'un brouillon : rien de compté.
        self::assertSame(204, $this->stats($slug, ['kind' => 'open', 'device' => 'mobile'], '?draft=1')->getStatusCode());

        $stats = $this->memberJson('GET', '/api/artifacts/'.$artifact->getId()->toRfc4122().'/stats?days=7');
        self::assertCount(7, $stats['days']);
        self::assertSame(['day' => gmdate('Y-m-d'), 'open' => 3], end($stats['days']));
        self::assertSame(3, $stats['totals']['open']);
        self::assertSame(['mobile' => 2, 'desktop' => 1], $stats['device']);
        self::assertSame(['direct' => 2, 'instagram.com' => 1], $stats['ref']);
        self::assertSame(1, $stats['time']['buckets']['<10s']);
        self::assertSame(2, $stats['time']['buckets']['1-3m']);
        self::assertSame('1-3m', $stats['time']['median']);
        self::assertSame(['4' => 2, str_repeat('x', 32) => 1], $stats['track']['niveau']);
        self::assertArrayNotHasKey('secret', $stats['track']);
    }

    public function testTrackValuesAreCappedPerDay(): void
    {
        $artifact = $this->artifact(['stats' => ['track' => ['fin' => 'hud.endKind']]]);
        for ($i = 0; $i < 66; ++$i) {
            $this->stats($artifact->getSlug(), ['kind' => 'track', 'name' => 'fin', 'value' => 'v'.$i]);
        }
        $this->stats($artifact->getSlug(), ['kind' => 'track', 'name' => 'fin', 'value' => 'v3']);

        $track = $this->memberJson('GET', '/api/artifacts/'.$artifact->getSlug().'/stats')['track']['fin'];
        self::assertCount(65, $track);
        self::assertSame(2, $track['autre']);
        self::assertSame(2, $track['v3']);
        self::assertArrayNotHasKey('v64', $track);
    }

    public function testInvalidStatsBodiesAndAccess(): void
    {
        $artifact = $this->artifact([]);
        $slug = $artifact->getSlug();
        self::assertSame(400, $this->stats($slug, 'pas du json')->getStatusCode());
        self::assertSame(400, $this->stats($slug, ['kind' => 'clic'])->getStatusCode());
        self::assertSame(400, $this->stats($slug, ['kind' => 'open', 'device' => 'tv'])->getStatusCode());
        self::assertSame(400, $this->stats($slug, ['kind' => 'open', 'ref' => 'https://exemple.fr/page'])->getStatusCode());
        self::assertSame(400, $this->stats($slug, ['kind' => 'time', 'ms' => -1])->getStatusCode());

        $link = $this->artifact([], ArtifactVisibility::Link);
        self::assertSame(404, $this->stats($link->getSlug(), ['kind' => 'open'])->getStatusCode());
        self::assertSame(204, $this->stats($link->getSlug(), ['kind' => 'open'], '?k='.$link->getLinkToken())->getStatusCode());

        $private = $this->artifact([], ArtifactVisibility::Private);
        self::assertSame(404, $this->stats($private->getSlug(), ['kind' => 'open'])->getStatusCode());
    }

    public function testStatsRateLimit(): void
    {
        $slug = $this->artifact([])->getSlug();
        $codes = [];
        for ($i = 0; $i < 61; ++$i) {
            $codes[] = $this->stats($slug, ['kind' => 'time', 'ms' => 1000], '', '10.9.9.9')->getStatusCode();
        }
        self::assertSame(204, $codes[59]);
        self::assertSame(429, $codes[60]);
    }

    public function testCorsFromTheViewerAndOtherSites(): void
    {
        $slug = $this->artifact(['messages' => ['enabled' => true]])->getSlug();
        // POST text/plain (requête simple, sans préliminaire) depuis l'origine du viewer.
        $this->client->request('POST', '/api/public/artifacts/'.$slug.'/stats', server: [
            'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
            'HTTP_ORIGIN' => 'http://localhost:3300',
            'REMOTE_ADDR' => $this->nextIp(),
        ], content: '{"kind":"open","device":"mobile"}');
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        self::assertSame('http://localhost:3300', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));

        // Préliminaire du POST JSON des messages, depuis le viewer puis depuis un site qui intègre l'artefact.
        foreach (['http://localhost:3300' => 'http://localhost:3300', 'https://blog.example' => '*'] as $origin => $allowed) {
            $this->client->request('OPTIONS', '/api/public/artifacts/'.$slug.'/messages', server: [
                'HTTP_ORIGIN' => $origin,
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
                'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
            ]);
            $response = $this->client->getResponse();
            self::assertLessThan(300, $response->getStatusCode());
            self::assertSame($allowed, $response->headers->get('Access-Control-Allow-Origin'));
            self::assertStringContainsStringIgnoringCase('POST', (string) $response->headers->get('Access-Control-Allow-Methods'));
        }
    }

    public function testMessagesAcceptedRefusedAndLimited(): void
    {
        $closed = $this->artifact([]);
        self::assertSame(403, $this->message($closed->getSlug(), ['text' => 'Bonjour'])->getStatusCode());

        $artifact = $this->artifact(['messages' => ['enabled' => true]]);
        $slug = $artifact->getSlug();
        $response = $this->message($slug, ['text' => "  <b>Bravo</b>\npour ce jeu  ", 'contact' => 'lea@example.test']);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['ok' => true], json_decode((string) $response->getContent(), true));
        self::assertSame(400, $this->message($slug, ['text' => str_repeat('a', 1001)])->getStatusCode());
        self::assertSame(400, $this->message($slug, ['text' => '   '])->getStatusCode());
        self::assertSame(400, $this->message($slug, ['text' => 'ok', 'contact' => str_repeat('c', 121)])->getStatusCode());

        // 3 messages / 10 min par IP et par artefact.
        $ip = '10.8.8.8';
        foreach ([201, 201, 201, 429] as $expected) {
            self::assertSame($expected, $this->message($slug, ['text' => 'encore'], $ip)->getStatusCode());
        }

        // Au plus 1000 messages non lus stockés.
        $this->db()->executeStatement(
            "INSERT INTO artifact_messages (id, artifact_id, text, created_at) SELECT gen_random_uuid(), :a, 'x', NOW() FROM generate_series(1, 1000)",
            ['a' => $artifact->getId()->toRfc4122()],
        );
        self::assertSame(429, $this->message($slug, ['text' => 'de trop'])->getStatusCode());

        $list = $this->memberJson('GET', '/api/artifacts/'.$slug.'/messages?limit=5');
        self::assertSame(1004, $list['unread']);
        self::assertCount(5, $list['member']);
    }

    public function testMembersReadMarkAndDeleteMessages(): void
    {
        $artifact = $this->artifact(['messages' => ['enabled' => true]]);
        $slug = $artifact->getSlug();
        $this->message($slug, ['text' => 'Premier']);
        $this->message($slug, ['text' => '<script>alert(1)</script>', 'contact' => 'pseudo']);

        // Anonyme refusé.
        $this->client->request('GET', '/api/artifacts/'.$slug.'/messages');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/api/artifacts/'.$slug.'/stats');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        // Autre compte sans droit sur le jeu : refusé.
        $other = new User('autre-'.bin2hex(random_bytes(6)).'@example.test', UserStatus::Active);
        $this->em->persist($other);
        $this->em->flush();
        /** @var AccessTokenService $tokens */
        $tokens = self::getContainer()->get(AccessTokenService::class);
        $otherToken = $tokens->create($other, 'tests')['plainToken'];
        $this->client->request('GET', '/api/artifacts/'.$slug.'/messages', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$otherToken]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $list = $this->memberJson('GET', '/api/artifacts/'.$slug.'/messages');
        self::assertSame(2, $list['total']);
        self::assertSame('<script>alert(1)</script>', $list['member'][0]['text']);
        self::assertSame('pseudo', $list['member'][0]['contact']);
        self::assertFalse($list['member'][0]['read']);
        $id = $list['member'][1]['id'];

        $patched = $this->memberJson('PATCH', '/api/artifacts/'.$slug.'/messages/'.$id, ['read' => true]);
        self::assertTrue($patched['read']);
        $unread = $this->memberJson('GET', '/api/artifacts/'.$slug.'/messages?unread=1');
        self::assertSame(1, $unread['unread']);
        self::assertCount(1, $unread['member']);

        $this->member('DELETE', '/api/artifacts/'.$slug.'/messages/'.$id);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->member('DELETE', '/api/artifacts/'.$slug.'/messages/'.$id);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame(1, $this->memberJson('GET', '/api/artifacts/'.$slug.'/messages')['total']);
    }

    public function testDeletingTheArtifactDeletesStatsAndMessages(): void
    {
        $artifact = $this->artifact(['messages' => ['enabled' => true]]);
        $this->stats($artifact->getSlug(), ['kind' => 'open', 'device' => 'mobile']);
        $this->message($artifact->getSlug(), ['text' => 'Bonjour']);
        $id = $artifact->getId()->toRfc4122();
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM artifact_stat_days WHERE artifact_id = ?', [$id]));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM artifact_messages WHERE artifact_id = ?', [$id]));

        $this->member('DELETE', '/api/artifacts/'.$id);
        self::assertLessThan(300, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM artifact_stat_days WHERE artifact_id = ?', [$id]));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM artifact_messages WHERE artifact_id = ?', [$id]));
    }

    /** @param array<string, mixed> $data section `data` de la version en ligne */
    private function artifact(array $data, ArtifactVisibility $visibility = ArtifactVisibility::Public): Artifact
    {
        // Le gestionnaire d'entités peut avoir été vidé par une requête précédente : compte relu.
        $owner = $this->em->find(User::class, $this->owner->getId()) ?? throw new \LogicException('Compte de test absent.');
        $dataset = new Dataset('Artefacts '.bin2hex(random_bytes(4)));
        $dataset->setOwner($owner);
        $this->em->persist($dataset);
        $artifact = new Artifact($dataset, $owner, 'stats-'.bin2hex(random_bytes(6)), 'Essai');
        $artifact->setVisibility($visibility);
        if ($visibility === ArtifactVisibility::Link) {
            $artifact->setLinkToken(bin2hex(random_bytes(12)));
        }
        $artifact->setCurrentVersion(1);
        $this->em->persist($artifact);
        $document = ['schema' => 'artifacts/1', 'views' => [['id' => 'main', 'root' => ['tagName' => 'div']]]];
        if ($data !== []) {
            $document['data'] = $data;
        }
        $this->em->persist(new ArtifactVersion($artifact, 1, $document, $owner));
        $this->em->flush();

        return $artifact;
    }

    /** Envoi du viewer : JSON brut en text/plain, une IP par requête sauf `$ip` (limite de débit à part). */
    private function stats(string $slug, mixed $body, string $query = '', ?string $ip = null): \Symfony\Component\HttpFoundation\Response
    {
        $this->client->request('POST', '/api/public/artifacts/'.$slug.'/stats'.$query, server: [
            'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
            'REMOTE_ADDR' => $ip ?? $this->nextIp(),
        ], content: \is_string($body) ? $body : (string) json_encode($body));

        return $this->client->getResponse();
    }

    private function message(string $slug, mixed $body, ?string $ip = null): \Symfony\Component\HttpFoundation\Response
    {
        $this->client->request('POST', '/api/public/artifacts/'.$slug.'/messages', server: [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $ip ?? $this->nextIp(),
        ], content: (string) json_encode($body));

        return $this->client->getResponse();
    }

    /** @param array<string, mixed>|null $body */
    private function member(string $method, string $uri, ?array $body = null): void
    {
        $this->client->request($method, $uri, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ], content: $body === null ? null : (string) json_encode($body));
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function memberJson(string $method, string $uri, ?array $body = null): array
    {
        $this->member($method, $uri, $body);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        /** @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true);
    }

    private function nextIp(): string
    {
        ++$this->ip;

        return sprintf('10.%d.%d.%d', random_int(0, 250), intdiv($this->ip, 250), $this->ip % 250);
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }
}
