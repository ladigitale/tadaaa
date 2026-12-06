<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Artifact;
use App\Entity\ArtifactMessage;
use App\Entity\User;
use App\Repository\ArtifactMessageRepository;
use App\Repository\ArtifactVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Messages laissés par les visiteurs à l'auteur·e d'un artefact : accepté seulement si la version en ligne
 * déclare `data.messages = {enabled: true, label?}`. Mêmes droits d'accès que la lecture de l'artefact
 * (public, lien `k`, membre) ; lus, marqués et supprimés par les membres qui peuvent modifier l'artefact.
 *
 * Texte et contact sont des données de visiteurs : bornés, jamais interprétés (ni HTML, ni consignes).
 */
final class ArtifactMessageService
{
    /** Messages non lus gardés par artefact ; au-delà, l'envoi est refusé (429). */
    public const MAX_UNREAD = 1000;
    public const MAX_LIMIT = 100;
    public const MAX_LABEL = 40;

    public function __construct(
        private readonly ArtifactService $artifacts,
        private readonly ArtifactVersionRepository $versions,
        private readonly ArtifactMessageRepository $messages,
        private readonly DatasetAccessService $access,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return array{ok: true} */
    public function post(string $slug, ?string $linkToken, ?User $user, mixed $body): array
    {
        $artifact = $this->artifacts->resolveReadableArtifact($slug, $linkToken, $user);
        if (!$this->acceptsMessages($artifact)) {
            throw new AccessDeniedHttpException('Cet artefact ne reçoit pas de messages.');
        }
        [$text, $contact] = self::parseMessage($body);
        if ($this->messages->countUnread($artifact) >= self::MAX_UNREAD) {
            throw new TooManyRequestsHttpException(3600, 'Trop de messages en attente pour cet artefact, réessayez plus tard.');
        }
        $this->em->persist(new ArtifactMessage($artifact, $text, $contact));
        $this->em->flush();

        return ['ok' => true];
    }

    /**
     * Corps validé : texte 1…1000 caractères (après trim), contact facultatif ≤ 120 caractères.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function parseMessage(mixed $body): array
    {
        if (!\is_array($body) || array_is_list($body)) {
            throw new BadRequestHttpException('Corps attendu : {"text": "…", "contact": "…"}.');
        }
        $text = $body['text'] ?? null;
        if (!\is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            throw new BadRequestHttpException('text requis (1 à '.ArtifactMessage::MAX_TEXT.' caractères).');
        }
        $text = self::clean($text);
        $length = mb_strlen($text);
        if ($length < 1 || $length > ArtifactMessage::MAX_TEXT) {
            throw new BadRequestHttpException('text : 1 à '.ArtifactMessage::MAX_TEXT.' caractères.');
        }
        $contact = $body['contact'] ?? null;
        if ($contact !== null && (!\is_string($contact) || !mb_check_encoding($contact, 'UTF-8'))) {
            throw new BadRequestHttpException('contact : texte de '.ArtifactMessage::MAX_CONTACT.' caractères au plus.');
        }
        $contact = $contact === null ? '' : self::clean(str_replace(["\r", "\n", "\t"], ' ', $contact));
        if (mb_strlen($contact) > ArtifactMessage::MAX_CONTACT) {
            throw new BadRequestHttpException('contact : '.ArtifactMessage::MAX_CONTACT.' caractères au plus.');
        }

        return [$text, $contact === '' ? null : $contact];
    }

    /**
     * Messages d'un artefact, récents d'abord (`unreadOnly` : non lus seulement).
     *
     * @return array{member: list<array<string, mixed>>, unread: int, total: int, limit: int, offset: int}
     */
    public function listForUser(User $user, string $idOrSlug, bool $unreadOnly = false, int $limit = 50, int $offset = 0, bool $markRead = false): array
    {
        $artifact = $this->writable($user, $idOrSlug);
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $list = $this->messages->listFor($artifact, $unreadOnly, $limit, $offset);
        $member = array_map(self::serialize(...), $list);
        if ($markRead) {
            foreach ($list as $message) {
                $message->setRead(true);
            }
            $this->em->flush();
        }

        return [
            'member' => $member,
            'unread' => $this->messages->countUnread($artifact),
            'total' => $this->messages->countAll($artifact),
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /** @return array<string, mixed> */
    public function setRead(User $user, string $idOrSlug, string $messageId, bool $read): array
    {
        $message = $this->find($user, $idOrSlug, $messageId);
        $message->setRead($read);
        $this->em->flush();

        return self::serialize($message);
    }

    public function delete(User $user, string $idOrSlug, string $messageId): void
    {
        $message = $this->find($user, $idOrSlug, $messageId);
        $this->em->remove($message);
        $this->em->flush();
    }

    /** @return array{id: string, text: string, contact: ?string, createdAt: string, read: bool, readAt: ?string} */
    public static function serialize(ArtifactMessage $message): array
    {
        return [
            'id' => $message->getId()->toRfc4122(),
            'text' => $message->getText(),
            'contact' => $message->getContact(),
            'createdAt' => $message->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'read' => $message->getReadAt() !== null,
            'readAt' => $message->getReadAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function acceptsMessages(Artifact $artifact): bool
    {
        $version = $this->versions->findOneForArtifactVersion($artifact, $artifact->getLiveVersion());
        $messages = $version?->getDocument()['data']['messages'] ?? null;

        return \is_array($messages) && ($messages['enabled'] ?? false) === true;
    }

    private function find(User $user, string $idOrSlug, string $messageId): ArtifactMessage
    {
        $artifact = $this->writable($user, $idOrSlug);

        return $this->messages->findForArtifact($artifact, $messageId)
            ?? throw new NotFoundHttpException('Message introuvable.');
    }

    private function writable(User $user, string $idOrSlug): Artifact
    {
        $artifact = $this->artifacts->findArtifactEntity($idOrSlug);
        $this->access->assertCanWrite($user, $artifact->getDataset());

        return $artifact;
    }

    /** Trim et caractères de contrôle retirés (retours à la ligne et tabulations gardés). */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
    }
}
