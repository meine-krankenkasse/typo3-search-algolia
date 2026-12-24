<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\Command;

use Algolia\AlgoliaSearch\Exceptions\BadRequestException;
use Doctrine\DBAL\Result;
use MeineKrankenkasse\Typo3SearchAlgolia\Command\IndexQueueWorkerCommand;
use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandlerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\QueueItem;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\IndexerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\QueueStatusServiceInterface;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;

use function array_values;
use function count;
use function preg_quote;

/**
 * Unit tests for IndexQueueWorkerCommand.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(IndexQueueWorkerCommand::class)]
#[UsesClass(AccessRestrictionException::class)]
#[UsesClass(QueueItem::class)]
#[UsesClass(IndexingService::class)]
final class IndexQueueWorkerCommandTest extends TestCase
{
    private Stub&PersistenceManagerInterface $persistenceManagerMock;

    private Stub&Registry $registryMock;

    private Stub&ConnectionPool $connectionPoolMock;

    private Stub&QueueItemRepository $queueItemRepositoryMock;

    private Stub&IndexingServiceRepository $indexingServiceRepositoryMock;

    private Stub&QueueStatusServiceInterface $queueStatusServiceMock;

    private Stub&IndexerFactory $indexerFactoryMock;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->persistenceManagerMock        = self::createStub(PersistenceManagerInterface::class);
        $this->registryMock                  = self::createStub(Registry::class);
        $this->connectionPoolMock            = self::createStub(ConnectionPool::class);
        $this->queueItemRepositoryMock       = self::createStub(QueueItemRepository::class);
        $this->indexingServiceRepositoryMock = self::createStub(IndexingServiceRepository::class);
        $this->queueStatusServiceMock        = self::createStub(QueueStatusServiceInterface::class);
        $this->indexerFactoryMock            = self::createStub(IndexerFactory::class);
    }

    private function createCommand(): IndexQueueWorkerCommand
    {
        return new IndexQueueWorkerCommand(
            $this->persistenceManagerMock,
            $this->registryMock,
            $this->connectionPoolMock,
            $this->queueItemRepositoryMock,
            $this->indexingServiceRepositoryMock,
            $this->queueStatusServiceMock,
            $this->indexerFactoryMock,
        );
    }

    /**
     * Builds a QueryResultInterface stub over the given queue items,
     * iterable exactly once (matching the single foreach in indexItems()).
     *
     * @param QueueItem[] $items
     *
     * @return Stub&QueryResultInterface<int, QueueItem>
     */
    private function createQueueItemsResult(array $items): Stub&QueryResultInterface
    {
        $queryResultMock = self::createStub(QueryResultInterface::class);
        $queryResultMock
            ->method('count')
            ->willReturn(count($items));

        $positions = array_values($items);
        $index     = 0;

        $queryResultMock
            ->method('rewind')
            ->willReturnCallback(static function () use (&$index): void {
                $index = 0;
            });
        $queryResultMock
            ->method('valid')
            ->willReturnCallback(static function () use (&$positions, &$index): bool {
                return isset($positions[$index]);
            });
        $queryResultMock
            ->method('current')
            ->willReturnCallback(static function () use (&$positions, &$index): QueueItem {
                return $positions[$index];
            });
        $queryResultMock
            ->method('key')
            ->willReturnCallback(static function () use (&$index): int {
                return $index;
            });
        $queryResultMock
            ->method('next')
            ->willReturnCallback(static function () use (&$index): void {
                ++$index;
            });

        return $queryResultMock;
    }

    /**
     * Stubs the ConnectionPool so fetchRecord() resolves any queue item to the given
     * outcome, regardless of table/uid.
     *
     * @param array<string, int>|false|Throwable $fetched The record, FALSE for a record that does not exist, or the exception of a failing query
     */
    private function stubFetchableRecord(array|false|Throwable $fetched = ['uid' => 1]): void
    {
        $expressionBuilderMock = self::createStub(ExpressionBuilder::class);
        $expressionBuilderMock
            ->method('eq')
            ->willReturn('1 = 1');

        $resultMock = self::createStub(Result::class);
        $resultMock
            ->method('fetchAssociative')
            ->willReturn(($fetched instanceof Throwable) ? false : $fetched);

        $queryBuilderMock = self::createStub(QueryBuilder::class);
        $queryBuilderMock->method('select')->willReturnSelf();
        $queryBuilderMock->method('from')->willReturnSelf();
        $queryBuilderMock->method('where')->willReturnSelf();
        $queryBuilderMock->method('expr')->willReturn($expressionBuilderMock);

        if ($fetched instanceof Throwable) {
            $queryBuilderMock->method('executeQuery')->willThrowException($fetched);
        } else {
            $queryBuilderMock->method('executeQuery')->willReturn($resultMock);
        }

        $this->connectionPoolMock
            ->method('getQueryBuilderForTable')
            ->willReturn($queryBuilderMock);
    }

    /**
     * Arranges a single queue item (table sys_file_metadata, record 8754,
     * indexing service 2) so that it is returned by findAllLimited() and
     * indexed via the given indexer, the setup every indexItems() test
     * needs before adding its own, distinct expectations.
     *
     * @param IndexerInterface                   $indexer The indexer to return for the table of the queue item
     * @param array<string, int>|false|Throwable $fetched The outcome of reading the record, see stubFetchableRecord()
     * @param IndexingService|null               $service The indexing service of the queue item, NULL if it is not available
     *
     * @return QueueItem The arranged queue item, for tests that assert on its removal
     */
    private function arrangeSingleQueueItem(
        IndexerInterface $indexer,
        array|false|Throwable $fetched = ['uid' => 1],
        ?IndexingService $service = new IndexingService(),
    ): QueueItem {
        $indexingServiceRepositoryMock       = $this->createMock(IndexingServiceRepository::class);
        $this->indexingServiceRepositoryMock = $indexingServiceRepositoryMock;
        $indexerFactoryMock                  = $this->createMock(IndexerFactory::class);
        $this->indexerFactoryMock            = $indexerFactoryMock;

        $queueItem = (new QueueItem())
            ->setTableName('sys_file_metadata')
            ->setRecordUid(8754)
            ->setServiceUid(2);

        $this->stubFetchableRecord($fetched);

        $this->queueItemRepositoryMock
            ->method('findAllLimited')
            ->willReturn($this->createQueueItemsResult([$queueItem]));

        $indexingServiceRepositoryMock
            ->method('findByUid')
            ->with(2)
            ->willReturn($service);

        $indexerFactoryMock
            ->method('makeInstanceByType')
            ->with('sys_file_metadata')
            ->willReturn($indexer);

        return $queueItem;
    }

    /**
     * Runs the command for one batch, optionally with a logger.
     *
     * @param LoggerInterface|null $logger The logger to set on the command, none when omitted
     */
    private function runCommand(?LoggerInterface $logger = null): void
    {
        $command = $this->createCommand();

        if ($logger instanceof LoggerInterface) {
            $command->setLogger($logger);
        }

        // Normally supplied via the Services.yaml console.command tag
        $command->setName('mkk:queue:index:worker');

        $commandTester = new CommandTester($command);
        $commandTester->execute(['--documentsToIndex' => 1]);
    }

    /**
     * Arranges the worker with an access policy and a record handler, and the queue item
     * of arrangeSingleQueueItem().
     *
     * @param IndexerInterface                   $indexer The indexer of the queue item
     * @param AccessRestrictionPolicyInterface   $policy  The access policy
     * @param RecordHandlerInterface             $handler The record handler that removes closed records
     * @param LoggerInterface|null               $logger  The logger to set on the command, none when omitted
     * @param array<string, int>|false|Throwable $fetched The outcome of reading the record, see stubFetchableRecord()
     * @param IndexingService|null               $service The indexing service of the queue item, NULL if it is not available
     *
     * @return QueueItem The queue item
     */
    private function runWithAccess(
        IndexerInterface $indexer,
        AccessRestrictionPolicyInterface $policy,
        RecordHandlerInterface $handler,
        ?LoggerInterface $logger = null,
        array|false|Throwable $fetched = ['uid' => 1],
        ?IndexingService $service = new IndexingService(),
    ): QueueItem {
        $queueItem = $this->arrangeSingleQueueItem($indexer, $fetched, $service);

        $command = new IndexQueueWorkerCommand(
            $this->persistenceManagerMock,
            $this->registryMock,
            $this->connectionPoolMock,
            $this->queueItemRepositoryMock,
            $this->indexingServiceRepositoryMock,
            $this->queueStatusServiceMock,
            $this->indexerFactoryMock,
            $policy,
            $handler,
        );
        $command->setName('mkk:queue:index:worker');

        if ($logger instanceof LoggerInterface) {
            $command->setLogger($logger);
        }

        (new CommandTester($command))->execute(['--documentsToIndex' => 1]);

        return $queueItem;
    }

    /**
     * Tests that a record that is closed to anonymous visitors is removed from the index
     * and not indexed, without an error in the log.
     */
    #[Test]
    public function aClosedRecordIsRemovedAndNotIndexed(): void
    {
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')->willReturn(true);
        $policy->method('findClosedPageUids')->willReturn([]);
        $policy->method('findClosedRecordUids')->willReturn([8754]);

        $handler = $this->createMock(RecordHandlerInterface::class);
        $handler->expects(self::once())
            ->method('removeClosedRecords')
            ->with('sys_file_metadata', [8754])
            ->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $this->runWithAccess($indexer, $policy, $handler, $logger);
    }

    /**
     * Tests that a queue item stays and the failure is logged when the removal of a closed
     * record failed, so that a later run tries again.
     */
    #[Test]
    public function aFailedRemovalKeepsTheQueueItem(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')->willReturn(true);
        $policy->method('findClosedPageUids')->willReturn([]);
        $policy->method('findClosedRecordUids')->willReturn([8754]);

        $handler = self::createStub(RecordHandlerInterface::class);
        $handler->method('removeClosedRecords')->willReturn(false);

        $queueItemRepositoryMock->expects(self::never())->method('remove');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        $this->runWithAccess($indexer, $policy, $handler, $logger);
    }

    /**
     * Tests that the document of a record that was queued for indexing and does not exist
     * any more is removed from the index, and that its queue item goes.
     */
    #[Test]
    public function aMissingRecordIsRemovedFromTheIndexAndTheQueue(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $persistenceManagerMock       = $this->createMock(PersistenceManagerInterface::class);
        $this->persistenceManagerMock = $persistenceManagerMock;

        $persistenceManagerMock->expects(self::once())->method('persistAll');

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $handler = $this->createMock(RecordHandlerInterface::class);
        $handler->expects(self::once())
            ->method('removeClosedRecords')
            ->with('sys_file_metadata', [8754])
            ->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $logger->expects(self::never())->method('warning');

        $queueItemRepositoryMock->expects(self::once())
            ->method('remove')
            ->with(self::callback(static fn (QueueItem $item): bool => $item->getRecordUid() === 8754));

        $this->runWithAccess(
            $indexer,
            self::createStub(AccessRestrictionPolicyInterface::class),
            $handler,
            $logger,
            false,
        );
    }

    /**
     * Tests that the open removals of an indexing service that is not available are dropped
     * with a warning, because the removal cannot reach its index, and that nothing else is
     * dropped.
     */
    #[Test]
    public function openRemovalsOfAnUnavailableServiceAreDroppedWithAWarning(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $queueItemRepositoryMock
            ->method('findOpenRemovals')
            ->willReturn([['tableName' => 'pages', 'serviceUid' => 2, 'recordUids' => [3, 4]]]);
        $queueItemRepositoryMock
            ->expects(self::once())
            ->method('deleteByTableAndRecordUIDs')
            ->with('pages', [3, 4], 2, QueueItem::ACTION_REMOVE);

        $handler = $this->createMock(RecordHandlerInterface::class);
        $handler->expects(self::never())->method('removeDocuments');
        $handler->method('removeClosedRecords')->willReturn(false);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Documents may stay in the index, because their indexing service is not available',
                [
                    'tableName'   => 'pages',
                    'recordCount' => 2,
                    'serviceUid'  => 2,
                ],
            );

        $this->runWithAccess(
            self::createStub(IndexerInterface::class),
            self::createStub(AccessRestrictionPolicyInterface::class),
            $handler,
            $logger,
            false,
            null,
        );
    }

    /**
     * Tests that the item of a missing record goes, and a warning is logged, when its
     * indexing service is not available, so that the removal could not reach it.
     */
    #[Test]
    public function aMissingRecordOfAnUnavailableServiceIsDroppedWithAWarning(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $queueItemRepositoryMock->expects(self::once())->method('remove');

        $handler = self::createStub(RecordHandlerInterface::class);
        $handler->method('removeClosedRecords')->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'A document may stay in the index, because its indexing service is not available',
                [
                    'tableName'  => 'sys_file_metadata',
                    'recordUid'  => 8754,
                    'serviceUid' => 2,
                ],
            );

        $this->runWithAccess(
            self::createStub(IndexerInterface::class),
            self::createStub(AccessRestrictionPolicyInterface::class),
            $handler,
            $logger,
            false,
            null,
        );
    }

    /**
     * Tests that a failed removal keeps the item of a missing record without the warning
     * about a lost document, also when the indexing service of the item is not available.
     */
    #[Test]
    public function aFailedRemovalOfAnUnavailableServiceKeepsTheItemWithoutAWarning(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $queueItemRepositoryMock->expects(self::never())->method('remove');

        $handler = self::createStub(RecordHandlerInterface::class);
        $handler->method('removeClosedRecords')->willReturn(false);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $this->runWithAccess(
            self::createStub(IndexerInterface::class),
            self::createStub(AccessRestrictionPolicyInterface::class),
            $handler,
            $logger,
            false,
            null,
        );
    }

    /**
     * Tests that the queue item of a missing record stays when the worker has no record
     * handler that could remove its document.
     */
    #[Test]
    public function aMissingRecordStaysQueuedWithoutARecordHandler(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $queueItemRepositoryMock->expects(self::never())->method('remove');

        $this->arrangeSingleQueueItem($indexer, false);
        $this->runCommand();
    }

    /**
     * Tests that the queue item of a missing record stays, and the failure is logged, when
     * the search engine did not take the removal, so that a later run tries again.
     */
    #[Test]
    public function aFailedRemovalOfAMissingRecordKeepsTheQueueItem(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $handler = self::createStub(RecordHandlerInterface::class);
        $handler->method('removeClosedRecords')->willReturn(false);

        $queueItemRepositoryMock->expects(self::never())->method('remove');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        $this->runWithAccess(
            $indexer,
            self::createStub(AccessRestrictionPolicyInterface::class),
            $handler,
            $logger,
            false,
        );
    }

    /**
     * Tests that a record that cannot be read because the database failed is not taken for
     * a missing one, so that no document of an existing record is removed.
     */
    #[Test]
    public function aFailingReadOfTheRecordRemovesNothing(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $handler = $this->createMock(RecordHandlerInterface::class);
        $handler->expects(self::never())->method('removeClosedRecords');

        $queueItemRepositoryMock->expects(self::never())->method('remove');

        $this->runWithAccess(
            $indexer,
            self::createStub(AccessRestrictionPolicyInterface::class),
            $handler,
            null,
            new RuntimeException('The database is not reachable'),
        );
    }

    /**
     * Tests that nothing is indexed or removed, and the queue item stays, when it cannot
     * be decided whether the record is closed.
     */
    #[Test]
    public function anUndecidableAccessKeepsTheQueueItemAndIndexesNothing(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())->method('indexRecord');

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')->willReturn(true);
        $policy->method('findClosedPageUids')
            ->willThrowException(new AccessRestrictionException('failed'));

        $handler = $this->createMock(RecordHandlerInterface::class);
        $handler->expects(self::never())->method('removeClosedRecords');

        $queueItemRepositoryMock->expects(self::never())->method('remove');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        $this->runWithAccess($indexer, $policy, $handler, $logger);
    }

    /**
     * Tests that an open record is indexed.
     */
    #[Test]
    public function anOpenRecordIsIndexed(): void
    {
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())->method('indexRecord');

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')->willReturn(true);
        $policy->method('findClosedPageUids')->willReturn([]);
        $policy->method('findClosedRecordUids')->willReturn([]);

        $handler = $this->createMock(RecordHandlerInterface::class);
        $handler->expects(self::never())->method('removeClosedRecords');

        $this->runWithAccess($indexer, $policy, $handler);
    }

    /**
     * Tests that getProgress() returns 0.0 when no progress value
     * has been stored in the TYPO3 registry yet.
     */
    #[Test]
    public function getProgressReturnsZeroWhenNoProgressStored(): void
    {
        $registryMock       = $this->createMock(Registry::class);
        $this->registryMock = $registryMock;

        $registryMock
            ->method('get')
            ->with(
                Constants::EXTENSION_NAME,
                'index-queue-worker-progress',
            )
            ->willReturn(null);

        $command = $this->createCommand();

        self::assertSame(0.0, $command->getProgress());
    }

    /**
     * Tests that getProgress() correctly scales the registry value (0.5)
     * to a percentage (50.0).
     */
    #[Test]
    public function getProgressReturnsScaledPercentage(): void
    {
        $registryMock       = $this->createMock(Registry::class);
        $this->registryMock = $registryMock;

        $registryMock
            ->method('get')
            ->with(
                Constants::EXTENSION_NAME,
                'index-queue-worker-progress',
            )
            ->willReturn(0.5);

        $command = $this->createCommand();

        self::assertSame(50.0, $command->getProgress());
    }

    /**
     * Tests that getProgress() returns 100.0 when the registry
     * contains a progress value of 1 (fully complete).
     */
    #[Test]
    public function getProgressReturnsHundredWhenComplete(): void
    {
        $registryMock       = $this->createMock(Registry::class);
        $this->registryMock = $registryMock;

        $registryMock
            ->method('get')
            ->with(
                Constants::EXTENSION_NAME,
                'index-queue-worker-progress',
            )
            ->willReturn(1);

        $command = $this->createCommand();

        self::assertSame(100.0, $command->getProgress());
    }

    /**
     * Tests that the command can be instantiated with all required
     * dependencies including the IndexerFactory.
     */
    #[Test]
    public function constructorAcceptsIndexerFactory(): void
    {
        $command = $this->createCommand();

        // The command should be created without errors when IndexerFactory is injected
        self::assertInstanceOf(IndexQueueWorkerCommand::class, $command);
    }

    /**
     * Tests that indexItems() persists its progress into the TYPO3
     * registry during a run, proving the write side of progress tracking
     * actually executes.
     */
    #[Test]
    public function indexItemsPersistsProgressToTheRegistry(): void
    {
        $registryMock                        = $this->createMock(Registry::class);
        $this->registryMock                  = $registryMock;
        $indexingServiceRepositoryMock       = $this->createMock(IndexingServiceRepository::class);
        $this->indexingServiceRepositoryMock = $indexingServiceRepositoryMock;
        $indexerFactoryMock                  = $this->createMock(IndexerFactory::class);
        $this->indexerFactoryMock            = $indexerFactoryMock;

        $item = (new QueueItem())
            ->setTableName('pages')
            ->setRecordUid(1)
            ->setServiceUid(1);

        $this->queueItemRepositoryMock
            ->method('findAllLimited')
            ->willReturn($this->createQueueItemsResult([$item]));

        $this->stubFetchableRecord();

        $indexingService = new IndexingService();

        $indexingServiceRepositoryMock
            ->method('findByUid')
            ->with(1)
            ->willReturn($indexingService);

        $indexerMock = self::createStub(IndexerInterface::class);
        $indexerMock
            ->method('indexRecord')
            ->willReturn(true);

        $indexerFactoryMock
            ->method('makeInstanceByType')
            ->with('pages')
            ->willReturn($indexerMock);

        $registryMock
            ->expects(self::once())
            ->method('set')
            ->with(
                Constants::EXTENSION_NAME,
                'index-queue-worker-progress',
                self::isFloat(),
            );

        $command = $this->createCommand();
        $command->setName('mkk:queue:index:worker');

        $commandTester = new CommandTester($command);
        $commandTester->execute(['--documentsToIndex' => 1]);
    }

    /**
     * Tests that a queue item is removed from the queue after it has been
     * indexed successfully, which is the normal, non-error path.
     */
    #[Test]
    public function indexItemsRemovesQueueItemAfterSuccessfulIndexing(): void
    {
        $persistenceManagerMock        = $this->createMock(PersistenceManagerInterface::class);
        $this->persistenceManagerMock  = $persistenceManagerMock;
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexerMock = $this->createMock(IndexerInterface::class);
        $indexerMock
            ->expects(self::once())
            ->method('indexRecord')
            ->willReturn(true);

        $queueItem = $this->arrangeSingleQueueItem($indexerMock);

        $queueItemRepositoryMock
            ->expects(self::once())
            ->method('remove')
            ->with($queueItem);

        $persistenceManagerMock
            ->expects(self::once())
            ->method('persistAll');

        $this->runCommand();
    }

    /**
     * Tests that a queue item whose record exceeds the search engine's
     * record size limit is removed from the queue and logged, instead of
     * being left in the queue where it would fail again on every future run.
     */
    #[Test]
    public function indexItemsRemovesAndLogsQueueItemWhenRecordExceedsSizeLimit(): void
    {
        $persistenceManagerMock        = $this->createMock(PersistenceManagerInterface::class);
        $this->persistenceManagerMock  = $persistenceManagerMock;
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexerStub = self::createStub(IndexerInterface::class);
        $indexerStub
            ->method('indexRecord')
            ->willThrowException(new BadRequestException('Record is too big.'));

        $queueItem = $this->arrangeSingleQueueItem($indexerStub);

        $queueItemRepositoryMock
            ->expects(self::once())
            ->method('remove')
            ->with($queueItem);

        $persistenceManagerMock
            ->expects(self::once())
            ->method('persistAll');

        $loggerMock = $this->createMock(LoggerInterface::class);
        $loggerMock
            ->expects(self::once())
            ->method('warning')
            ->with(
                self::identicalTo('Record exceeds search engine size limit, removed from queue without indexing'),
                self::identicalTo([
                    'tableName' => 'sys_file_metadata',
                    'recordUid' => 8754,
                    'exception' => 'Record is too big.',
                ]),
            );

        $this->runCommand($loggerMock);
    }

    /**
     * Tests that a too-big-record queue item is still removed even when no
     * logger was ever set on the command, so the nullsafe logger call is
     * genuinely optional.
     */
    #[Test]
    public function indexItemsRemovesQueueItemWhenRecordExceedsSizeLimitWithoutLoggerSet(): void
    {
        $persistenceManagerMock        = $this->createMock(PersistenceManagerInterface::class);
        $this->persistenceManagerMock  = $persistenceManagerMock;
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexerStub = self::createStub(IndexerInterface::class);
        $indexerStub
            ->method('indexRecord')
            ->willThrowException(new BadRequestException('Record is too big.'));

        $queueItem = $this->arrangeSingleQueueItem($indexerStub);

        $queueItemRepositoryMock
            ->expects(self::once())
            ->method('remove')
            ->with($queueItem);

        $persistenceManagerMock
            ->expects(self::once())
            ->method('persistAll');

        $this->runCommand();
    }

    /**
     * Tests that a BadRequestException whose message does not indicate an
     * oversized record is not swallowed, since it may signal a different,
     * unexpected problem that should not be silently ignored.
     */
    #[Test]
    public function indexItemsRethrowsBadRequestExceptionForOtherReasons(): void
    {
        $queueItemRepositoryMock       = $this->createMock(QueueItemRepository::class);
        $this->queueItemRepositoryMock = $queueItemRepositoryMock;

        $indexerStub = self::createStub(IndexerInterface::class);
        $indexerStub
            ->method('indexRecord')
            ->willThrowException(new BadRequestException('Invalid API key.'));

        $this->arrangeSingleQueueItem($indexerStub);

        $queueItemRepositoryMock
            ->expects(self::never())
            ->method('remove');

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote('Invalid API key.', '/') . '/');

        $this->runCommand();
    }
}
