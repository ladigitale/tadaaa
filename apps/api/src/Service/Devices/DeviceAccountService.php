<?php

declare(strict_types=1);

namespace App\Service\Devices;

use App\Agent\Settings\SecretBox;
use App\Entity\DeviceAccount;
use App\Entity\User;
use App\Repository\DeviceAccountRepository;

/**
 * Comptes d'appareils connectés de l'utilisateur (aujourd'hui LG ThinQ). Le jeton est chiffré
 * ({@see SecretBox}) et n'est jamais renvoyé : la vue n'en donne que les 4 derniers caractères.
 */
class DeviceAccountService
{
    public const LG_THINQ = 'lg-thinq';
    public const PROVIDERS = [self::LG_THINQ];
    public const MAX_TOKEN_LENGTH = 2048;

    public function __construct(
        private readonly DeviceAccountRepository $repository,
        private readonly SecretBox $secretBox,
    ) {
    }

    /** @return array{provider: string, linked: bool, tokenHint: ?string, country: ?string, updatedAt: ?string} */
    public function view(User $user, string $provider): array
    {
        $account = $this->repository->findForUser($user, self::checkProvider($provider));

        return [
            'provider' => $provider,
            'linked' => $account !== null,
            'tokenHint' => $account?->getTokenHint(),
            'country' => $account?->getCountry(),
            'updatedAt' => $account?->getUpdatedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * Enregistre `{token?, country?}` ; `token` obligatoire à la première liaison.
     *
     * @param array<string, mixed> $patch
     *
     * @return list<array{field: string, message: string}> erreurs (rien n'est enregistré s'il y en a)
     */
    public function update(User $user, string $provider, array $patch): array
    {
        $provider = self::checkProvider($provider);
        $account = $this->repository->findForUser($user, $provider);
        $errors = [];

        $token = null;
        if (\array_key_exists('token', $patch)) {
            $token = \is_string($patch['token']) ? trim($patch['token']) : '';
            if ($token === '' || \strlen($token) > self::MAX_TOKEN_LENGTH || preg_match('/\s/', $token)) {
                $errors[] = ['field' => 'token', 'message' => 'Jeton invalide : colle le jeton d’accès personnel tel que LG l’affiche.'];
            }
        } elseif ($account === null) {
            $errors[] = ['field' => 'token', 'message' => 'Le jeton d’accès personnel est obligatoire.'];
        }

        $country = null;
        if (\array_key_exists('country', $patch)) {
            $country = \is_string($patch['country']) ? strtoupper(trim($patch['country'])) : '';
            if (!preg_match('/^[A-Z]{2}$/', $country)) {
                $errors[] = ['field' => 'country', 'message' => 'Pays invalide : code à deux lettres (FR, BE, CH…).'];
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        if ($account === null) {
            \assert(\is_string($token));
            $account = new DeviceAccount($user, $provider, $this->secretBox->encrypt($token), self::hint($token), $country ?? 'FR');
        } else {
            if ($token !== null) {
                $account->setToken($this->secretBox->encrypt($token), self::hint($token));
            }
            if ($country !== null) {
                $account->setCountry($country);
            }
        }
        $this->repository->save($account);

        return [];
    }

    public function unlink(User $user, string $provider): bool
    {
        $account = $this->repository->findForUser($user, self::checkProvider($provider));
        if ($account === null) {
            return false;
        }
        $this->repository->remove($account);

        return true;
    }

    /** Jeton déchiffré du compte LG ThinQ de l'utilisateur, `null` s'il n'en a pas lié. */
    public function lgThinq(User $user): ?LgThinqCredentials
    {
        $account = $this->repository->findForUser($user, self::LG_THINQ);
        if ($account === null) {
            return null;
        }
        try {
            $token = $this->secretBox->decrypt($account->getTokenCipher());
        } catch (\RuntimeException) {
            throw new DeviceException('Jeton LG ThinQ illisible : enregistre-le de nouveau dans Tadaaa.', 409);
        }

        return new LgThinqCredentials($token, $account->getCountry(), $account->getClientId());
    }

    public static function checkProvider(string $provider): string
    {
        if (!\in_array($provider, self::PROVIDERS, true)) {
            throw new DeviceException('Fournisseur d’appareils inconnu.', 404);
        }

        return $provider;
    }

    private static function hint(string $token): string
    {
        return mb_substr($token, -4);
    }
}
