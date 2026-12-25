<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Unit;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessVerificationChallengeEntity;
use App\Accessing\ProviderInterface\PhoneVerification\AccessPhoneVerificationProviderInterface;
use App\Accessing\RepositoryInterface\AccessRepositoryInterface;
use App\Accessing\RepositoryInterface\AccessVerificationChallengeRepositoryInterface;
use App\Accessing\Service\Recovery\AccessRecoveryService;
use App\Accessing\Service\Verification\AccessVerificationChallengeService;
use App\Accessing\ServiceInterface\Credential\AccessCredentialServiceInterface;
use App\Accessing\ServiceInterface\SecurityEvent\AccessSecurityEventServiceInterface;
use App\Accessing\ServiceInterface\SecurityNotification\AccessSecurityNotificationServiceInterface;
use App\Accessing\ValueObject\AccessVerificationChallengeType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class AccessPasswordRecoverySingleUseTest extends TestCase
{
    public function testAcceptedRecoveryCodeCannotBeReusedAndRetiresOlderCodes(): void
    {
        $user = new AccessEntity('recovery-single-use@example.test');
        $repository = new AccessPasswordRecoveryChallengeRepositoryDouble();
        $challenges = $this->challengeService($repository, 3);
        $credentials = $this->createMock(AccessCredentialServiceInterface::class);
        $credentials->expects(self::once())->method('changePassword')->with($user, 'replacement-secret');
        $users = $this->createMock(AccessRepositoryInterface::class);
        $users->method('findOneByEmailAddress')->with('recovery-single-use@example.test')->willReturn($user);
        $users->expects(self::once())->method('save')->with($user, true);
        $recovery = new AccessRecoveryService(
            $users,
            $challenges,
            $credentials,
            $this->createStub(AccessSecurityEventServiceInterface::class),
            new RateLimiterFactory([
                'id' => 'recovery_single_use',
                'policy' => 'fixed_window',
                'limit' => 10,
                'interval' => '1 minute',
            ], new InMemoryStorage()),
        );

        $older = $challenges->issuePasswordRecovery($user);
        $createdAt = new \ReflectionProperty(AccessVerificationChallengeEntity::class, 'createdAt');
        $createdAt->setValue($older->challenge, new \DateTimeImmutable('-5 minutes'));
        $current = $challenges->issuePasswordRecovery($user);

        self::assertTrue($recovery->resetPassword($user->getEmailAddress(), $current->plainCode, 'replacement-secret'));
        self::assertTrue($older->challenge->isCompleted());
        self::assertTrue($current->challenge->isCompleted());
        self::assertFalse($recovery->resetPassword($user->getEmailAddress(), $current->plainCode, 'another-secret'));
        self::assertFalse($recovery->resetPassword($user->getEmailAddress(), $older->plainCode, 'another-secret'));

        $expired = $challenges->issuePasswordRecovery($user);
        $expired->challenge->setExpiresAt(new \DateTimeImmutable('-1 minute'));
        self::assertFalse($expired->challenge->isCompleted());
        self::assertFalse($challenges->consumePasswordRecovery($user, $expired->plainCode));
        self::assertFalse($expired->challenge->isCompleted());
        self::assertSame(1, $repository->retirementCalls);
    }

    public function testSuccessfulRecoveryRetiresEveryActiveSiblingPastTheOldCutoff(): void
    {
        $user = new AccessEntity('recovery-many@example.test');
        $otherUser = new AccessEntity('recovery-other@example.test');
        $repository = new AccessPasswordRecoveryChallengeRepositoryDouble();
        $challenges = $this->challengeService($repository, 34);
        $credentials = $this->createMock(AccessCredentialServiceInterface::class);
        $credentials->expects(self::once())->method('changePassword')->with($user, 'replacement-secret');
        $users = $this->createMock(AccessRepositoryInterface::class);
        $users->method('findOneByEmailAddress')->with('recovery-many@example.test')->willReturn($user);
        $users->expects(self::once())->method('save')->with($user, true);
        $recovery = new AccessRecoveryService(
            $users,
            $challenges,
            $credentials,
            $this->createStub(AccessSecurityEventServiceInterface::class),
            new RateLimiterFactory([
                'id' => 'recovery_many',
                'policy' => 'fixed_window',
                'limit' => 10,
                'interval' => '1 minute',
            ], new InMemoryStorage()),
        );

        $issued = [];
        for ($index = 0; $index < 34; ++$index) {
            $issued[] = $challenges->issuePasswordRecovery($user);
        }

        $createdAt = new \ReflectionProperty(AccessVerificationChallengeEntity::class, 'createdAt');
        foreach ($issued as $index => $item) {
            $createdAt->setValue($item->challenge, new \DateTimeImmutable(sprintf('-%d minutes', 40 - $index)));
        }

        $emailChallenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::EmailVerification,
            $user->getEmailAddress(),
            'email-hash',
            new \DateTimeImmutable('+30 minutes'),
        );
        $otherChallenge = new AccessVerificationChallengeEntity(
            $otherUser,
            AccessVerificationChallengeType::PasswordRecovery,
            $otherUser->getEmailAddress(),
            'other-hash',
            new \DateTimeImmutable('+30 minutes'),
        );
        $expiredChallenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::PasswordRecovery,
            $user->getEmailAddress(),
            'expired-hash',
            new \DateTimeImmutable('-5 minutes'),
        );
        $repository->save($emailChallenge);
        $repository->save($otherChallenge);
        $repository->save($expiredChallenge);

        $oldest = $issued[0]->challenge;
        $newest = $issued[33];
        self::assertFalse($recovery->resetPassword($user->getEmailAddress(), '000000', 'wrong-secret'));
        self::assertSame(0, $repository->retirementCalls);
        self::assertFalse($oldest->isCompleted());
        self::assertFalse($newest->challenge->isCompleted());

        self::assertTrue($recovery->resetPassword($user->getEmailAddress(), $newest->plainCode, 'replacement-secret'));
        self::assertSame(1, $repository->retirementCalls);
        foreach ($issued as $item) {
            self::assertTrue($item->challenge->isCompleted());
        }
        self::assertFalse($emailChallenge->isCompleted());
        self::assertFalse($otherChallenge->isCompleted());
        self::assertFalse($expiredChallenge->isCompleted());
        self::assertFalse($recovery->resetPassword($user->getEmailAddress(), $issued[0]->plainCode, 'another-secret'));
        self::assertFalse($recovery->resetPassword($user->getEmailAddress(), $newest->plainCode, 'another-secret'));
    }

    private function challengeService(
        AccessVerificationChallengeRepositoryInterface $repository,
        int $recoverySends,
    ): AccessVerificationChallengeService {
        $notifications = $this->createMock(AccessSecurityNotificationServiceInterface::class);
        $notifications->expects(self::exactly($recoverySends))->method('sendPasswordRecoveryCode');

        return new AccessVerificationChallengeService(
            $repository,
            $this->createStub(AccessRepositoryInterface::class),
            $this->createStub(AccessSecurityEventServiceInterface::class),
            $this->createStub(AccessPhoneVerificationProviderInterface::class),
            $notifications,
            new RateLimiterFactory([
                'id' => 'recovery_single_use_resend',
                'policy' => 'fixed_window',
                'limit' => 10,
                'interval' => '1 minute',
            ], new InMemoryStorage()),
            'test-secret',
            15,
            30,
        );
    }
}

/**
 * Mirrors the active-challenge query: uncompleted, unexpired, newest first.
 */
final class AccessPasswordRecoveryChallengeRepositoryDouble implements AccessVerificationChallengeRepositoryInterface
{
    public int $retirementCalls = 0;

    /** @var list<AccessVerificationChallengeEntity> */
    private array $challenges = [];

    public function save(AccessVerificationChallengeEntity $verificationChallenge, bool $flush = false): void
    {
        unset($flush);
        if (!in_array($verificationChallenge, $this->challenges, true)) {
            $this->challenges[] = $verificationChallenge;
        }
    }

    public function findLatestActiveForUser(AccessEntity $user, AccessVerificationChallengeType $challengeType): ?AccessVerificationChallengeEntity
    {
        $now = new \DateTimeImmutable();
        $active = [];
        foreach ($this->challenges as $challenge) {
            if ($challenge->getUser() !== $user || $challenge->getChallengeType() !== $challengeType) {
                continue;
            }
            if ($challenge->isCompleted() || $challenge->getExpiresAt() <= $now) {
                continue;
            }
            $active[] = $challenge;
        }

        usort(
            $active,
            static fn (AccessVerificationChallengeEntity $left, AccessVerificationChallengeEntity $right): int => $right->getCreatedAt() <=> $left->getCreatedAt(),
        );

        return $active[0] ?? null;
    }

    public function findExpiredActiveChallenges(\DateTimeImmutable $before): array
    {
        unset($before);

        return [];
    }

    public function cleanupExpiredConsumedBefore(\DateTimeImmutable $before): int
    {
        unset($before);

        return 0;
    }

    public function retireActivePasswordRecoveryChallenges(
        AccessEntity $user,
        AccessVerificationChallengeEntity $accepted,
    ): bool {
        $now = new \DateTimeImmutable();
        if (
            $accepted->getUser() !== $user
            || AccessVerificationChallengeType::PasswordRecovery !== $accepted->getChallengeType()
            || $accepted->isCompleted()
            || $accepted->getExpiresAt() <= $now
            || !in_array($accepted, $this->challenges, true)
        ) {
            return false;
        }

        ++$this->retirementCalls;

        $active = [];
        foreach ($this->challenges as $challenge) {
            if ($challenge->getUser() !== $user || AccessVerificationChallengeType::PasswordRecovery !== $challenge->getChallengeType()) {
                continue;
            }
            if ($challenge->isCompleted() || $challenge->getExpiresAt() <= $now) {
                continue;
            }
            $active[] = $challenge;
        }

        foreach ($active as $challenge) {
            $challenge->consume($now);
        }

        return null === $this->findLatestActiveForUser($user, AccessVerificationChallengeType::PasswordRecovery);
    }
}
