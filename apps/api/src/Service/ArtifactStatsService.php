<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Artifact;
use App\Entity\ArtifactVisibility;
use App\Entity\User;
use App\Repository\ArtifactStatDayRepository;
use App\Repository\ArtifactVersionRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Statistiques d'usage anonymes de tous les artefacts publiés (envoyées par le viewer, sans rien déclarer) :
 * ouvertures, appareil, provenance (hôte du référent), temps passé (en tranches) et, si le document le déclare
 * (`data.stats.track = {nom: "chemin.dataprovider"}`), les valeurs atteintes pendant la visite.
 *
 * Stockage : comptages par artefact et par jour UTC ({@see ArtifactStatDayRepository}). Aucun cookie, aucune IP,
 * aucun user-agent, aucun identifiant de visiteur (l'IP ne sert qu'à la limitation de débit, en mémoire).
 */
final class ArtifactStatsService
{
    /** Tranches de temps passé : nom => borne haute exclue (ms) ; la dernière n'a pas de borne. */
    public const TIME_BUCKETS = [
        '<10s' => 10_000,
        '10-30s' => 30_000,
        '30s-1m' => 60_000,
        '1-3m' => 180_000,
        '3-10m' => 600_000,
        '10-30m' => 1_800_000,
        '>30m' => null,
    ];

    /** Valeurs distinctes gardées par nom suivi et par jour ; au-delà, comptées dans {@see self::OVERFLOW}. */
    public const MAX_TRACK_VALUES = 64;
    public const OVERFLOW = 'autre';
    public const MAX_TRACK_VALUE_LENGTH = 32;
    public const MAX_TRACK_NAMES = 10;
    public const TRACK_NAME = '/^[a-z0-9][a-z0-9_-]{0,31}$/';
    public const TRACK_PATH = '/^[A-Za-z_][\w:-]*(\.[\w:-]+)*$/';
    public const MAX_TRACK_PATH = 128;
    public const MAX_DAYS = 365;
    private const REF = '/^[a-z0-9.-]{1,64}$/';

    public function __construct(
        private readonly ArtifactService $artifacts,
        private readonly ArtifactVersionRepository $versions,
        private readonly ArtifactStatDayRepository $stats,
        private readonly DatasetAccessService $access,
    ) {
    }

    /**
     * Compte un événement du viewer. Rien n'est compté pour un artefact privé (seuls ses membres l'ouvrent),
     * ni pour un nom suivi que la version en ligne ne déclare pas.
     */
    public function record(string $slug, ?string $linkToken, ?User $user, mixed $body, ?\DateTimeImmutable $now = null): void
    {
        $artifact = $this->artifacts->resolveReadableArtifact($slug, $linkToken, $user);
        $event = self::parseEvent($body);
        if ($artifact->getVisibility() === ArtifactVisibility::Private) {
            return;
        }
        $day = self::day($now);

        switch ($event['kind']) {
            case 'open':
                $this->stats->increment($artifact, $day, 'open', '');
                if ($event['device'] !== null) {
                    $this->stats->increment($artifact, $day, 'device', $event['device']);
                }
                $this->stats->increment($artifact, $day, 'ref', $event['ref']);
                break;
            case 'time':
                $this->stats->increment($artifact, $day, 'time', $event['bucket']);
                break;
            case 'track':
                if (!\array_key_exists($event['name'], $this->trackDeclaration($artifact))) {
                    return;
                }
                $this->stats->increment($artifact, $day, 'track:'.$event['name'], $event['value'], self::MAX_TRACK_VALUES, self::OVERFLOW);
                break;
        }
    }

    /**
     * Événement du viewer validé et normalisé.
     *
     * @return array{kind: 'open', device: ?string, ref: string}|array{kind: 'time', bucket: string}|array{kind: 'track', name: string, value: string}
     */
    public static function parseEvent(mixed $body): array
    {
        if (!\is_array($body) || array_is_list($body)) {
            throw new BadRequestHttpException('Corps attendu : {"kind": "open" | "time" | "track", …}.');
        }

        switch ($body['kind'] ?? null) {
            case 'open':
                $device = $body['device'] ?? null;
                if ($device !== null && $device !== 'mobile' && $device !== 'desktop') {
                    throw new BadRequestHttpException('device : "mobile" ou "desktop".');
                }
                $ref = $body['ref'] ?? null;
                if ($ref === null || $ref === '') {
                    $ref = 'direct';
                } elseif (!\is_string($ref) || preg_match(self::REF, $ref = strtolower(trim($ref))) !== 1) {
                    throw new BadRequestHttpException('ref : nom d’hôte du référent (64 caractères au plus, a-z 0-9 . -).');
                }

                return ['kind' => 'open', 'device' => $device, 'ref' => $ref];
            case 'time':
                $ms = $body['ms'] ?? null;
                if ((!\is_int($ms) && !\is_float($ms)) || !is_finite((float) $ms) || $ms < 0) {
                    throw new BadRequestHttpException('ms : durée en millisecondes (nombre positif).');
                }

                return ['kind' => 'time', 'bucket' => self::timeBucket((int) min((float) $ms, 1e12))];
            case 'track':
                $name = $body['name'] ?? null;
                if (!\is_string($name) || preg_match(self::TRACK_NAME, $name) !== 1) {
                    throw new BadRequestHttpException('name : nom déclaré dans data.stats.track.');
                }
                $value = $body['value'] ?? null;
                if (\is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                } elseif (\is_int($value) || \is_float($value)) {
                    $value = (string) $value;
                }
                if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                    throw new BadRequestHttpException('value : chaîne (32 caractères gardés).');
                }

                return ['kind' => 'track', 'name' => $name, 'value' => mb_substr(trim($value), 0, self::MAX_TRACK_VALUE_LENGTH)];
            default:
                throw new BadRequestHttpException('kind : "open", "time" ou "track".');
        }
    }

    public static function timeBucket(int $ms): string
    {
        foreach (self::TIME_BUCKETS as $bucket => $max) {
            if ($max === null || $ms < $max) {
                return $bucket;
            }
        }

        return array_key_last(self::TIME_BUCKETS);
    }

    /**
     * Tranche médiane des durées (la première tranche où le cumul atteint la moitié), ou null sans mesure.
     *
     * @param array<string, int> $buckets
     */
    public static function medianBucket(array $buckets): ?string
    {
        $total = array_sum($buckets);
        if ($total <= 0) {
            return null;
        }
        $seen = 0;
        foreach (array_keys(self::TIME_BUCKETS) as $bucket) {
            $seen += $buckets[$bucket] ?? 0;
            if ($seen * 2 >= $total) {
                return $bucket;
            }
        }

        return null;
    }

    /**
     * Statistiques de la période (`days` derniers jours, aujourd'hui compris), pour un membre qui peut modifier
     * l'artefact.
     *
     * @return array<string, mixed>
     */
    public function readForUser(User $user, string $idOrSlug, int $days, ?\DateTimeImmutable $now = null): array
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new BadRequestHttpException('days : 1…'.self::MAX_DAYS.'.');
        }
        $artifact = $this->artifacts->findArtifactEntity($idOrSlug);
        $this->access->assertCanWrite($user, $artifact->getDataset());

        $to = self::day($now);
        $from = $to->modify('-'.($days - 1).' days');

        return self::aggregate($this->stats->rowsBetween($artifact, $from, $to), $from, $days) + [
            'id' => $artifact->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'tracked' => array_keys($this->trackDeclaration($artifact)),
        ];
    }

    /**
     * Agrège les lignes (jour, métrique, valeur, comptage) : une entrée par jour (zéros compris), totaux,
     * appareil, provenance, tranches de temps et médiane, valeurs suivies (les plus fréquentes d'abord).
     *
     * @param list<array{day: string, metric: string, value: string, count: int}> $rows
     *
     * @return array{days: list<array{day: string, open: int}>, totals: array{open: int, time: int}, device: array<string, int>, ref: object, time: array{buckets: array<string, int>, median: ?string}, track: object}
     */
    public static function aggregate(array $rows, \DateTimeImmutable $from, int $days): array
    {
        $perDay = [];
        for ($i = 0; $i < $days; ++$i) {
            $perDay[$from->modify('+'.$i.' days')->format('Y-m-d')] = 0;
        }
        $device = ['mobile' => 0, 'desktop' => 0];
        $ref = [];
        $buckets = array_fill_keys(array_keys(self::TIME_BUCKETS), 0);
        $track = [];
        foreach ($rows as $row) {
            $n = $row['count'];
            $metric = $row['metric'];
            if ($metric === 'open') {
                if (\array_key_exists($row['day'], $perDay)) {
                    $perDay[$row['day']] += $n;
                }
            } elseif ($metric === 'device') {
                $device[$row['value']] = ($device[$row['value']] ?? 0) + $n;
            } elseif ($metric === 'ref') {
                $ref[$row['value']] = ($ref[$row['value']] ?? 0) + $n;
            } elseif ($metric === 'time') {
                if (\array_key_exists($row['value'], $buckets)) {
                    $buckets[$row['value']] += $n;
                }
            } elseif (str_starts_with($metric, 'track:')) {
                $name = substr($metric, 6);
                $row['value'] = (string) $row['value'];
                $track[$name][$row['value']] = ($track[$name][$row['value']] ?? 0) + $n;
            }
        }
        arsort($ref);
        // Clés numériques ("1", "2"…) : objets JSON, jamais des listes.
        $trackOut = [];
        foreach ($track as $name => $values) {
            arsort($values);
            $trackOut[(string) $name] = (object) $values;
        }

        $daysOut = [];
        foreach ($perDay as $day => $open) {
            $daysOut[] = ['day' => (string) $day, 'open' => $open];
        }

        return [
            'days' => $daysOut,
            'totals' => ['open' => array_sum($perDay), 'time' => array_sum($buckets)],
            'device' => $device,
            'ref' => (object) $ref,
            'time' => ['buckets' => $buckets, 'median' => self::medianBucket($buckets)],
            'track' => (object) $trackOut,
        ];
    }

    /**
     * Noms suivis déclarés par la version en ligne : `data.stats.track = {nom: chemin}`.
     *
     * @return array<string, string>
     */
    private function trackDeclaration(Artifact $artifact): array
    {
        $version = $this->versions->findOneForArtifactVersion($artifact, $artifact->getLiveVersion());
        $track = $version?->getDocument()['data']['stats']['track'] ?? null;
        if (!\is_array($track)) {
            return [];
        }
        $out = [];
        foreach ($track as $name => $path) {
            $name = (string) $name;
            if (\is_string($path) && preg_match(self::TRACK_NAME, $name) === 1) {
                $out[$name] = $path;
            }
        }

        return \array_slice($out, 0, self::MAX_TRACK_NAMES, true);
    }

    private static function day(?\DateTimeImmutable $now): \DateTimeImmutable
    {
        return ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
    }
}
