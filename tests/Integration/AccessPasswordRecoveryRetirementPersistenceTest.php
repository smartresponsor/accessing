<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Integration;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessVerificationChallengeEntity;
use App\Accessing\Repository\AccessRepository;
use App\Accessing\Repository\AccessVerificationChallengeRepository;
use App\Accessing\ValueObject\AccessVerificationChallengeType;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Persists recovery rows through the real repository on disposable SQLite.
 * The component kernel is not booted.
 */
final class AccessPasswordRecoveryRetirementPersistenceTest extends TestCase
{
    private EntityManager $entityManager;
    private AccessRepository $users;
    private AccessVerificationChallengeRepository $challenges;

    protected function setUp(): void
    {
        $entityDirectory = dirname((string) (new \ReflectionClass(AccessEntity::class))->getFileName(), 2);
        $configuration = ORMSetup::createAttributeMetadataConfiguration([$entityDirectory], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->entityManager = new EntityManager($connection, $configuration);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        self::assertNotEmpty($metadata);
        (new SchemaTool($this->entityManager))->createSchema($metadata);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::atLeastOnce())->method('getManagerForClass')->willReturn($this->entityManager);
        $this->users = new AccessRepository($registry);
        $this->challenges = new AccessVerificationChallengeRepository($registry);
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->entityManager->close();
        $connection->close();
    }

    public function testRetirementPersistsEveryActiveRecoveryRowAndLeavesOtherRows(): void
    {
        $user = new AccessEntity('recovery-persist@example.test');
        $otherUser = new AccessEntity('recovery-persist-other@example.test');
        $this->users->save($user);
        $this->users->save($otherUser, true);

        $future = new \DateTimeImmutable('+2 hours');
        $accepted = null;
        for ($index = 0; $index < 34; ++$index) {
            $accepted = $this->persistRecovery($user, 'recovery-hash-'.$index, $future);
        }
        self::assertInstanceOf(AccessVerificationChallengeEntity::class, $accepted);

        $emailChallenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::EmailVerification,
            $user->getEmailAddress(),
            'email-hash',
            $future,
        );
        $otherChallenge = $this->persistRecovery($otherUser, 'other-hash', $future);
        $expiredChallenge = $this->persistRecovery($user, 'expired-hash', new \DateTimeImmutable('-5 minutes'), true);
        $this->challenges->save($emailChallenge, true);

        self::assertFalse($this->challenges->retireActivePasswordRecoveryChallenges($user, $emailChallenge));
        self::assertFalse($emailChallenge->isCompleted());
        self::assertFalse($accepted->isCompleted());

        self::assertTrue($this->challenges->retireActivePasswordRecoveryChallenges($user, $accepted));
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());

        $userId = (int) $user->getId();
        $otherUserId = (int) $otherUser->getId();
        $this->entityManager->clear();
        $rows = $this->challengeRows();

        $completedRecovery = 0;
        $openRecovery = 0;
        foreach ($rows as $row) {
            $completed = 1 === (int) $row['completed'];
            $isRecovery = 'recovery' === $row['channel_type'];
            $ownerId = (int) $row['user_id'];

            if ($ownerId === $userId && $isRecovery && $completed) {
                ++$completedRecovery;
            }
            if ($ownerId === $userId && $isRecovery && !$completed) {
                ++$openRecovery;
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
        self::assertSame(1, $openRecovery);

        $reloadedUser = $this->entityManager->find(AccessEntity::class, $userId);
        $reloadedOther = $this->entityManager->find(AccessEntity::class, $otherUserId);
        self::assertInstanceOf(AccessEntity::class, $reloadedUser);
        self::assertInstanceOf(AccessEntity::class, $reloadedOther);
        self::assertNull($this->challenges->findLatestActiveForUser($reloadedUser, AccessVerificationChallengeType::PasswordRecovery));
        self::assertNotNull($this->challenges->findLatestActiveForUser($reloadedUser, AccessVerificationChallengeType::EmailVerification));
        self::assertNotNull($this->challenges->findLatestActiveForUser($reloadedOther, AccessVerificationChallengeType::PasswordRecovery));
        self::assertCount(1, $this->challenges->findExpiredActiveChallenges(new \DateTimeImmutable()));
        self::assertFalse($otherChallenge->isCompleted());
        self::assertFalse($expiredChallenge->isCompleted());
    }

    public function testStaleAcceptedRowRollsBackWithoutRetiringSiblings(): void
    {
        $user = new AccessEntity('recovery-stale@example.test');
        $otherUser = new AccessEntity('recovery-stale-other@example.test');
        $this->users->save($user);
        $this->users->save($otherUser, true);

        $future = new \DateTimeImmutable('+2 hours');
        $accepted = $this->persistRecovery($user, 'accepted-hash', $future);
        $sibling = $this->persistRecovery($user, 'sibling-hash', $future);
        $secondSibling = $this->persistRecovery($user, 'second-sibling-hash', $future);
        $otherChallenge = $this->persistRecovery($otherUser, 'other-hash', $future, true);
        $emailChallenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::EmailVerification,
            $user->getEmailAddress(),
            'email-hash',
            $future,
        );
        $this->challenges->save($emailChallenge, true);

        $unpersisted = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::PasswordRecovery,
            $user->getEmailAddress(),
            'missing-id',
            $future,
        );
        self::assertFalse($this->challenges->retireActivePasswordRecoveryChallenges($user, $unpersisted));
        self::assertFalse($sibling->isCompleted());

        $acceptedId = $accepted->getId();
        self::assertNotNull($acceptedId);
        $marked = $this->entityManager->createQueryBuilder()
            ->update(AccessVerificationChallengeEntity::class, 'challenge')
            ->set('challenge.completed', ':completed')
            ->set('challenge.completedAt', ':completedAt')
            ->where('challenge.id = :id')
            ->setParameter('completed', true)
            ->setParameter('completedAt', new \DateTimeImmutable())
            ->setParameter('id', $acceptedId)
            ->getQuery()
            ->execute();
        self::assertSame(1, is_numeric($marked) ? (int) $marked : 0);
        self::assertFalse($accepted->isCompleted());

        self::assertFalse($this->challenges->retireActivePasswordRecoveryChallenges($user, $accepted));
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        self::assertFalse($accepted->isCompleted());
        self::assertFalse($sibling->isCompleted());
        self::assertFalse($secondSibling->isCompleted());
        self::assertFalse($emailChallenge->isCompleted());
        self::assertFalse($otherChallenge->isCompleted());

        $completedById = [];
        foreach ($this->challengeRows() as $row) {
            $completedById[(int) $row['id']] = 1 === (int) $row['completed'];
        }

        self::assertTrue($completedById[$acceptedId]);
        self::assertFalse($completedById[(int) $sibling->getId()]);
        self::assertFalse($completedById[(int) $secondSibling->getId()]);
        self::assertFalse($completedById[(int) $emailChallenge->getId()]);
        self::assertFalse($completedById[(int) $otherChallenge->getId()]);
    }

    private function persistRecovery(
        AccessEntity $user,
        string $hash,
        \DateTimeImmutable $expiresAt,
        bool $flush = false,
    ): AccessVerificationChallengeEntity {
        $challenge = new AccessVerificationChallengeEntity(
            $user,
            AccessVerificationChallengeType::PasswordRecovery,
            $user->getEmailAddress(),
            $hash,
            $expiresAt,
        );
        $this->challenges->save($challenge, $flush);

        return $challenge;
    }

    /**
     * @return list<array{id: int|string, user_id: int|string, channel_type: string, completed: int|string}>
     */
    private function challengeRows(): array
    {
        /** @var list<array{id: int|string, user_id: int|string, channel_type: string, completed: int|string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, user_id, channel_type, completed FROM access_verification_challenge ORDER BY id ASC',
        );

        return $rows;
    }
}
