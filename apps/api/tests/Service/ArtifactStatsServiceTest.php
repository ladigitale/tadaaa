<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ArtifactMessageService;
use App\Service\ArtifactStatsService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ArtifactStatsServiceTest extends TestCase
{
    public function testTimeBuckets(): void
    {
        self::assertSame('<10s', ArtifactStatsService::timeBucket(0));
        self::assertSame('<10s', ArtifactStatsService::timeBucket(9_999));
        self::assertSame('10-30s', ArtifactStatsService::timeBucket(10_000));
        self::assertSame('30s-1m', ArtifactStatsService::timeBucket(59_000));
        self::assertSame('1-3m', ArtifactStatsService::timeBucket(60_000));
        self::assertSame('3-10m', ArtifactStatsService::timeBucket(180_000));
        self::assertSame('10-30m', ArtifactStatsService::timeBucket(600_000));
        self::assertSame('>30m', ArtifactStatsService::timeBucket(1_800_000));
        self::assertSame('>30m', ArtifactStatsService::timeBucket(PHP_INT_MAX));
    }

    public function testMedianBucket(): void
    {
        self::assertNull(ArtifactStatsService::medianBucket([]));
        self::assertSame('1-3m', ArtifactStatsService::medianBucket(['<10s' => 1, '1-3m' => 2]));
        self::assertSame('<10s', ArtifactStatsService::medianBucket(['<10s' => 2, '>30m' => 2]));
        self::assertSame('>30m', ArtifactStatsService::medianBucket(['<10s' => 1, '>30m' => 5]));
    }

    public function testParseEvent(): void
    {
        self::assertSame(['kind' => 'open', 'device' => 'mobile', 'ref' => 'instagram.com'], ArtifactStatsService::parseEvent(['kind' => 'open', 'device' => 'mobile', 'ref' => ' Instagram.COM ']));
        self::assertSame(['kind' => 'open', 'device' => null, 'ref' => 'direct'], ArtifactStatsService::parseEvent(['kind' => 'open', 'ref' => '']));
        self::assertSame(['kind' => 'time', 'bucket' => '1-3m'], ArtifactStatsService::parseEvent(['kind' => 'time', 'ms' => 123456]));
        self::assertSame(['kind' => 'track', 'name' => 'niveau', 'value' => '4'], ArtifactStatsService::parseEvent(['kind' => 'track', 'name' => 'niveau', 'value' => 4]));
        self::assertSame(32, mb_strlen(ArtifactStatsService::parseEvent(['kind' => 'track', 'name' => 'fin', 'value' => str_repeat('é', 50)])['value']));

        foreach ([null, [], ['x'], ['kind' => 'open', 'device' => 'tv'], ['kind' => 'open', 'ref' => str_repeat('a', 65)],
            ['kind' => 'open', 'ref' => 'exemple.fr/page'], ['kind' => 'time', 'ms' => '12'], ['kind' => 'time', 'ms' => -5],
            ['kind' => 'track', 'name' => 'Niveau', 'value' => '1'], ['kind' => 'track', 'name' => 'n', 'value' => ['a']]] as $body) {
            try {
                ArtifactStatsService::parseEvent($body);
                self::fail('Corps accepté : '.json_encode($body));
            } catch (BadRequestHttpException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAggregateFillsDaysAndKeepsObjects(): void
    {
        $out = ArtifactStatsService::aggregate([
            ['day' => '2026-12-05', 'metric' => 'open', 'value' => '', 'count' => 3],
            ['day' => '2026-12-05', 'metric' => 'device', 'value' => 'mobile', 'count' => 3],
            ['day' => '2026-12-05', 'metric' => 'ref', 'value' => 'direct', 'count' => 1],
            ['day' => '2026-12-06', 'metric' => 'ref', 'value' => 'instagram.com', 'count' => 2],
            ['day' => '2026-12-06', 'metric' => 'track:niveau', 'value' => '0', 'count' => 1],
            ['day' => '2026-12-06', 'metric' => 'track:niveau', 'value' => '1', 'count' => 5],
            ['day' => '2026-12-06', 'metric' => 'time', 'value' => '1-3m', 'count' => 2],
        ], new \DateTimeImmutable('2026-12-04'), 3);

        self::assertSame([['day' => '2026-12-04', 'open' => 0], ['day' => '2026-12-05', 'open' => 3], ['day' => '2026-12-06', 'open' => 0]], $out['days']);
        self::assertSame(['open' => 3, 'time' => 2], $out['totals']);
        self::assertSame(['mobile' => 3, 'desktop' => 0], $out['device']);
        self::assertSame('{"instagram.com":2,"direct":1}', json_encode($out['ref']));
        // Valeurs « 0 », « 1 » : objet JSON, jamais une liste.
        self::assertSame('{"niveau":{"1":5,"0":1}}', json_encode($out['track']));
        self::assertSame('1-3m', $out['time']['median']);
    }

    public function testParseMessage(): void
    {
        self::assertSame(["Bravo\npour le jeu", null], ArtifactMessageService::parseMessage(['text' => "  Bravo\npour le jeu\x07 ", 'contact' => '  ']));
        self::assertSame(['Salut', 'léa@exemple.fr'], ArtifactMessageService::parseMessage(['text' => 'Salut', 'contact' => "léa@exemple.fr\n"]));
        self::assertSame(1000, mb_strlen(ArtifactMessageService::parseMessage(['text' => str_repeat('é', 1000)])[0]));

        foreach ([null, ['text' => ''], ['text' => " \n "], ['text' => str_repeat('a', 1001)], ['text' => 12],
            ['text' => 'ok', 'contact' => str_repeat('c', 121)], ['text' => 'ok', 'contact' => ['x']]] as $body) {
            try {
                ArtifactMessageService::parseMessage($body);
                self::fail('Message accepté : '.json_encode($body));
            } catch (BadRequestHttpException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
