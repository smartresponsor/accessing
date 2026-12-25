<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Integration;

use App\Accessing\DTO\AccessRegistrationRequestDTO;
use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessCredentialEntity;
use App\Accessing\Service\Http\Api\Access\AccessApiFlowService;
use App\Accessing\ServiceInterface\AccessRegistrationServiceInterface;
use App\Accessing\Tests\Support\AccessDatabaseTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class AccessRegistrationValidationTest extends AccessDatabaseTestCase
{
    public function testRegisterRejectsPasswordIdenticalToEmailBeforePersistence(): void
    {
        $entityManager = $this->refreshDatabase();

        /** @var AccessRegistrationServiceInterface $registrationService */
        $registrationService = static::getContainer()->get(AccessRegistrationServiceInterface::class);
        $email = 'Password1!x@example.test';
        $request = new AccessRegistrationRequestDTO();
        $request->email = $email;
        $request->plainPassword = $email;
        $request->displayName = 'Validation Negative';

        try {
            $registrationService->register($request);
            self::fail('Registration accepted a password identical to the email address.');
        } catch (ValidationFailedException $exception) {
            $messages = [];
            foreach ($exception->getViolations() as $violation) {
                $messages[] = $violation->getMessage();
            }
            self::assertContains('Password must not be identical to the email address.', $messages);
        }

        self::assertSame(0, $entityManager->getRepository(AccessEntity::class)->count([]));
        self::assertSame(0, $entityManager->getRepository(AccessCredentialEntity::class)->count([]));

        /** @var AccessApiFlowService $api */
        $api = static::getContainer()->get(AccessApiFlowService::class);
        $response = $api->register(Request::create(
            '/api/access/register',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'],
            content: json_encode([
                'displayName' => 'Validation Negative',
                'email' => $email,
                'password' => $email,
            ], JSON_THROW_ON_ERROR),
        ));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertSame('invalid_request', $payload['code'] ?? null);
        $fieldErrors = $payload['fieldErrors'] ?? null;
        self::assertIsArray($fieldErrors);
        $passwordErrors = $fieldErrors['password'] ?? null;
        self::assertIsArray($passwordErrors);
        self::assertContains('Password must not be identical to the email address.', $passwordErrors);
        self::assertSame(0, $entityManager->getRepository(AccessEntity::class)->count([]));
        self::assertSame(0, $entityManager->getRepository(AccessCredentialEntity::class)->count([]));
    }
}
