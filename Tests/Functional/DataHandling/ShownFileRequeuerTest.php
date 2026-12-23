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
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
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
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

use function array_keys;
use function array_unique;
use function array_values;
use function in_array;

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
     * The removals the search engine was asked for, grouped by table.
     *
     * @var array<string, list<int[]>>
     */
    private array $removals = [];

    /**
     * Imports the content elements and the file indexing service.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importContentAndIncludeShownFiles();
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

        self::assertTrue($this->requeue(), 'The shown files are known without a change too');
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

        self::assertSame(['sys_file_metadata' => [[$this->getMetadataUid($file)]]], $this->removals);
        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));

        $this->requeue();

        self::assertCount(1, $this->removals['sys_file_metadata'], 'The removal is not repeated');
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
     * Tests that a shown file whose folder is gone from the disk does not end the call, so that
     * the document of another file that is no longer shown is removed.
     */
    #[Test]
    public function aFileWithoutItsFolderDoesNotEndTheCall(): void
    {
        $this->createFile('docs/collected.pdf');
        $this->createFolderCollection(true);

        $gone      = $this->createFile('old/gone.pdf');
        $withdrawn = $this->createFile('withdrawn.pdf');
        $this->embedFile($gone, 1);
        $this->embedFile($withdrawn, 2);
        $this->requeue();

        GeneralUtility::rmdir($this->instancePath . '/fileadmin/old', true);
        $this->changeRecord('tt_content', 1, ['hidden' => 1]);
        $this->changeRecord('tt_content', 2, ['hidden' => 1]);
        $this->requeue();

        self::assertSame(['sys_file_metadata'], array_keys($this->removals));
        self::assertCount(1, $this->removals['sys_file_metadata']);
        self::assertEqualsCanonicalizing(
            [$this->getMetadataUid($gone), $this->getMetadataUid($withdrawn)],
            $this->removals['sys_file_metadata'][0],
        );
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

        self::assertSame(['sys_file_metadata' => [[$this->getMetadataUid($file)]]], $this->removals);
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
     * Tests that nothing changes for any file while it cannot be decided for one indexing
     * service which content is public, that the failure is logged, and that the changes follow
     * once it can be decided.
     *
     * @param int $failingContentUid The content element a listener fails for
     */
    #[Test]
    #[TestWith([1], 'first indexing service')]
    #[TestWith([3], 'second indexing service')]
    public function nothingChangesWhileTheAccessCannotBeDecided(int $failingContentUid): void
    {
        $this->createIndexingServicesOfTwoPages();
        $this->embedFile($this->createFile('first.pdf'), 1);
        $this->embedFile($this->createFile('second.pdf'), 3);
        $withdrawn = $this->createFile('withdrawn.pdf');
        $this->embedFile($withdrawn, 2);
        $this->requeue();
        $this->emptyQueue();

        $this->changeRecord('tt_content', 2, ['hidden' => 1]);
        $added = $this->createFile('added.pdf');
        $this->embedFile($added, 1);
        $this->embedFile($added, 3);

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event) use (&$failingContentUid): void {
                if ((int) $event->getElement()['uid'] === $failingContentUid) {
                    throw new RuntimeException('The rule cannot be read');
                }
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        self::assertFalse($this->requeue($logger));
        self::assertSame([], $this->removals);
        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));

        // The rule can be read again
        $failingContentUid = 0;

        self::assertTrue($this->requeue());
        self::assertSame(['sys_file_metadata' => [[$this->getMetadataUid($withdrawn)]]], $this->removals);
        self::assertSame(
            [$this->getMetadataUid($added)],
            array_values(array_unique($this->fetchQueuedRecordUids('sys_file_metadata'))),
        );
    }

    /**
     * Tests that the shown files are compared for each indexing service on its own.
     */
    #[Test]
    public function everyIndexingServiceHasItsOwnShownFiles(): void
    {
        $this->createIndexingServicesOfTwoPages();
        $this->embedFile($this->createFile('first.pdf'), 1);
        $this->embedFile($this->createFile('second.pdf'), 3);
        $this->requeue();
        $this->emptyQueue();

        $this->requeue();

        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));

        $added = $this->createFile('added.pdf');
        $this->embedFile($added, 3);
        $this->requeue();

        self::assertSame([$this->getMetadataUid($added)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that a file that was queued by hand is taken from the queue when its content is
     * restricted before the next call, unless a selected collection holds the file.
     *
     * @param string $fileName The name of the file, with its folder
     * @param bool   $isKept   Whether the file stays in the queue
     */
    #[Test]
    #[TestWith(['queued.pdf', false], 'shown only')]
    #[TestWith(['docs/queued.pdf', true], 'in a selected collection')]
    #[TestWith(['docs/sub/queued.pdf', false], 'below a collection that is not recursive')]
    public function aQueuedFileThatIsNoLongerShownLeavesTheQueue(
        string $fileName,
        bool $isKept,
    ): void {
        $file        = $this->createFile($fileName);
        $metadataUid = $this->getMetadataUid($file);
        $this->createFile('docs/other.pdf');
        $this->createFolderCollection(true);
        $this->requeue();

        $this->embedFile($file, 1);
        $this->enqueueAll();
        self::assertContains($metadataUid, $this->fetchQueuedRecordUids('sys_file_metadata'));

        $this->changeRecord('tt_content', 1, ['fe_group' => '1']);
        $this->requeue();

        self::assertSame($isKept, in_array($metadataUid, $this->fetchQueuedRecordUids('sys_file_metadata'), true));
    }

    /**
     * Tests that a waiting file whose metadata does not exist any more leaves the queue.
     */
    #[Test]
    public function aQueuedFileWithoutMetadataLeavesTheQueue(): void
    {
        $this->get(QueueItemRepository::class)
            ->insert(['table_name' => 'sys_file_metadata', 'record_uid' => 999, 'service_uid' => 4]);

        $this->requeue();

        self::assertSame([], $this->fetchQueuedRecordUids('sys_file_metadata'));
        self::assertSame(['sys_file_metadata' => [[999]]], $this->removals);
    }

    /**
     * Tests that a waiting file of a selected collection is not offered to another indexing
     * service, which has its document already.
     */
    #[Test]
    public function aWaitingFileOfACollectionIsNotQueuedForAnotherIndexingService(): void
    {
        $file = $this->createFile('docs/collected.pdf');
        $this->createFolderCollection(true);
        $this->createIndexingServicesOfTwoPages();
        $this->requeue();
        $this->enqueueAll();

        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that a waiting file that content still shows is not offered to another indexing
     * service, which has its document already.
     */
    #[Test]
    public function aWaitingShownFileIsNotQueuedForAnotherIndexingService(): void
    {
        $file = $this->createFile('shown.pdf');
        $this->createIndexingServicesOfTwoPages();
        $this->embedFile($file, 1);
        $this->embedFile($file, 3);
        $this->requeue();
        $this->emptyQueue();
        $this->enqueueAll();

        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that the files of every collection stay in the queue while the option is off and
     * no collection is selected.
     */
    #[Test]
    public function withoutTheOptionTheQueuedFilesStay(): void
    {
        $collected = $this->createFile('docs/collected.pdf');
        $this->createFolderCollection(false);
        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 0]);
        $this->enqueueAll();

        $this->requeue();

        self::assertSame([$this->getMetadataUid($collected)], $this->fetchQueuedRecordUids('sys_file_metadata'));
        self::assertSame([], $this->removals);
    }

    /**
     * Tests that a waiting file outside of the selected file collection stays in the queue while
     * the option is off.
     */
    #[Test]
    public function withoutTheOptionAQueuedFileOutsideOfTheCollectionStays(): void
    {
        $file = $this->createFile('other.pdf');
        $this->createFolderCollection(true);
        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 0]);
        $this->get(QueueItemRepository::class)->insert([
            'table_name'  => 'sys_file_metadata',
            'record_uid'  => $this->getMetadataUid($file),
            'service_uid' => 4,
        ]);

        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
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
     * Tests that a file indexing service that uses neither the option nor a selected file
     * collection keeps its queue entries and its documents when another service shows a file.
     */
    #[Test]
    public function aServiceWithoutTheOptionAndWithoutCollectionsIsLeftAlone(): void
    {
        $file = $this->createFile('docs/shown.pdf');
        $this->embedFile($file, 1);
        $this->createFolderCollection(false);
        $this->createServiceWithoutTheOption();
        $this->get(QueueItemRepository::class)->insert([
            'table_name'  => 'sys_file_metadata',
            'record_uid'  => $this->getMetadataUid($file),
            'service_uid' => 14,
        ]);

        $this->requeue();

        self::assertCount(
            2,
            $this->fetchQueuedRecordUids('sys_file_metadata'),
            'The file is queued for the service that shows it and stays queued for the other one',
        );
        self::assertSame([], $this->removals);
    }

    /**
     * Tests that a service that is left alone does not keep the services behind it from
     * queueing their shown files.
     */
    #[Test]
    public function aServiceBehindOneThatIsLeftAloneQueuesItsShownFiles(): void
    {
        $file = $this->createFile('shown.pdf');
        $this->embedFile($file, 1);
        $this->createServiceWithoutTheOption();
        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 0]);
        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 14, ['include_shown_files' => 1]);

        $this->requeue();

        self::assertSame([$this->getMetadataUid($file)], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that the translated metadata of a shown file queues the metadata of the default
     * language.
     */
    #[Test]
    public function theTranslatedMetadataOfAShownFileQueuesTheFile(): void
    {
        $file        = $this->createFile('shown.pdf');
        $metadataUid = $this->getMetadataUid($file);
        $this->embedFile($file, 1);
        $this->getConnectionPool()
            ->getConnectionForTable('sys_file_metadata')
            ->insert(
                'sys_file_metadata',
                ['uid' => 500, 'file' => $file->getUid(), 'sys_language_uid' => 1, 'l10n_parent' => $metadataUid],
            );

        $acceptedUids = $this->get(IndexerFactory::class)
            ->makeInstanceByType('sys_file_metadata')
            ?->withIndexingService($this->getFileIndexingService())
            ->enqueueEligible([500]);

        self::assertSame([500], $acceptedUids);
        self::assertSame([$metadataUid], $this->fetchQueuedRecordUids('sys_file_metadata'));
    }

    /**
     * Tests that the document of a restricted file leaves an index that a service without the
     * option and without a selected file collection shares.
     */
    #[Test]
    public function aServiceThatIsLeftAloneDoesNotKeepADocumentInASharedIndex(): void
    {
        $file = $this->createFile('shown.pdf');
        $this->embedFile($file, 1);
        $this->createServiceWithoutTheOption(false);
        $this->requeue();
        $this->changeRecord('tt_content', 1, ['fe_group' => '1']);

        $this->requeue();

        self::assertSame(['sys_file_metadata' => [[$this->getMetadataUid($file)]]], $this->removals);
    }

    /**
     * Tests that a file that content no longer shows keeps its document when the selected file
     * collection of a service without the option holds it in the same index.
     */
    #[Test]
    public function aServiceWithoutTheOptionKeepsTheFilesOfItsCollection(): void
    {
        $file = $this->createFile('docs/shown.pdf');
        $this->embedFile($file, 1);
        $this->createFolderCollection(false);
        $this->createServiceWithoutTheOption(false, '1');
        $this->requeue();
        $this->changeRecord('tt_content', 1, ['hidden' => 1]);

        $this->requeue();

        self::assertSame([], $this->removals);
    }

    /**
     * Limits the file indexing service to one page, and adds a second one for another page.
     */
    private function createIndexingServicesOfTwoPages(): void
    {
        $this->changeRecord(
            'tx_typo3searchalgolia_domain_model_indexingservice',
            4,
            ['pages_recursive' => '', 'pages_single' => '2'],
        );

        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_indexingservice')
            ->insert(
                'tx_typo3searchalgolia_domain_model_indexingservice',
                [
                    ...$this->fetchRow('tx_typo3searchalgolia_domain_model_indexingservice', 4),
                    'uid'          => 14,
                    'pages_single' => '3',
                ],
            );
    }

    /**
     * Creates a second file indexing service that does not use the option.
     *
     * @param bool   $hasOwnIndex     Whether the service writes to an index of its own
     * @param string $fileCollections The selected file collections
     */
    private function createServiceWithoutTheOption(
        bool $hasOwnIndex = true,
        string $fileCollections = '',
    ): void {
        $service      = $this->fetchRow('tx_typo3searchalgolia_domain_model_indexingservice', 4);
        $searchEngine = $this->fetchRow(
            'tx_typo3searchalgolia_domain_model_searchengine',
            (int) $service['search_engine'],
        );

        if ($hasOwnIndex) {
            $this->getConnectionPool()
                ->getConnectionForTable('tx_typo3searchalgolia_domain_model_searchengine')
                ->insert(
                    'tx_typo3searchalgolia_domain_model_searchengine',
                    [...$searchEngine, 'uid' => 99, 'index_name' => 'other'],
                );

            $service['search_engine'] = 99;
        }

        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_indexingservice')
            ->insert(
                'tx_typo3searchalgolia_domain_model_indexingservice',
                [...$service, 'uid' => 14, 'include_shown_files' => 0, 'file_collections' => $fileCollections],
            );
    }

    /**
     * Returns a row.
     *
     * @param string $tableName The table
     * @param int    $uid       The UID of the row
     *
     * @return array<string, mixed> The row
     */
    private function fetchRow(string $tableName, int $uid): array
    {
        $row = $this->getConnectionPool()
            ->getConnectionForTable($tableName)
            ->select(['*'], $tableName, ['uid' => $uid])
            ->fetchAssociative();

        self::assertIsArray($row);

        return $row;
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
     *
     * @return bool The answer of the subject
     */
    private function requeue(
        LoggerInterface $logger = new NullLogger(),
        ?RecordHandlerInterface $recordHandler = null,
    ): bool {
        // Every run of the queue worker reads the indexing services anew
        $this->get(PersistenceManagerInterface::class)->clearState();

        $searchEngine = self::createStub(SearchEngineInterface::class);
        $searchEngine->method('withIndexName')->willReturnSelf();
        $searchEngine->method('deleteManyFromIndex')
            ->willReturnCallback(function (string $tableName, array $recordUids): void {
                $this->removals[$tableName][] = $recordUids;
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

        return (new ShownFileRequeuer(
            $this->get(IndexingServiceRepository::class),
            $this->get(ShownFileFinder::class),
            $this->get(QueueItemRepository::class),
            $this->get(IndexerFactory::class),
            $recordHandler,
            $this->get(Registry::class),
            $logger,
        ))->requeue();
    }
}
