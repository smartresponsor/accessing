<?php

declare(strict_types=1);

namespace App\Accessing\Tests\Integration;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Repository\AccessRepository;
use Doctrine\DBAL\DriverManager;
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

        $registry = $this->createMock(ManagerRegistry::class);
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
}
