<?php

declare(strict_types=1);

namespace App\Tests\Service\Devices;

use App\Agent\Settings\SecretBox;
use App\Entity\DeviceAccount;
use App\Entity\User;
use App\Repository\DeviceAccountRepository;
use App\Service\Devices\DeviceAccountService;
use App\Service\Devices\DeviceException;
use PHPUnit\Framework\TestCase;

final class DeviceAccountServiceTest extends TestCase
{
    private ?DeviceAccount $stored = null;

    public function testLinksEncryptsAndNeverShowsTheToken(): void
    {
        $service = $this->service();
        $user = new User('moi@example.test');

        self::assertSame([], $service->update($user, 'lg-thinq', ['token' => ' thinqpat_abcdef1234 ', 'country' => 'be']));
        self::assertNotNull($this->stored);
        self::assertStringNotContainsString('thinqpat', $this->stored->getTokenCipher());

        $view = $service->view($user, 'lg-thinq');
        self::assertTrue($view['linked']);
        self::assertSame('1234', $view['tokenHint']);
        self::assertSame('BE', $view['country']);
        self::assertStringNotContainsString('thinqpat', (string) json_encode($view));

        $c = $service->lgThinq($user);
        self::assertSame('thinqpat_abcdef1234', $c?->token);
        self::assertSame('BE', $c->country);
        self::assertStringStartsWith('tadaaa-', $c->clientId);
    }

    public function testRejectsMissingOrBadValues(): void
    {
        $service = $this->service();
        $user = new User('moi@example.test');

        self::assertSame('token', $service->update($user, 'lg-thinq', ['country' => 'FR'])[0]['field']);
        self::assertSame('token', $service->update($user, 'lg-thinq', ['token' => 'avec espace'])[0]['field']);
        self::assertSame('country', $service->update($user, 'lg-thinq', ['token' => 'ok', 'country' => 'France'])[0]['field']);
        self::assertNull($this->stored, 'rien n’est enregistré en cas d’erreur');

        $this->expectException(DeviceException::class);
        $service->view($user, 'inconnu');
    }

    private function service(): DeviceAccountService
    {
        $this->stored = null;
        $repo = $this->createStub(DeviceAccountRepository::class);
        $repo->method('findForUser')->willReturnCallback(fn () => $this->stored);
        $repo->method('save')->willReturnCallback(function (DeviceAccount $a): void {
            $this->stored = $a;
        });

        return new DeviceAccountService($repo, new SecretBox('', 'secret-de-test'));
    }
}
