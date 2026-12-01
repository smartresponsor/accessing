<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Unit;

use App\Accessing\Form\AccessSignInType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

final class AccessSignInCsrfTest extends TestCase
{
    public function testSignInRejectsMissingInvalidAndForeignSessionTokens(): void
    {
        $manager = self::manager();
        $factory = self::factory($manager);
        $form = $factory->create(AccessSignInType::class);

        self::assertTrue($form->getConfig()->getOption('csrf_protection'));
        self::assertSame('access_sign_in', $form->getConfig()->getOption('csrf_token_id'));
        $token = $form->createView()->children['_token']->vars['value'];
        self::assertIsString($token);
        self::assertNotSame('', $token);

        $data = [
            'emailAddress' => 'fixture@example.invalid',
            'plainPassword' => 'fixture-only-password',
        ];

        foreach ([[], ['_token' => 'invalid-fixture'], ['_token' => self::manager()->getToken('access_sign_in')->getValue()]] as $invalid) {
            $form = $factory->create(AccessSignInType::class);
            $form->submit($data + $invalid);
            self::assertFalse($form->isValid());
        }

        $form = $factory->create(AccessSignInType::class);
        $form->submit($data + ['_token' => $token]);
        self::assertTrue($form->isValid());
    }

    private static function factory(CsrfTokenManager $manager): FormFactoryInterface
    {
        return Forms::createFormFactoryBuilder()
            ->addExtension(new CsrfExtension($manager))
            ->getFormFactory();
    }

    private static function manager(): CsrfTokenManager
    {
        $storage = new class implements TokenStorageInterface {
            /** @var array<string, string> */
            private array $tokens = [];

            public function getToken(string $tokenId): string
            {
                return $this->tokens[$tokenId] ?? throw new \Symfony\Component\Security\Csrf\Exception\TokenNotFoundException();
            }

            public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
            {
                $this->tokens[$tokenId] = $token;
            }

            public function removeToken(string $tokenId): ?string
            {
                $token = $this->tokens[$tokenId] ?? null;
                unset($this->tokens[$tokenId]);

                return $token;
            }

            public function hasToken(string $tokenId): bool
            {
                return isset($this->tokens[$tokenId]);
            }
        };

        return new CsrfTokenManager(new UriSafeTokenGenerator(), $storage);
    }
}
