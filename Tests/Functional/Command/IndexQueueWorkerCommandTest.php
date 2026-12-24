<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Command;

use MeineKrankenkasse\Typo3SearchAlgolia\Command\IndexQueueWorkerCommand;
use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandler;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\ShownFileRequeuer;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\StartedRecordRequeuer;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\QueueItem;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\IndexerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\QueueStatusServiceInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\ShownFileFinder;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersContentElementListenerTrait;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\ShowsFilesInContentTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Console\CommandRegistry;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

use function time;

/**
 * Functional tests for the queue worker on a real queue.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(IndexQueueWorkerCommand::class)]
final class IndexQueueWorkerCommandTest extends AbstractFunctionalTestCase
{
    use RegistersContentElementListenerTrait;
    use ShowsFilesInContentTrait;

    /**
     * Imports a visible content element and its indexing service.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (
            [
                'pages',
                'tt_content',
                'tx_typo3searchalgolia_domain_model_searchengine',
                'tx_typo3searchalgolia_domain_model_indexingservice',
            ] as $table
        ) {
            $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/' . $table . '.csv');
        }
    }

    /**
     * Tests that a removal the search engine did not take is repeated for a content element
     * that still exists, until the search engine takes it, and that it is never indexed.
     */
    #[Test]
    public function aFailedRemovalOfAnExistingRecordIsRepeatedUntilItSucceeds(): void
    {
        $failingEngine = $this->createMock(SearchEngineInterface::class);
        $failingEngine->method('withIndexName')->willReturnSelf();
        $failingEngine->expects(self::exactly(2))
            ->method('deleteManyFromIndex')
            ->willThrowException(new RuntimeException('The search engine cannot be reached'));

        $this->createRecordHandler($failingEngine)->processContentElementsOfPage(2, true, [1]);

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));

        $this->runWorker($this->createRecordHandler($failingEngine));

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'), 'The removal stays open');

        $workingEngine = $this->createMock(SearchEngineInterface::class);
        $workingEngine->method('withIndexName')->willReturnSelf();
        $workingEngine->expects(self::once())
            ->method('deleteManyFromIndex')
            ->with('tt_content', [1]);

        $this->runWorker($this->createRecordHandler($workingEngine));

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the open removals of one indexing service are sent in one request, and
     * those of another indexing service in a request of their own.
     */
    #[Test]
    public function theOpenRemovalsOfAnIndexingServiceAreSentTogether(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_indexingservice')
            ->insert(
                'tx_typo3searchalgolia_domain_model_indexingservice',
                ['uid' => 5, 'pid' => 1, 'type' => 'tt_content', 'search_engine' => 1],
            );

        foreach ([[1, 2], [998, 5], [999, 2]] as [$recordUid, $serviceUid]) {
            $this->queueRemoval('tt_content', $recordUid, $serviceUid);
        }

        $removals = [];

        $engine = self::createStub(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();
        $engine->method('deleteManyFromIndex')
            ->willReturnCallback(static function (string $tableName, array $recordUids) use (&$removals): void {
                $removals[] = [$tableName, $recordUids];
            });

        $this->runWorker($this->createRecordHandler($engine));

        self::assertSame([['tt_content', [1, 999]], ['tt_content', [998]]], $removals);
        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a record that is queued for indexing while the search engine handles its
     * removal is indexed afterwards, so that its document is not lost.
     */
    #[Test]
    public function aRecordQueuedForIndexingDuringItsRemovalIsIndexed(): void
    {
        $this->queueRemoval('tt_content', 1, 2);

        $engine = self::createStub(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();
        $engine->method('deleteManyFromIndex')
            ->willReturnCallback(function (): void {
                $this->get(QueueItemRepository::class)->insert(
                    ['table_name' => 'tt_content', 'record_uid' => 1, 'service_uid' => 2],
                );
            });

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())
            ->method('indexRecord')
            ->with(
                self::isInstanceOf(IndexingService::class),
                self::callback(static fn (array $record): bool => (int) $record['uid'] === 1),
            )
            ->willReturn(true);

        $indexerFactory = self::createStub(IndexerFactory::class);
        $indexerFactory->method('makeInstanceByType')->willReturn($indexer);

        $this->runWorker($this->createRecordHandler($engine), $indexerFactory);
    }

    /**
     * Tests that an open removal stays when the record is saved again without a removal and
     * its indexing service still rejects it.
     */
    #[Test]
    public function aSaveOfARejectedRecordKeepsItsOpenRemoval(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->update('tt_content', ['hidden' => 1], ['uid' => 1]);

        $this->queueRemoval('tt_content', 1, 2);

        $this->createRecordHandler(self::createStub(SearchEngineInterface::class))
            ->updateRecordsInQueue(1, 'tt_content', [1], false);

        $item = $this->fetchFirstRowByFieldValue(
            'tx_typo3searchalgolia_domain_model_queueitem',
            'record_uid',
            1,
        );

        self::assertIsArray($item);
        self::assertSame(QueueItem::ACTION_REMOVE, $item['action']);
    }

    /**
     * Tests that an open removal stays with an error in the log, and the run goes on, when
     * the search engine record of its indexing service is gone.
     */
    #[Test]
    public function anOpenRemovalStaysWithoutASearchEngineRecord(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_indexingservice')
            ->insert(
                'tx_typo3searchalgolia_domain_model_indexingservice',
                ['uid' => 5, 'pid' => 1, 'type' => 'tt_content', 'search_engine' => 999],
            );

        $this->queueRemoval('tt_content', 998, 5);
        $this->queueRemoval('tt_content', 999, 2);

        $engine = self::createStub(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        $this->runWorker($this->createRecordHandler($engine, $logger));

        self::assertSame([998], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a queued content element that a listener excludes is not indexed, and that
     * its document is removed.
     */
    #[Test]
    public function aQueuedContentElementThatAListenerExcludesIsRemoved(): void
    {
        $this->excludeContentElements([1]);

        $this->get(QueueItemRepository::class)->insert(
            ['table_name' => 'tt_content', 'record_uid' => 1, 'service_uid' => 2],
        );

        $engine = $this->createMock(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();
        $engine->expects(self::once())
            ->method('deleteManyFromIndex')
            ->with('tt_content', [1]);

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::never())
            ->method('indexRecord');

        $indexerFactory = self::createStub(IndexerFactory::class);
        $indexerFactory->method('makeInstanceByType')->willReturn($indexer);

        $this->runWorker($this->createRecordHandler($engine), $indexerFactory);

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the document of a queued content element that is hidden is removed while a
     * failing listener is registered, because no listener is asked about such an element.
     */
    #[Test]
    public function aHiddenContentElementIsRemovedWhenAListenerFails(): void
    {
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (): never {
                throw new RuntimeException('The rule cannot be read');
            },
        );

        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->update('tt_content', ['hidden' => 1], ['uid' => 1]);

        $this->get(QueueItemRepository::class)->insert(
            ['table_name' => 'tt_content', 'record_uid' => 1, 'service_uid' => 2],
        );

        $engine = $this->createMock(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();
        $engine->expects(self::once())
            ->method('deleteManyFromIndex')
            ->with('tt_content', [1]);

        $this->runWorker($this->createRecordHandler($engine));

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the document of a queued content element that a listener excluded is removed
     * although a listener fails for the element afterwards.
     */
    #[Test]
    public function anExcludedContentElementIsRemovedWhenAListenerFailsAfterwards(): void
    {
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event): never {
                $event->exclude();

                throw new RuntimeException('The rule cannot be read');
            },
        );

        $this->get(QueueItemRepository::class)->insert(
            ['table_name' => 'tt_content', 'record_uid' => 1, 'service_uid' => 2],
        );

        $engine = $this->createMock(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();
        $engine->expects(self::once())
            ->method('deleteManyFromIndex')
            ->with('tt_content', [1]);

        $this->runWorker($this->createRecordHandler($engine));

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a content element whose start time was reached since the previous run is
     * indexed in the same run, without an editor saving it.
     */
    #[Test]
    public function aStartedRecordIsIndexedInTheSameRun(): void
    {
        $this->startContentElementSincePreviousRun();

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())
            ->method('indexRecord')
            ->with(
                self::isInstanceOf(IndexingService::class),
                self::callback(static fn (array $record): bool => (int) $record['uid'] === 1),
            )
            ->willReturn(true);

        $indexerFactory = self::createStub(IndexerFactory::class);
        $indexerFactory->method('makeInstanceByType')->willReturn($indexer);

        $this->runWorker(
            $this->createRecordHandler(self::createStub(SearchEngineInterface::class)),
            $indexerFactory,
            $this->get(StartedRecordRequeuer::class),
        );
    }

    /**
     * Tests that the registered console command queues the started records.
     */
    #[Test]
    public function theRegisteredCommandQueuesStartedRecords(): void
    {
        $this->startContentElementSincePreviousRun();

        // The only item of the run cannot be read, so that nothing is sent to the search engine
        $this->get(QueueItemRepository::class)->insert(
            [
                'table_name'  => 'tx_missing_table',
                'record_uid'  => 1,
                'service_uid' => 2,
                'changed'     => time() + 3600,
            ],
        );

        $command = $this->get(CommandRegistry::class)->get('mkk:queue:index:worker');

        (new CommandTester($command))->execute(['--documentsToIndex' => 1]);

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a file that content shows since the previous run is indexed in the same run,
     * without an editor saving the file.
     */
    #[Test]
    public function aShownFileIsIndexedInTheSameRun(): void
    {
        $this->includeShownFiles();

        $file        = $this->createFile('shown.pdf');
        $metadataUid = $this->getMetadataUid($file);
        $this->embedFile($file, 1);

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())
            ->method('indexRecord')
            ->with(
                self::isInstanceOf(IndexingService::class),
                self::callback(static fn (array $record): bool => (int) $record['uid'] === $metadataUid),
            )
            ->willReturn(true);

        $indexerFactory = self::createStub(IndexerFactory::class);
        $indexerFactory->method('makeInstanceByType')->willReturn($indexer);

        $this->runWorker(
            $this->createRecordHandler(self::createStub(SearchEngineInterface::class)),
            $indexerFactory,
            shownFileRequeuer: $this->get(ShownFileRequeuer::class),
        );
    }

    /**
     * Tests that a waiting file whose content was restricted is not indexed while a listener
     * fails, that it does not take the place of an older page in the run, and that its
     * document is removed by the first run that can decide.
     */
    #[Test]
    public function aWaitingFileIsNotIndexedWhileAListenerFails(): void
    {
        $this->includeShownFiles();

        $file        = $this->createFile('shown.pdf');
        $metadataUid = $this->getMetadataUid($file);
        $this->embedFile($file, 3);

        $this->get(IndexerFactory::class)
            ->makeInstanceByType('sys_file_metadata')
            ?->withIndexingService($this->getFileIndexingService())
            ->enqueueOne($metadataUid);

        $this->changeRecord('tt_content', 3, ['fe_group' => '1']);
        $this->get(QueueItemRepository::class)
            ->insert(['table_name' => 'pages', 'record_uid' => 2, 'service_uid' => 1, 'changed' => 1]);

        $failingContentUid = 1;

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event) use (&$failingContentUid): void {
                if ((int) $event->getElement()['uid'] === $failingContentUid) {
                    throw new RuntimeException('The rule cannot be read');
                }
            },
        );

        $removals = [];

        $engine = self::createStub(SearchEngineInterface::class);
        $engine->method('withIndexName')->willReturnSelf();
        $engine->method('deleteManyFromIndex')
            ->willReturnCallback(static function (string $tableName, array $recordUids) use (&$removals): void {
                $removals[] = [$tableName, $recordUids];
            });

        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())
            ->method('indexRecord')
            ->with(
                self::isInstanceOf(IndexingService::class),
                self::callback(static fn (array $record): bool => (int) $record['uid'] === 2),
            )
            ->willReturn(true);

        $indexerFactory = self::createStub(IndexerFactory::class);
        $indexerFactory->method('makeInstanceByType')->willReturn($indexer);

        $recordHandler     = $this->createRecordHandler($engine);
        $shownFileRequeuer = new ShownFileRequeuer(
            $this->get(IndexingServiceRepository::class),
            $this->get(ShownFileFinder::class),
            $this->get(QueueItemRepository::class),
            $this->get(IndexerFactory::class),
            $recordHandler,
            $this->get(Registry::class),
            new NullLogger(),
        );

        $this->runWorker(
            $recordHandler,
            $indexerFactory,
            shownFileRequeuer: $shownFileRequeuer,
            documentsToIndex: 1,
        );

        self::assertSame([$metadataUid], $this->fetchQueuedRecordUids('sys_file_metadata'));
        self::assertSame([], $this->fetchQueuedRecordUids('pages'));
        self::assertSame([], $removals);

        // The rule can be read again
        $failingContentUid = 0;
        $this->runWorker($recordHandler, $indexerFactory, shownFileRequeuer: $shownFileRequeuer);

        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));
        self::assertSame([['sys_file_metadata', [$metadataUid]]], $removals);
    }

    /**
     * Tests that the registered console command queues the files that content shows.
     */
    #[Test]
    public function theRegisteredCommandQueuesShownFiles(): void
    {
        $this->includeShownFiles();

        $file = $this->createFile('shown.pdf');
        $this->embedFile($file, 1);

        // The only item of the run cannot be read, so that nothing is sent to the search engine
        $this->get(QueueItemRepository::class)->insert(
            [
                'table_name'  => 'tx_missing_table',
                'record_uid'  => 1,
                'service_uid' => 2,
                'changed'     => time() + 3600,
            ],
        );

        $command = $this->get(CommandRegistry::class)->get('mkk:queue:index:worker');

        (new CommandTester($command))->execute(['--documentsToIndex' => 1]);

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Lets a content element start after the previous run of the worker.
     */
    private function startContentElementSincePreviousRun(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->update('tt_content', ['starttime' => time() - 3600], ['uid' => 1]);

        $this->get(Registry::class)
            ->set(Constants::EXTENSION_NAME, 'started-records-handled-until', time() - 7200);
    }

    /**
     * Queues the open removal of a record.
     *
     * @param string $tableName  The table of the record
     * @param int    $recordUid  The record
     * @param int    $serviceUid The indexing service whose index holds the document
     */
    private function queueRemoval(
        string $tableName,
        int $recordUid,
        int $serviceUid,
    ): void {
        $this->get(QueueItemRepository::class)->insert(
            [
                'table_name'  => $tableName,
                'record_uid'  => $recordUid,
                'service_uid' => $serviceUid,
                'action'      => QueueItem::ACTION_REMOVE,
            ],
        );
    }

    /**
     * Creates the record handler with the given search engine.
     *
     * @param SearchEngineInterface $searchEngine The search engine that is asked for the removals
     * @param LoggerInterface|null  $logger       The logger of the record handler
     *
     * @return RecordHandler The record handler
     */
    private function createRecordHandler(
        SearchEngineInterface $searchEngine,
        ?LoggerInterface $logger = null,
    ): RecordHandler {
        $searchEngineFactory = self::createStub(SearchEngineFactory::class);
        $searchEngineFactory->method('makeInstanceBySearchEngineModel')->willReturn($searchEngine);

        $connectionPool = $this->getConnectionPool();

        return new RecordHandler(
            $searchEngineFactory,
            $this->get(IndexerFactory::class),
            new PageRepository($connectionPool),
            $this->get(IndexingServiceRepository::class),
            new ContentRepository($connectionPool),
            $logger,
        );
    }

    /**
     * Runs the worker on the queue of the test database.
     *
     * @param RecordHandler              $recordHandler         The record handler that removes the documents
     * @param IndexerFactory|null        $indexerFactory        The factory of the indexers, the one of the container if omitted
     * @param StartedRecordRequeuer|null $startedRecordRequeuer Queues the started records, none if omitted
     * @param ShownFileRequeuer|null     $shownFileRequeuer     Updates the shown files, none if omitted
     * @param int                        $documentsToIndex      The limit of the run
     */
    private function runWorker(
        RecordHandler $recordHandler,
        ?IndexerFactory $indexerFactory = null,
        ?StartedRecordRequeuer $startedRecordRequeuer = null,
        ?ShownFileRequeuer $shownFileRequeuer = null,
        int $documentsToIndex = 10,
    ): void {
        $command = new IndexQueueWorkerCommand(
            $this->get(PersistenceManagerInterface::class),
            $this->get(Registry::class),
            $this->getConnectionPool(),
            $this->get(QueueItemRepository::class),
            $this->get(IndexingServiceRepository::class),
            $this->get(QueueStatusServiceInterface::class),
            $indexerFactory ?? $this->get(IndexerFactory::class),
            accessRestrictionPolicy: $this->get(AccessRestrictionPolicyInterface::class),
            recordHandler: $recordHandler,
            startedRecordRequeuer: $startedRecordRequeuer,
            shownFileRequeuer: $shownFileRequeuer,
        );
        $command->setName('mkk:queue:index:worker');

        (new CommandTester($command))->execute(['--documentsToIndex' => $documentsToIndex]);
    }
}
