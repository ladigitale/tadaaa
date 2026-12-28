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
use App\Service\ArtifactDataService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Collecte `moderated` : un envoi anonyme reste invisible du public jusqu'à sa validation par un éditeur du jeu.
 * Base de test migrée requise, sinon le test est ignoré.
 */
final class ArtifactModeratedIntakeTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $ip = 0;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;
        try {
            $this->em->getConnection()->executeQuery('SELECT pending FROM artifact_records LIMIT 1');
        } catch (\Throwable $e) {
            self::markTestSkipped('Base de test indisponible ou non migrée : '.$e->getMessage());
        }
    }

    public function testProposalIsHiddenUntilApproved(): void
    {
        [$artifact, $token] = $this->artifact(2);
        [, $stranger] = $this->artifact(2);
        $slug = $artifact->getSlug();
        $url = '/api/public/artifacts/'.$slug.'/collections/communaute';
        $patch = str_repeat('1_vco_freq*2~', 1500);

        self::assertSame(201, $this->call('POST', $url.'/records', ['data' => ['nom' => 'Cave', 'p' => $patch]])[0]);
        self::assertSame([], $this->call('GET', $url)[1]['member']);
        self::assertSame([], $this->call('GET', $url, null, $stranger)[1]['member']);

        $row = $this->call('GET', $url, null, $token)[1]['member'][0];
        self::assertTrue($row['pending']);
        self::assertSame($patch, $row['data']['p']);

        $record = '/api/artifacts/'.$slug.'/collections/communaute/records/'.$row['id'];
        self::assertSame(403, $this->call('POST', $record.'/approve', null, $stranger)[0]);
        self::assertSame(401, $this->call('POST', $record.'/approve')[0]);
        self::assertSame([], $this->call('GET', $url)[1]['member']);

        self::assertSame(200, $this->call('POST', $record.'/approve', null, $token)[0]);
        $public = $this->call('GET', $url)[1]['member'];
        self::assertCount(1, $public);
        self::assertArrayNotHasKey('pending', $public[0]);

        self::assertSame(204, $this->call('DELETE', $record, null, $token)[0]);
        self::assertSame([], $this->call('GET', $url)[1]['member']);
    }

    public function testPendingQueueIsBoundedWithoutEviction(): void
    {
        [$artifact, $token] = $this->artifact(2);
        $url = '/api/public/artifacts/'.$artifact->getSlug().'/collections/communaute';
        $send = fn (string $nom): int => $this->call('POST', $url.'/records', ['data' => ['nom' => $nom, 'p' => 'a']])[0];

        self::assertSame([201, 201, 403], [$send('un'), $send('deux'), $send('trois')]);
        $rows = $this->call('GET', $url, null, $token)[1]['member'];
        self::assertCount(2, $rows);
        $this->call('POST', '/api/artifacts/'.$artifact->getSlug().'/collections/communaute/records/'.$rows[0]['id'].'/approve', null, $token);
        self::assertSame(201, $send('quatre'));
        self::assertCount(3, $this->call('GET', $url, null, $token)[1]['member']);
    }

    /** @return array{Artifact, string} */
    private function artifact(int $max): array
    {
        $owner = new User('moderation-'.bin2hex(random_bytes(6)).'@example.test', UserStatus::Active);
        $this->em->persist($owner);
        $dataset = new Dataset('Tests');
        $dataset->setOwner($owner);
        $this->em->persist($dataset);
        $document = ['schema' => 'artifacts/1', 'title' => 'T', 'defaultView' => 'v', 'views' => [['id' => 'v', 'title' => 'V', 'root' => ['nodes' => []]]],
            'data' => ['sources' => ['communaute' => ['collection' => 'communaute', 'publicRead' => true, 'intake' => [
                'fields' => ['nom' => ['type' => 'string', 'max' => 60, 'required' => true], 'p' => ['type' => 'text', 'max' => 30000, 'required' => true]],
                'permanent' => true, 'moderated' => true, 'maxRecords' => $max, 'minInterval' => 0,
            ]]]]];
        $artifact = new Artifact($dataset, $owner, 'moderation-'.bin2hex(random_bytes(6)), 'Essai');
        $artifact->setVisibility(ArtifactVisibility::Public);
        $artifact->setCurrentVersion(1);
        $this->em->persist($artifact);
        $this->em->persist(new ArtifactVersion($artifact, 1, $document, $owner));
        $this->em->flush();
        /** @var ArtifactDataService $data */
        $data = self::getContainer()->get(ArtifactDataService::class);
        $data->syncCollectionsFromDocument($artifact, $document);
        /** @var AccessTokenService $tokens */
        $tokens = self::getContainer()->get(AccessTokenService::class);

        return [$artifact, $tokens->create($owner, 'tests')['plainToken']];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function call(string $method, string $url, ?array $body = null, ?string $token = null): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '10.8.'.intdiv(++$this->ip, 250).'.'.($this->ip % 250 + 1)];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $url, server: $server, content: $body !== null ? (string) json_encode($body) : null);
        $response = $this->client->getResponse();

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }
}
