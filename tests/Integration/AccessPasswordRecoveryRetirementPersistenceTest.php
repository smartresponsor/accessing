<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Integration;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessVerificationChallengeEntity;
use App\Accessing\Repository\AccessRepository;
use App\Accessing\Repository\AccessVerificationChallengeRepository;
use App\Accessing\Tests\Support\AccessDatabaseTestCase;
use App\Accessing\ValueObject\AccessVerificationChallengeType;

final class AccessPasswordRecoveryRetirementPersistenceTest extends AccessDatabaseTestCase
{
    public function testRetirementPersistsEveryActiveRecoveryRowAndLeavesOtherRows(): void
    {
        $entityManager = $this->refreshDatabase();
        /** @var AccessRepository $users */
        $users = static::getContainer()->get(AccessRepository::class);
        /** @var AccessVerificationChallengeRepository $challenges */
        $challenges = static::getContainer()->get(AccessVerificationChallengeRepository::class);

        $user = new AccessEntity('recovery-persist@example.test');
        $otherUser = new AccessEntity('recovery-persist-other@example.test');
        $users->save($user);
        $users->save($otherUser, true);

        $future = new \DateTimeImmutable('+2 hours');
        $accepted = null;
        for ($index = 0; $index < 34; ++$index) {
            $accepted = new AccessVerificationChallengeEntity(
                $user,
                AccessVerificationChallengeType::PasswordRecovery,
                $user->getEmailAddress(),
                'recovery-hash-'.$index,
                $future,
            );
            $challenges->save($accepted);
        }
        self::assertInstanceOf(AccessVerificationChallengeEntity::class, $accepted);

        $emailChallenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::EmailVerification,
            $user->getEmailAddress(),
            'email-hash',
            $future,
        );
        $otherChallenge = new AccessVerificationChallengeEntity(
            $otherUser,
            AccessVerificationChallengeType::PasswordRecovery,
            $otherUser->getEmailAddress(),
            'other-hash',
            $future,
        );
        $expiredChallenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::PasswordRecovery,
            $user->getEmailAddress(),
            'expired-hash',
            new \DateTimeImmutable('-5 minutes'),
        );
        $challenges->save($emailChallenge);
        $challenges->save($otherChallenge);
        $challenges->save($expiredChallenge, true);

        self::assertFalse($challenges->retireActivePasswordRecoveryChallenges($user, $emailChallenge));
        self::assertFalse($emailChallenge->isCompleted());
        self::assertFalse($accepted->isCompleted());

        self::assertTrue($challenges->retireActivePasswordRecoveryChallenges($user, $accepted));
        self::assertFalse($entityManager->getConnection()->isTransactionActive());

        $userId = (int) $user->getId();
        $otherUserId = (int) $otherUser->getId();
        $entityManager->clear();

        /** @var list<array{user_id: int|string, channel_type: string, completed: int|string}> $rows */
        $rows = $entityManager->getConnection()->fetchAllAssociative(
            'SELECT user_id, channel_type, completed FROM access_verification_challenge ORDER BY id ASC',
        );

        $completedRecovery = 0;
        $activeRecovery = 0;
        foreach ($rows as $row) {
            $completed = 1 === (int) $row['completed'];
            $isRecovery = 'recovery' === $row['channel_type'];
            $ownerId = (int) $row['user_id'];

            if ($ownerId === $userId && $isRecovery && $completed) {
                ++$completedRecovery;
            }
            if ($ownerId === $userId && $isRecovery && !$completed) {
                ++$activeRecovery;
            }
            if ($ownerId === $userId && 'email' === $row['channel_type']) {
                self::assertFalse($completed);
            }
            if ($ownerId === $otherUserId) {
                self::assertFalse($completed);
            }
        }

        self::assertCount(37, $rows);
        self::assertSame(34, $completedRecovery);
        self::assertSame(1, $activeRecovery);

        $reloadedUser = $entityManager->find(AccessEntity::class, $userId);
        $reloadedOther = $entityManager->find(AccessEntity::class, $otherUserId);
        self::assertInstanceOf(AccessEntity::class, $reloadedUser);
        self::assertInstanceOf(AccessEntity::class, $reloadedOther);
        self::assertNull($challenges->findLatestActiveForUser($reloadedUser, AccessVerificationChallengeType::PasswordRecovery));
        self::assertNotNull($challenges->findLatestActiveForUser($reloadedUser, AccessVerificationChallengeType::EmailVerification));
        self::assertNotNull($challenges->findLatestActiveForUser($reloadedOther, AccessVerificationChallengeType::PasswordRecovery));
        self::assertCount(1, $challenges->findExpiredActiveChallenges(new \DateTimeImmutable()));
    }
}
