<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DeviceAccountRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Compte d'appareils connectés d'un utilisateur (LG ThinQ…) : jeton d'accès personnel chiffré, pays et
 * identifiant client envoyés au fournisseur. Un enregistrement par utilisateur et par fournisseur.
 * Le jeton ne sert qu'aux appels faits pour cet utilisateur (ses propres appareils), jamais pour un autre visiteur.
 */
#[ORM\Entity(repositoryClass: DeviceAccountRepository::class)]
#[ORM\Table(name: 'device_accounts')]
#[ORM\UniqueConstraint(name: 'UNIQ_DEVICE_ACCOUNT_USER_PROVIDER', columns: ['user_id', 'provider'])]
class DeviceAccount
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 32)]
    private string $provider;

    /** Jeton chiffré (`v1:` + base64(nonce ‖ texte chiffré)), jamais exposé. */
    #[ORM\Column(type: 'text')]
    private string $tokenCipher;

    /** 4 derniers caractères du jeton, pour l'affichage. */
    #[ORM\Column(length: 8)]
    private string $tokenHint;

    /** Code pays ISO 3166-1 alpha-2 du compte chez le fournisseur (choisit aussi la région de l'API). */
    #[ORM\Column(length: 2)]
    private string $country;

    /** Identifiant client stable envoyé au fournisseur (`x-client-id` chez LG). */
    #[ORM\Column(length: 64)]
    private string $clientId;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(User $user, string $provider, string $tokenCipher, string $tokenHint, string $country)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->provider = $provider;
        $this->tokenCipher = $tokenCipher;
        $this->tokenHint = $tokenHint;
        $this->country = $country;
        $this->clientId = 'tadaaa-'.Uuid::v4()->toRfc4122();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getTokenCipher(): string
    {
        return $this->tokenCipher;
    }

    public function getTokenHint(): string
    {
        return $this->tokenHint;
    }

    public function setToken(string $cipher, string $hint): void
    {
        $this->tokenCipher = $cipher;
        $this->tokenHint = $hint;
        $this->touch();
    }

    public function getCountry(): string
    {
        return $this->country;
    }

    public function setCountry(string $country): void
    {
        $this->country = $country;
        $this->touch();
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
