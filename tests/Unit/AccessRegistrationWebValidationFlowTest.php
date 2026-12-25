<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Unit;

use App\Accessing\DTO\AccessPageViewDTO;
use App\Accessing\DTO\AccessRegistrationRequestDTO;
use App\Accessing\Factory\Rendering\AccessPageViewFactory;
use App\Accessing\Form\AccessRegistrationType;
use App\Accessing\RepositoryInterface\AccessRepositoryInterface;
use App\Accessing\ResponderInterface\Rendering\AccessPageResponderInterface;
use App\Accessing\Service\Http\Access\AccessSecurityFlowService;
use App\Accessing\Service\Http\Access\AccessWebFlowSupportService;
use App\Accessing\ServiceInterface\AccessAuthenticationServiceInterface;
use App\Accessing\ServiceInterface\AccessRegistrationServiceInterface;
use App\Accessing\ServiceInterface\Passkey\AccessPasskeyAuthenticationServiceInterface;
use App\Accessing\ServiceInterface\Recovery\AccessRecoveryServiceInterface;
use App\Accessing\ServiceInterface\SecondFactor\AccessSecondFactorServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormErrorIterator;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

final class AccessRegistrationWebValidationFlowTest extends TestCase
{
    public function testSubmittedRegistrationMapsValidationFailureOntoFormWithoutRedirect(): void
    {
        $email = 'Password1!x@example.test';
        $data = new AccessRegistrationRequestDTO();
        $data->email = $email;
        $data->plainPassword = $email;

        $violations = new ConstraintViolationList([
            new ConstraintViolation(
                'Password must not be identical to the email address.',
                'Password must not be identical to the email address.',
                ['{{ value }}' => $email],
                $data,
                'plainPassword',
                $email,
            ),
            new ConstraintViolation(
                'Unmapped field was rejected.',
                'Unmapped field was rejected.',
                ['{{ value }}' => $email],
                $data,
                'notAField',
                $email,
            ),
        ]);
        $registration = $this->createMock(AccessRegistrationServiceInterface::class);
        $registration->expects(self::once())
            ->method('register')
            ->with($data)
            ->willThrowException(new ValidationFailedException($data, $violations));

        $csrf = new CsrfTokenManager(new UriSafeTokenGenerator(), self::tokenStorage());
        $forms = Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new CsrfExtension($csrf))
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();
        $token = $forms->create(AccessRegistrationType::class)->createView()->children['_token']->vars['value'] ?? null;
        self::assertIsString($token);
        self::assertNotSame('', $token);

        $views = [];
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route): string => '/'.$route);
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getEnvironment')->willReturn('test');
        $responder = $this->createStub(AccessPageResponderInterface::class);
        $responder->method('respond')->willReturnCallback(static function (AccessPageViewDTO $view) use (&$views): Response {
            $views[] = $view;

            return new Response('ok', $view->statusCode);
        });

        $service = new AccessSecurityFlowService(
            new AccessWebFlowSupportService($security, $forms, $urls, $kernel),
            $registration,
            $this->createStub(AccessAuthenticationServiceInterface::class),
            $this->createStub(AccessRepositoryInterface::class),
            $this->createStub(AccessSecondFactorServiceInterface::class),
            $this->createStub(AccessRecoveryServiceInterface::class),
            $this->createStub(AccessPasskeyAuthenticationServiceInterface::class),
            new RateLimiterFactory([
                'id' => 'registration_web_validation',
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '15 minutes',
            ], new InMemoryStorage()),
            new AccessPageViewFactory(),
            $responder,
            $csrf,
        );

        $request = Request::create('/access/register', 'POST', [
            'access_registration' => [
                'email' => $email,
                'plainPassword' => [
                    'first' => $email,
                    'second' => $email,
                ],
                '_token' => $token,
            ],
        ], server: ['REMOTE_ADDR' => '127.0.0.1']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $service->register($request);

        self::assertInstanceOf(Response::class, $response);
        self::assertNotInstanceOf(RedirectResponse::class, $response);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertNull($response->headers->get('Location'));
        self::assertSame('ok', $response->getContent());
        self::assertCount(1, $views);
        self::assertSame('access.register', $views[0]->view);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $views[0]->statusCode);

        $form = $views[0]->parameters['form'] ?? null;
        self::assertInstanceOf(FormView::class, $form);
        self::assertSame(
            ['Password must not be identical to the email address.'],
            self::messages($form->children['plainPassword']->children['first']->vars['errors'] ?? null),
        );
        self::assertSame(
            ['Unmapped field was rejected.'],
            self::messages($form->vars['errors'] ?? null),
        );
        self::assertSame([], self::messages($form->children['plainPassword']->vars['errors'] ?? null));
        self::assertFormErrorsHide($form, $email);
    }

    /** @return list<string> */
    private static function messages(mixed $errors): array
    {
        self::assertInstanceOf(FormErrorIterator::class, $errors);
        $messages = [];
        foreach ($errors as $error) {
            self::assertInstanceOf(FormError::class, $error);
            $messages[] = $error->getMessage();
        }

        return $messages;
    }

    private static function assertFormErrorsHide(FormView $view, string $secret): void
    {
        $errors = $view->vars['errors'] ?? null;
        self::assertInstanceOf(FormErrorIterator::class, $errors);
        foreach ($errors as $error) {
            self::assertInstanceOf(FormError::class, $error);
            self::assertStringNotContainsString($secret, $error->getMessage());
            self::assertStringNotContainsString($secret, $error->getMessageTemplate());
            self::assertSame([], $error->getMessageParameters());
            self::assertNull($error->getCause());
        }

        foreach ($view->children as $child) {
            self::assertFormErrorsHide($child, $secret);
        }
    }

    private static function tokenStorage(): TokenStorageInterface
    {
        return new class implements TokenStorageInterface {
            /** @var array<string, string> */
            private array $tokens = [];

            public function getToken(string $tokenId): string
            {
                return $this->tokens[$tokenId] ?? throw new TokenNotFoundException();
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
    }
}
