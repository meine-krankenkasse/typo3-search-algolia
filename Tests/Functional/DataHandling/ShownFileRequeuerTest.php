<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\DataHandling;

use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandler;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandlerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\ShownFileRequeuer;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\ShownFileFinder;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersEventListenerTrait;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\ShowsFilesInContentTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

/**
 * Functional tests for ShownFileRequeuer.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(ShownFileRequeuer::class)]
final class ShownFileRequeuerTest extends AbstractFunctionalTestCase
{
    use RegistersEventListenerTrait;
    use ShowsFilesInContentTrait;

    /**
     * The file removals the search engine was asked for.
     *
     * @var list<int[]>
     */
    private array $removals = [];

    /**
     * Imports the content elements and the file indexing service.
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

        $this->includeShownFiles();
    }

    /**
     * Tests that a shown file is queued by the first call and not again by the next one.
     */
    #[Test]
    public function aShownFileIsQueuedOnce(): void
    {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 1);

        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));

        $this->emptyQueue();
        $this->requeue();

        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));
        self::assertSame([], $this->removals);
    }

    /**
     * Tests that the document of a file is removed when no content shows the file any longer,
     * and stays while another content element shows it.
     */
    #[Test]
    public function aFileThatIsNoLongerShownIsRemoved(): void
    {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 1);
        $this->embedFile($file, 2);
        $this->requeue();

        $this->changeRecord('tt_content', 1, ['hidden' => 1]);
        $this->requeue();

        self::assertSame([], $this->removals);

        $this->changeRecord('tt_content', 2, ['hidden' => 1]);
        $this->requeue();

        self::assertSame([[$this->getMetadataUid($file)]], $this->removals);
        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));

        $this->requeue();

        self::assertCount(1, $this->removals, 'The removal is not repeated');
    }

    /**
     * Tests that a file that is no longer shown stays while it is in a selected collection.
     */
    #[Test]
    public function aFileOfASelectedCollectionStaysWhenItIsNoLongerShown(): void
    {
        $file = $this->createFile('docs/embedded.pdf');
        $this->createFolderCollection(true);
        $this->embedFile($file, 1);
        $this->requeue();

        $this->changeRecord('tt_content', 1, ['hidden' => 1]);
        $this->requeue();

        self::assertSame([], $this->removals);
    }

    /**
     * Tests that the document of a shown file is removed once the option is off, and that the
     * file is queued again when the option is back on.
     */
    #[Test]
    public function theOptionDecidesWhetherShownFilesAreIndexed(): void
    {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 1);
        $this->requeue();

        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 0]);
        $this->requeue();

        self::assertSame([[$this->getMetadataUid($file)]], $this->removals);
        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));

        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 1]);
        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that a call that ends with an exception is repeated by the next one, so that no
     * shown file is lost.
     */
    #[Test]
    public function aFailedCallIsRepeated(): void
    {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 1);

        $recordHandler = self::createStub(RecordHandlerInterface::class);
        $recordHandler->method('updateRecordsInQueue')
            ->willThrowException(new RuntimeException('The queue cannot be written'));

        try {
            $this->requeue(recordHandler: $recordHandler);
            self::fail('The exception of the record handler ends the call');
        } catch (RuntimeException $exception) {
            self::assertSame('The queue cannot be written', $exception->getMessage());
        }

        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that nothing is removed when it cannot be decided which content is public, and
     * that the failure is logged.
     */
    #[Test]
    public function nothingChangesWhenTheAccessCannotBeDecided(): void
    {
        $this->embedFile($this->createFile('embedded.pdf'), 1);
        $this->requeue();

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (): never {
                throw new RuntimeException('The rule cannot be read');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        $this->requeue($logger);

        self::assertSame([], $this->removals);
    }

    /**
     * Tests that queueing the whole indexing service takes the shown files and those of the
     * selected collections, a file of both once.
     */
    #[Test]
    public function theIndexingServiceQueuesShownFilesAndThoseOfItsCollections(): void
    {
        $shown     = $this->createFile('shown.pdf');
        $both      = $this->createFile('docs/both.pdf');
        $collected = $this->createFile('docs/collected.pdf');
        $this->createFile('unused.pdf');

        $this->embedFile($shown, 1);
        $this->embedFile($both, 1);
        $this->createFolderCollection(true);

        $this->enqueueAll();

        self::assertSame(
            [
                $this->getMetadataUid($shown),
                $this->getMetadataUid($both),
                $this->getMetadataUid($collected),
            ],
            $this->fetchQueuedRecordUids('sys_file_metadata'),
        );
    }

    /**
     * Tests that queueing the whole indexing service takes the shown files alone while no
     * collection is selected.
     */
    #[Test]
    public function theIndexingServiceQueuesNoFileOfACollectionThatIsNotSelected(): void
    {
        $shown = $this->createFile('shown.pdf');
        $this->createFile('docs/collected.pdf');
        $this->embedFile($shown, 1);
        $this->createFolderCollection(false);

        $this->enqueueAll();

        self::assertSame([$this->getMetadataUid($shown)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that an indexing service without the option and without a selected collection
     * queues the files of every collection.
     */
    #[Test]
    public function withoutTheOptionAnEmptySelectionStandsForEveryCollection(): void
    {
        $this->embedFile($this->createFile('shown.pdf'), 1);
        $collected = $this->createFile('docs/collected.pdf');
        $this->createFolderCollection(false);
        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 0]);

        $this->enqueueAll();

        self::assertSame([$this->getMetadataUid($collected)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that a shown file can be queued on its own.
     */
    #[Test]
    public function aShownFileCanBeQueuedOnItsOwn(): void
    {
        $file   = $this->createFile('shown.pdf');
        $unused = $this->createFile('unused.pdf');
        $this->embedFile($file, 1);

        $indexer = $this->get(IndexerFactory::class)
            ->makeInstanceByType('sys_file_metadata')
            ?->withIndexingService($this->getFileIndexingService());

        self::assertSame(1, $indexer?->enqueueOne($this->getMetadataUid($file)));
        self::assertSame(0, $indexer->enqueueOne($this->getMetadataUid($unused)));
    }

    /**
     * Tests that an indexer that queues lists of files looks up the shown files for each list.
     */
    #[Test]
    public function theShownFilesAreReadForEveryListOfFiles(): void
    {
        $file        = $this->createFile('shown.pdf');
        $metadataUid = $this->getMetadataUid($file);

        $indexer = $this->get(IndexerFactory::class)
            ->makeInstanceByType('sys_file_metadata')
            ?->withIndexingService($this->getFileIndexingService());

        self::assertSame([], $indexer?->enqueueEligible([$metadataUid]));

        $this->embedFile($file, 1);

        self::assertSame([$metadataUid], $indexer->enqueueEligible([$metadataUid]));
    }

    /**
     * Creates a file collection of the folder "docs".
     *
     * @param bool $isSelected Whether the file indexing service uses the collection
     */
    private function createFolderCollection(bool $isSelected): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('sys_file_collection')
            ->insert(
                'sys_file_collection',
                ['uid' => 1, 'type' => 'folder', 'folder_identifier' => '1:/docs/'],
            );

        if ($isSelected) {
            $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['file_collections' => '1']);
        }
    }

    /**
     * Queues all files of the file indexing service like the Queue module.
     */
    private function enqueueAll(): void
    {
        $this->get(IndexerFactory::class)
            ->makeInstanceByType('sys_file_metadata')
            ?->withIndexingService($this->getFileIndexingService())
            ->enqueueAll();
    }

    /**
     * Empties the queue like a run of the queue worker.
     */
    private function emptyQueue(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_queueitem')
            ->truncate('tx_typo3searchalgolia_domain_model_queueitem');
    }

    /**
     * Calls the subject with a search engine that records the removals.
     *
     * @param LoggerInterface             $logger        The logger of the subject
     * @param RecordHandlerInterface|null $recordHandler The record handler, the real one if omitted
     */
    private function requeue(
        LoggerInterface $logger = new NullLogger(),
        ?RecordHandlerInterface $recordHandler = null,
    ): void {
        // Every run of the queue worker reads the indexing services anew
        $this->get(PersistenceManagerInterface::class)->clearState();

        $searchEngine = self::createStub(SearchEngineInterface::class);
        $searchEngine->method('withIndexName')->willReturnSelf();
        $searchEngine->method('deleteManyFromIndex')
            ->willReturnCallback(function (string $tableName, array $recordUids): void {
                self::assertSame('sys_file_metadata', $tableName);

                $this->removals[] = $recordUids;
            });

        $searchEngineFactory = self::createStub(SearchEngineFactory::class);
        $searchEngineFactory->method('makeInstanceBySearchEngineModel')->willReturn($searchEngine);

        $recordHandler ??= new RecordHandler(
            $searchEngineFactory,
            $this->get(IndexerFactory::class),
            new PageRepository($this->getConnectionPool()),
            $this->get(IndexingServiceRepository::class),
            new ContentRepository($this->getConnectionPool()),
        );

        (new ShownFileRequeuer(
            $this->get(IndexingServiceRepository::class),
            $this->get(ShownFileFinder::class),
            $recordHandler,
            $this->get(Registry::class),
            $logger,
        ))->requeue();
    }
}
