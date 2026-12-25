<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Integration;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Repository\AccessRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Historical ENG28 identity persistence witness, independent of the Host kernel.
 */
final class AccessObjectPersistenceRegressionTest extends TestCase
{
    private EntityManager $entityManager;
    private AccessRepository $repository;

    protected function setUp(): void
    {
        $entityDirectory = dirname((new \ReflectionClass(AccessEntity::class))->getFileName(), 2);
        $configuration = ORMSetup::createAttributeMetadataConfiguration([$entityDirectory], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        self::assertSame('pdo_sqlite', $connection->getParams()['driver']);
        self::assertTrue($connection->getParams()['memory']);
        self::assertArrayNotHasKey('path', $connection->getParams());

        $this->entityManager = new EntityManager($connection, $configuration);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        self::assertNotEmpty($metadata);
        (new SchemaTool($this->entityManager))->createSchema($metadata);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $this->repository = new AccessRepository($registry);
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager)) {
            $connection = $this->entityManager->getConnection();
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->close();
            $connection->close();
        }
    }

    public function testIdentitySurvivesPersistReloadAndUpdate(): void
    {
        $account = new AccessEntity('eng28-persistence@example.test', 'Initial');
        $uuid = $account->getObjectUuid();
        self::assertInstanceOf(UuidV7::class, Uuid::fromString($uuid));
        $this->repository->save($account, true);
        $id = $account->getId();
        self::assertNotNull($id);
        $this->entityManager->clear();

        $reloaded = $this->repository->findById($id);
        self::assertNotNull($reloaded);
        self::assertNotSame($account, $reloaded);
        self::assertSame($uuid, $reloaded->getObjectUuid());

        $reloaded->setDisplayName('Updated');
        $this->repository->save($reloaded, true);
        $this->entityManager->clear();

        $updated = $this->repository->findById($id);
        self::assertNotNull($updated);
        self::assertSame('Updated', $updated->getDisplayName());
        self::assertSame($uuid, $updated->getObjectUuid());
    }

    public function testFlushedAccountIsAbsentAfterRollback(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->repository->save(new AccessEntity('eng28-rollback@example.test'), true);
            self::assertNotNull($this->repository->findOneByEmailAddress('eng28-rollback@example.test'));
        } finally {
            $connection->rollBack();
            $this->entityManager->clear();
        }

        self::assertNull($this->repository->findOneByEmailAddress('eng28-rollback@example.test'));
        self::assertFalse($connection->isTransactionActive());
    }

    public function testDuplicateEmailRollsBackAndRetainsCommittedAccount(): void
    {
        $kept = new AccessEntity('eng28-unique@example.test', 'Kept');
        $this->repository->save($kept, true);
        $keptId = $kept->getId();
        self::assertNotNull($keptId);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->repository->save(new AccessEntity(' ENG28-Unique@Example.Test ', 'Rejected'), true);
            self::fail('Duplicate email must be rejected.');
        } catch (UniqueConstraintViolationException $exception) {
            self::assertNotSame('', (string) $exception->getSQLState());
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            if ($this->entityManager->isOpen()) {
                $this->entityManager->clear();
            }
        }

        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, $this->countAccounts('eng28-unique@example.test'));
        self::assertSame('Kept', $connection->fetchOne('SELECT display_name FROM access WHERE email = ?', ['eng28-unique@example.test']));
        self::assertSame($keptId, (int) $connection->fetchOne('SELECT id FROM access WHERE email = ?', ['eng28-unique@example.test']));

        $manager = $this->reopenIfClosed();
        $repository = $this->repositoryFor($manager);
        $repository->save(new AccessEntity('eng28-unique-next@example.test', 'Next'), true);
        $manager->clear();

        $retained = $repository->findOneByEmailAddress('eng28-unique@example.test');
        self::assertInstanceOf(AccessEntity::class, $retained);
        self::assertSame($keptId, $retained->getId());
        self::assertSame('Kept', $retained->getDisplayName());
        self::assertSame('Next', $repository->findOneByEmailAddress('eng28-unique-next@example.test')?->getDisplayName());
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM access'));
        self::assertFalse($connection->isTransactionActive());
    }

    private function countAccounts(string $email): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM access WHERE email = ?',
            [$email],
        );
    }

    private function reopenIfClosed(): EntityManager
    {
        if ($this->entityManager->isOpen()) {
            return $this->entityManager;
        }

        $this->entityManager = new EntityManager(
            $this->entityManager->getConnection(),
            $this->entityManager->getConfiguration(),
        );

        return $this->entityManager;
    }

    private function repositoryFor(EntityManager $manager): AccessRepository
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new AccessRepository($registry);
    }
}
