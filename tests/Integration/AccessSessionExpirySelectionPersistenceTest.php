<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Integration;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessSessionEntity;
use App\Accessing\Repository\AccessRepository;
use App\Accessing\Repository\AccessSessionRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Persists session rows through the real repository on disposable SQLite.
 * The component kernel is not booted.
 */
final class AccessSessionExpirySelectionPersistenceTest extends TestCase
{
    private EntityManager $entityManager;
    private AccessRepository $users;
    private AccessSessionRepository $sessions;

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
        $this->sessions = new AccessSessionRepository($registry);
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

    public function testFindActiveForUserOmitsExpiredUnrevokedSessions(): void
    {
        $user = new AccessEntity('session-expiry@example.test');
        $other = new AccessEntity('session-expiry-other@example.test');
        $this->users->save($user);
        $this->users->save($other, true);

        $current = new AccessSessionEntity($user, 'current-session');
        $expired = new AccessSessionEntity($user, 'expired-session');
        $expired->setExpiresAt(new \DateTimeImmutable('-1 minute'));
        $expired->touch(new \DateTimeImmutable());
        $revoked = new AccessSessionEntity($user, 'revoked-session');
        $revoked->revoke();
        $foreign = new AccessSessionEntity($other, 'foreign-session');

        $this->sessions->save($current);
        $this->sessions->save($expired);
        $this->sessions->save($revoked);
        $this->sessions->save($foreign, true);

        $userId = $user->getId();
        $otherId = $other->getId();
        self::assertNotNull($userId);
        self::assertNotNull($otherId);
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(AccessEntity::class, $userId);
        $reloadedOther = $this->entityManager->find(AccessEntity::class, $otherId);
        self::assertInstanceOf(AccessEntity::class, $reloaded);
        self::assertInstanceOf(AccessEntity::class, $reloadedOther);

        $active = $this->sessions->findActiveForUser($reloaded);
        self::assertSame(['current-session'], $this->identifiers($active));
        self::assertTrue($active[0]->isActive());

        $otherActive = $this->sessions->findActiveForUser($reloadedOther);
        self::assertSame(['foreign-session'], $this->identifiers($otherActive));

        $storedExpired = $this->sessions->findOneBySessionIdentifier('expired-session');
        self::assertInstanceOf(AccessSessionEntity::class, $storedExpired);
        self::assertFalse($storedExpired->isActive());
        self::assertNull($storedExpired->getRevokedAt());
    }

    /**
     * @param list<AccessSessionEntity> $sessions
     *
     * @return list<string>
     */
    private function identifiers(array $sessions): array
    {
        return array_map(static fn (AccessSessionEntity $session): string => $session->getSessionIdentifier(), $sessions);
    }
}
