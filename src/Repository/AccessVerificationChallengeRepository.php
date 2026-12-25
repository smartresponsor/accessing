<?php

# Copyright (c) 2025 Oleksandr Tishchenko / Marketing America Corp
declare(strict_types=1);

namespace App\Accessing\Repository;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessVerificationChallengeEntity;
use App\Accessing\RepositoryInterface\AccessVerificationChallengeRepositoryInterface;
use App\Accessing\ValueObject\AccessVerificationChallengeType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AccessVerificationChallengeEntity>
 */
final class AccessVerificationChallengeRepository extends ServiceEntityRepository implements AccessVerificationChallengeRepositoryInterface
{
    /**
     * Initializes the collaborators required by this Accessing runtime responsibility.
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccessVerificationChallengeEntity::class);
    }

    /**
     * Executes the save operation within the canonical Accessing component workflow.
     */
    public function save(AccessVerificationChallengeEntity $verificationChallenge, bool $flush = false): void
    {
        $this->getEntityManager()->persist($verificationChallenge);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Executes the find latest active for user operation within the canonical Accessing component workflow.
     */
    public function findLatestActiveForUser(AccessEntity $user, AccessVerificationChallengeType $challengeType): ?AccessVerificationChallengeEntity
    {
        $challenge = $this->createQueryBuilder('challenge')
            ->andWhere('challenge.user = :user')
            ->andWhere('challenge.channelType = :channelType')
            ->andWhere('challenge.completed = false')
            ->andWhere('challenge.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('channelType', match ($challengeType) {
                AccessVerificationChallengeType::EmailVerification => 'email',
                AccessVerificationChallengeType::PhoneVerification => 'phone',
                AccessVerificationChallengeType::PasswordRecovery => 'recovery',
            })
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('challenge.createdAt', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $challenge instanceof AccessVerificationChallengeEntity ? $challenge : null;
    }

    /** @return list<AccessVerificationChallengeEntity> */
    public function findExpiredActiveChallenges(\DateTimeImmutable $before): array
    {
        /** @var list<AccessVerificationChallengeEntity> $results */
        $results = $this->createQueryBuilder('challenge')
            ->andWhere('challenge.completed = false')
            ->andWhere('challenge.expiresAt <= :before')
            ->setParameter('before', $before)
            ->orderBy('challenge.expiresAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $results;
    }

    /**
     * Executes the cleanup expired consumed before operation within the canonical Accessing component workflow.
     */
    public function cleanupExpiredConsumedBefore(\DateTimeImmutable $before): int
    {
        /** @var int $deletedCount */
        $deletedCount = $this->getEntityManager()->createQueryBuilder()
            ->delete(AccessVerificationChallengeEntity::class, 'challenge')
            ->andWhere('(challenge.completedAt IS NOT NULL AND challenge.completedAt <= :before) OR challenge.expiresAt <= :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();

        return $deletedCount;
    }

    /**
     * Completes the accepted password-recovery challenge and every other still-active
     * password-recovery challenge for that user.
     *
     * The accepted row is claimed inside this transaction before any sibling row changes.
     * Managed objects stay untouched when that claim does not update exactly one row.
     * Concurrent commits that land after this transaction are outside this scope.
     */
    public function retireActivePasswordRecoveryChallenges(
        AccessEntity $user,
        AccessVerificationChallengeEntity $accepted,
    ): bool {
        $completedAt = new \DateTimeImmutable();
        $acceptedId = $accepted->getId();
        if (null === $acceptedId || !$this->isRetirablePasswordRecovery($accepted, $user, $completedAt)) {
            return false;
        }

        $entityManager = $this->getEntityManager();
        $entityManager->beginTransaction();

        try {
            $claimed = $this->claimAcceptedPasswordRecoveryRow($entityManager, $user, $acceptedId, $completedAt);
            if (1 !== $claimed) {
                $entityManager->rollback();

                return false;
            }

            $this->completeActivePasswordRecoveryRows($entityManager, $user, $completedAt);
            if ($this->countActivePasswordRecoveryRows($user, $completedAt) > 0) {
                $entityManager->rollback();

                return false;
            }

            $this->alignActivePasswordRecoveryChallenges($user, $accepted, $completedAt);
            $entityManager->flush();
            $entityManager->commit();
        } catch (\Throwable $exception) {
            if ($entityManager->getConnection()->isTransactionActive()) {
                $entityManager->rollback();
            }

            throw $exception;
        }

        return true;
    }

    private function claimAcceptedPasswordRecoveryRow(
        EntityManagerInterface $entityManager,
        AccessEntity $user,
        int $acceptedId,
        \DateTimeImmutable $completedAt,
    ): int {
        $updated = $entityManager->createQueryBuilder()
            ->update(AccessVerificationChallengeEntity::class, 'challenge')
            ->set('challenge.completed', ':completed')
            ->set('challenge.completedAt', ':completedAt')
            ->andWhere('challenge.id = :id')
            ->andWhere('challenge.user = :user')
            ->andWhere('challenge.channelType = :channelType')
            ->andWhere('challenge.completed = false')
            ->andWhere('challenge.expiresAt > :now')
            ->setParameter('completed', true)
            ->setParameter('completedAt', $completedAt)
            ->setParameter('id', $acceptedId)
            ->setParameter('user', $user)
            ->setParameter('channelType', 'recovery')
            ->setParameter('now', $completedAt)
            ->getQuery()
            ->execute();

        return is_numeric($updated) ? (int) $updated : 0;
    }

    private function isRetirablePasswordRecovery(
        AccessVerificationChallengeEntity $accepted,
        AccessEntity $user,
        \DateTimeImmutable $now,
    ): bool {
        if ($accepted->isCompleted() || $accepted->getExpiresAt() <= $now || 'recovery' !== $accepted->getChannelType()) {
            return false;
        }

        return $this->sameUser($accepted->getUser(), $user);
    }

    private function completeActivePasswordRecoveryRows(
        EntityManagerInterface $entityManager,
        AccessEntity $user,
        \DateTimeImmutable $completedAt,
    ): int {
        $updated = $entityManager->createQueryBuilder()
            ->update(AccessVerificationChallengeEntity::class, 'challenge')
            ->set('challenge.completed', ':completed')
            ->set('challenge.completedAt', ':completedAt')
            ->andWhere('challenge.user = :user')
            ->andWhere('challenge.channelType = :channelType')
            ->andWhere('challenge.completed = false')
            ->andWhere('challenge.expiresAt > :now')
            ->setParameter('completed', true)
            ->setParameter('completedAt', $completedAt)
            ->setParameter('user', $user)
            ->setParameter('channelType', 'recovery')
            ->setParameter('now', $completedAt)
            ->getQuery()
            ->execute();

        return is_numeric($updated) ? (int) $updated : 0;
    }

    private function countActivePasswordRecoveryRows(AccessEntity $user, \DateTimeImmutable $now): int
    {
        $count = $this->createQueryBuilder('challenge')
            ->select('COUNT(challenge.id)')
            ->andWhere('challenge.user = :user')
            ->andWhere('challenge.channelType = :channelType')
            ->andWhere('challenge.completed = false')
            ->andWhere('challenge.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('channelType', 'recovery')
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    private function alignActivePasswordRecoveryChallenges(
        AccessEntity $user,
        AccessVerificationChallengeEntity $accepted,
        \DateTimeImmutable $completedAt,
    ): void {
        $accepted->consume($completedAt);

        $managed = $this->getEntityManager()->getUnitOfWork()->getIdentityMap()[AccessVerificationChallengeEntity::class] ?? [];
        foreach ($managed as $challenge) {
            if ($challenge instanceof AccessVerificationChallengeEntity) {
                $this->consumeActivePasswordRecovery($challenge, $user, $completedAt);
            }
        }

        foreach ($user->getVerificationChallenges() as $challenge) {
            $this->consumeActivePasswordRecovery($challenge, $user, $completedAt);
        }
    }

    private function consumeActivePasswordRecovery(
        AccessVerificationChallengeEntity $challenge,
        AccessEntity $user,
        \DateTimeImmutable $completedAt,
    ): void {
        if (
            $challenge->isCompleted()
            || 'recovery' !== $challenge->getChannelType()
            || $challenge->getExpiresAt() <= $completedAt
            || !$this->sameUser($challenge->getUser(), $user)
        ) {
            return;
        }

        $challenge->consume($completedAt);
    }

    private function sameUser(?AccessEntity $candidate, AccessEntity $user): bool
    {
        if (!$candidate instanceof AccessEntity) {
            return false;
        }

        if ($candidate === $user) {
            return true;
        }

        $candidateId = $candidate->getId();

        return null !== $candidateId && $candidateId === $user->getId();
    }
}
