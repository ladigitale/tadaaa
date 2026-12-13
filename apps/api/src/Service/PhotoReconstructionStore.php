<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Jeux de photos envoyés par les artefacts (`sonic-reconstruct`) pour une reconstruction
 * photogrammétrique (worker COLMAP, `apps/reconstruct`). Le dossier partagé est la file d'attente :
 *
 *   jobs/.up-<id>/   envoi en cours : upload.json + part-0, part-1… (morceaux de 16 Mo au plus)
 *   jobs/<id>/       tâche complète : job.json + input.zip (renommage atomique : le worker ne voit
 *                    jamais une tâche à moitié écrite) ; le worker y ajoute status.json et out/
 *
 * L'id (128 bits aléatoires) est le seul droit d'accès à une tâche ; il est lié à l'artefact.
 * Le worker supprime les tâches au bout de la durée de rétention (24 h par défaut) et les envois
 * abandonnés au bout de 2 h.
 */
final class PhotoReconstructionStore
{
    public const PART_BYTES = 16 * 1024 * 1024;
    public const MAX_ZIP_BYTES = 160 * 1024 * 1024;
    public const MIN_IMAGES = 8;
    public const MAX_IMAGES = 200;
    public const MAX_ENTRIES = 1000;
    public const MAX_ENTRY_BYTES = 40 * 1024 * 1024;
    public const MAX_UNCOMPRESSED_BYTES = 1536 * 1024 * 1024;
    /** Tâches en attente ou en cours au-delà desquelles les nouveaux envois sont refusés. */
    public const MAX_PENDING = 5;
    public const FILES = ['dataset.zip' => 'application/zip', 'points.ply' => 'application/octet-stream'];
    private const ID = '/^[a-f0-9]{32}$/';
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];

    private readonly string $jobs;

    public function __construct(
        #[Autowire('%env(RECONSTRUCT_DIR)%')]
        string $dir,
        #[Autowire('%env(int:RECONSTRUCT_MAX_DISK_BYTES)%')]
        private readonly int $maxDiskBytes,
        #[Autowire('%env(float:RECONSTRUCT_RETENTION_HOURS)%')]
        private readonly float $retentionHours,
    ) {
        $this->jobs = rtrim($dir, '/').'/jobs';
    }

    /**
     * Ouvre un envoi de `size` octets (ZIP) pour l'artefact `slug`.
     *
     * @return array{id: string, state: string, partBytes: int, parts: int}
     */
    public function start(string $artifactId, string $slug, int $size): array
    {
        if ($size <= 0 || $size > self::MAX_ZIP_BYTES) {
            throw new BadRequestHttpException(sprintf('Taille du ZIP attendue entre 1 octet et %d Mo.', self::MAX_ZIP_BYTES / 1024 / 1024));
        }
        $this->ensureDir($this->jobs);
        if ($this->pendingCount() >= self::MAX_PENDING) {
            throw new ServiceUnavailableHttpException(300, 'File d’attente pleine : réessayez dans quelques minutes.');
        }
        if ($this->diskUsage() + $size > $this->maxDiskBytes) {
            throw new ServiceUnavailableHttpException(900, 'Espace de reconstruction plein : réessayez plus tard.');
        }
        $id = bin2hex(random_bytes(16));
        $dir = $this->jobs.'/.up-'.$id;
        $this->ensureDir($dir);
        $parts = (int) ceil($size / self::PART_BYTES);
        $this->writeJson($dir.'/upload.json', [
            'id' => $id, 'artifact' => $artifactId, 'slug' => $slug, 'size' => $size, 'parts' => $parts,
            'createdAtTs' => time(),
        ]);

        return ['id' => $id, 'state' => 'uploading', 'partBytes' => self::PART_BYTES, 'parts' => $parts];
    }

    /**
     * Ajoute le morceau `index` (dans l'ordre : 0, 1, 2…). Le dernier vérifie le ZIP et met la tâche en file.
     *
     * @param resource $body
     *
     * @return array<string, mixed> état de la tâche
     */
    public function addPart(string $artifactId, string $id, int $index, $body): array
    {
        $this->checkId($id);
        $dir = $this->jobs.'/.up-'.$id;
        $upload = $this->readJson($dir.'/upload.json');
        if ($upload === null || ($upload['artifact'] ?? null) !== $artifactId) {
            if ($this->status($artifactId, $id)['state'] !== 'uploading') {
                throw new BadRequestHttpException('Envoi déjà terminé.');
            }
            throw new NotFoundHttpException('Envoi introuvable.');
        }
        $received = $this->receivedParts($dir);
        if ($index !== $received) {
            throw new BadRequestHttpException(sprintf('Morceau %d attendu.', $received));
        }
        $size = (int) $upload['size'];
        $expected = $index === (int) $upload['parts'] - 1 ? $size - $index * self::PART_BYTES : self::PART_BYTES;
        $tmp = $dir.'/.part-'.$index;
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Écriture impossible.');
        }
        $written = stream_copy_to_stream($body, $out, self::PART_BYTES + 1);
        fclose($out);
        if ($written !== $expected) {
            @unlink($tmp);
            throw new BadRequestHttpException(sprintf('Morceau %d : %d octets attendus, %d reçus.', $index, $expected, (int) $written));
        }
        rename($tmp, $dir.'/part-'.$index);
        if ($index + 1 < (int) $upload['parts']) {
            return ['id' => $id, 'state' => 'uploading', 'received' => $index + 1, 'parts' => (int) $upload['parts']];
        }

        return $this->finish($dir, $upload);
    }

    /** @return array<string, mixed> */
    public function status(string $artifactId, string $id): array
    {
        $this->checkId($id);
        $up = $this->readJson($this->jobs.'/.up-'.$id.'/upload.json');
        if ($up !== null && ($up['artifact'] ?? null) === $artifactId) {
            return ['id' => $id, 'state' => 'uploading', 'received' => $this->receivedParts($this->jobs.'/.up-'.$id), 'parts' => (int) $up['parts']];
        }
        $dir = $this->jobs.'/'.$id;
        $job = $this->readJson($dir.'/job.json');
        if ($job === null || ($job['artifact'] ?? null) !== $artifactId) {
            throw new NotFoundHttpException('Reconstruction introuvable (les résultats sont gardés '.$this->retentionHours.' h).');
        }
        $expires = (int) $job['createdAtTs'] + (int) round($this->retentionHours * 3600);
        $base = ['id' => $id, 'images' => (int) ($job['images'] ?? 0), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires)];
        $st = $this->readJson($dir.'/status.json');
        if ($st === null) {
            return $base + ['state' => 'queued', 'position' => $this->queuePosition((int) $job['createdAtTs']), 'progress' => 0];
        }
        $out = $base + [
            'state' => \in_array($st['state'] ?? '', ['running', 'done', 'failed'], true) ? $st['state'] : 'running',
            'step' => \is_string($st['step'] ?? null) ? $st['step'] : null,
            'progress' => is_numeric($st['progress'] ?? null) ? (float) $st['progress'] : 0,
        ];
        foreach (['stats', 'error', 'startedAt', 'finishedAt', 'placed'] as $k) {
            if (isset($st[$k])) {
                $out[$k] = $st[$k];
            }
        }
        if ($out['state'] === 'done') {
            $out['files'] = array_values(array_filter(array_keys(self::FILES), fn (string $f) => is_file($dir.'/out/'.$f)));
        }

        return $out;
    }

    /** @return array{path: string, type: string} */
    public function file(string $artifactId, string $id, string $name): array
    {
        $this->checkId($id);
        if (!isset(self::FILES[$name])) {
            throw new NotFoundHttpException('Fichier inconnu.');
        }
        $job = $this->readJson($this->jobs.'/'.$id.'/job.json');
        $path = $this->jobs.'/'.$id.'/out/'.$name;
        if ($job === null || ($job['artifact'] ?? null) !== $artifactId || !is_file($path)) {
            throw new NotFoundHttpException('Fichier introuvable.');
        }

        return ['path' => $path, 'type' => self::FILES[$name]];
    }

    /**
     * Vérifie un ZIP de photos : nombre d'images, tailles, pas de bombe de décompression.
     *
     * @return int nombre de photos
     */
    public static function inspectZip(string $path): int
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new BadRequestHttpException('ZIP illisible.');
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new BadRequestHttpException(sprintf('ZIP : %d fichiers au plus.', self::MAX_ENTRIES));
            }
            $images = 0;
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $st = $zip->statIndex($i);
                if ($st === false) {
                    throw new BadRequestHttpException('ZIP illisible.');
                }
                $total += (int) $st['size'];
                $name = (string) $st['name'];
                $ext = strtolower(pathinfo($name, \PATHINFO_EXTENSION));
                if (\in_array($ext, self::IMAGE_EXT, true) && !str_contains('/'.$name, '/.') && !str_starts_with($name, '__MACOSX')) {
                    if ((int) $st['size'] > self::MAX_ENTRY_BYTES) {
                        throw new BadRequestHttpException(sprintf('« %s » dépasse %d Mo.', basename($name), self::MAX_ENTRY_BYTES / 1024 / 1024));
                    }
                    ++$images;
                }
            }
            if ($total > self::MAX_UNCOMPRESSED_BYTES) {
                throw new BadRequestHttpException('ZIP trop volumineux une fois décompressé.');
            }
            if ($images < self::MIN_IMAGES) {
                throw new BadRequestHttpException(sprintf('%d photo(s) dans le ZIP : il en faut au moins %d (JPEG, PNG ou WebP).', $images, self::MIN_IMAGES));
            }
            if ($images > self::MAX_IMAGES) {
                throw new BadRequestHttpException(sprintf('%d photos dans le ZIP : %d au plus.', $images, self::MAX_IMAGES));
            }

            return $images;
        } finally {
            $zip->close();
        }
    }

    /**
     * @param array<string, mixed> $upload
     *
     * @return array<string, mixed>
     */
    private function finish(string $dir, array $upload): array
    {
        $id = (string) $upload['id'];
        $zipPath = $dir.'/input.zip';
        $out = fopen($zipPath, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Écriture impossible.');
        }
        for ($i = 0; $i < (int) $upload['parts']; ++$i) {
            $in = fopen($dir.'/part-'.$i, 'rb');
            if ($in === false) {
                fclose($out);
                throw new \RuntimeException('Morceau manquant.');
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            unlink($dir.'/part-'.$i);
        }
        fclose($out);
        try {
            $images = self::inspectZip($zipPath);
        } catch (\Throwable $e) {
            $this->removeDir($dir);
            throw $e;
        }
        $this->writeJson($dir.'/job.json', [
            'id' => $id, 'artifact' => $upload['artifact'], 'slug' => $upload['slug'],
            'createdAtTs' => time(), 'createdAt' => gmdate('Y-m-d\TH:i:s\Z'), 'images' => $images,
            'bytes' => (int) $upload['size'],
        ]);
        unlink($dir.'/upload.json');
        rename($dir, $this->jobs.'/'.$id);

        return $this->status((string) $upload['artifact'], $id);
    }

    private function pendingCount(): int
    {
        $n = 0;
        foreach ($this->jobDirs() as $dir) {
            $st = $this->readJson($dir.'/status.json');
            if ($st === null || ($st['state'] ?? null) === 'running') {
                ++$n;
            }
        }
        foreach (glob($this->jobs.'/.up-*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) > time() - 3600) {
                ++$n;
            }
        }

        return $n;
    }

    private function queuePosition(int $createdAtTs): int
    {
        $ahead = 0;
        foreach ($this->jobDirs() as $dir) {
            $job = $this->readJson($dir.'/job.json');
            $st = $this->readJson($dir.'/status.json');
            if ($job !== null && (int) $job['createdAtTs'] < $createdAtTs && ($st === null || ($st['state'] ?? null) === 'running')) {
                ++$ahead;
            }
        }

        return $ahead + 1;
    }

    /** @return list<string> */
    private function jobDirs(): array
    {
        return array_values(array_filter(
            glob($this->jobs.'/*', \GLOB_ONLYDIR) ?: [],
            fn (string $d) => (bool) preg_match(self::ID, basename($d)),
        ));
    }

    private function diskUsage(): int
    {
        if (!is_dir($this->jobs)) {
            return 0;
        }
        $total = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->jobs, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $total += (int) $file->getSize();
            }
        }

        return $total;
    }

    private function receivedParts(string $dir): int
    {
        $n = 0;
        while (is_file($dir.'/part-'.$n)) {
            ++$n;
        }

        return $n;
    }

    private function checkId(string $id): void
    {
        if (!preg_match(self::ID, $id)) {
            throw new NotFoundHttpException('Reconstruction introuvable.');
        }
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Dossier de reconstruction indisponible.');
        }
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return \is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $path, array $data): void
    {
        $tmp = \dirname($path).'/.'.basename($path).'.tmp';
        file_put_contents($tmp, json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        rename($tmp, $path);
    }

    private function removeDir(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
            is_dir($dir.'/'.$f) ? $this->removeDir($dir.'/'.$f) : @unlink($dir.'/'.$f);
        }
        @rmdir($dir);
    }
}
