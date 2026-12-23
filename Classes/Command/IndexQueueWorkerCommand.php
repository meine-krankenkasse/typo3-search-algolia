<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Command;

use Algolia\AlgoliaSearch\Exceptions\BadRequestException;
use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandlerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\ShownFileRequeuer;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\StartedRecordRequeuer;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\QueueItem;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\FileIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\QueueStatusServiceInterface;
use Override;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

use function count;

/**
 * Command for processing the search indexing queue.
 *
 * This command is responsible for processing items in the indexing queue and sending
 * them to the search engine for indexing. It can be run from the command line or
 * scheduled as a recurring task in the TYPO3 scheduler.
 *
 * The command:
 * - Retrieves queue items that need to be indexed
 * - Processes them in batches for better performance
 * - Handles errors and exceptions during indexing
 * - Updates the queue status after processing
 * - Provides progress information for the scheduler interface
 *
 * It implements ProgressProviderCommandInterface to report progress to the scheduler
 * and LoggerAwareInterface to log indexing operations and errors.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
class IndexQueueWorkerCommand extends Command implements LoggerAwareInterface, ProgressProviderCommandInterface
{
    use LoggerAwareTrait;

    /**
     * Symfony I/O helper for console output formatting.
     *
     * This property provides methods for formatted console output, including
     * tables, progress bars, and styled messages. It's initialized in the
     * execute() method with the input and output interfaces.
     */
    private SymfonyStyle $io;

    /**
     * Initializes the command with required dependencies.
     *
     * This constructor injects all the services and repositories needed for the
     * command to process indexing queue items. It follows TYPO3's dependency
     * injection pattern to ensure the command has access to all required
     * functionality without creating tight coupling.
     *
     * @param PersistenceManagerInterface           $persistenceManager        TYPO3 persistence manager for database operations
     * @param Registry                              $registry                  TYPO3 registry for persistent storage
     * @param ConnectionPool                        $connectionPool            Database connection pool for direct queries
     * @param QueueItemRepository                   $queueItemRepository       Repository for queue item operations
     * @param IndexingServiceRepository             $indexingServiceRepository Repository for indexing service configurations
     * @param QueueStatusServiceInterface           $queueStatusService        Service for tracking indexing execution status
     * @param IndexerFactory                        $indexerFactory            Factory for creating indexer instances
     * @param AccessRestrictionPolicyInterface|null $accessRestrictionPolicy   Decides which records are closed, none if omitted
     * @param RecordHandlerInterface|null           $recordHandler             Removes the documents of closed records,
     *                                                                         of records that cannot be read and
     *                                                                         of open removals
     * @param StartedRecordRequeuer|null            $startedRecordRequeuer     Queues the records whose start time was
     *                                                                         reached, none if omitted
     * @param ShownFileRequeuer|null                $shownFileRequeuer         Updates the files that content started or
     *                                                                         stopped showing, none if omitted
     */
    public function __construct(
        private PersistenceManagerInterface $persistenceManager,
        private Registry $registry,
        private ConnectionPool $connectionPool,
        private QueueItemRepository $queueItemRepository,
        private IndexingServiceRepository $indexingServiceRepository,
        private QueueStatusServiceInterface $queueStatusService,
        private IndexerFactory $indexerFactory,
        private ?AccessRestrictionPolicyInterface $accessRestrictionPolicy = null,
        private ?RecordHandlerInterface $recordHandler = null,
        private ?StartedRecordRequeuer $startedRecordRequeuer = null,
        private ?ShownFileRequeuer $shownFileRequeuer = null,
    ) {
        parent::__construct();
    }

    /**
     * Configures the command with its name, description, and options.
     *
     * This method sets up the command configuration including:
     * - A descriptive text explaining the command's purpose
     * - Command-line options that control the command's behavior
     *
     * The 'documentsToIndex' option allows users to specify how many queued
     * records are indexed in a single execution, with a default of 100. This
     * helps control resource usage and execution time, especially important
     * for scheduled tasks. The open removals are repeated in every run and do
     * not count towards it.
     *
     * @return void
     */
    #[Override]
    protected function configure(): void
    {
        parent::configure();

        $this
            ->setDescription('A worker indexing the items in the index queue.');

        $this->addOption(
            'documentsToIndex',
            'd',
            InputOption::VALUE_OPTIONAL,
            'The number of documents to index per run',
            100,
        );
    }

    /**
     * Executes the indexing process for queue items.
     *
     * This method is the main entry point for the command execution. It:
     * 1. Sets up the Symfony I/O helper for formatted console output
     * 2. Displays the command title for better user experience
     * 3. Retrieves the number of documents to index from command options
     * 4. Repeats the open removals of the queue
     * 5. Queues the records whose start time was reached since the previous run
     * 6. Updates the files that content started or stopped showing since the previous run
     * 7. Calls the indexItems() method to process the specified number of queue items
     * 8. Returns a success status code upon completion
     *
     * The method handles the high-level execution flow while delegating the actual
     * indexing work to the indexItems() method.
     *
     * @param InputInterface  $input  The command input containing options and arguments
     * @param OutputInterface $output The command output for displaying messages and progress
     *
     * @return int Command exit code (0 for success, non-zero for failure)
     */
    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $this->io->title($this->getName() ?? '');

        $this->repeatOpenRemovals();
        $this->startedRecordRequeuer?->requeue();
        $shownFilesAreKnown = $this->shownFileRequeuer?->requeue() ?? true;

        $this->indexItems(
            (int) $input->getOption('documentsToIndex'),
            $shownFilesAreKnown,
        );

        return self::SUCCESS;
    }

    /**
     * Repeats the removals the search engine did not take earlier.
     *
     * The removals of an indexing service are sent together, before anything is indexed,
     * so that a search engine that cannot be reached costs a few failed requests and not
     * one for every record. A removal that failed stays in the queue. Only the removals are
     * taken from the queue, because a record can be queued for indexing in the meantime.
     *
     * @return void
     */
    private function repeatOpenRemovals(): void
    {
        if (!($this->recordHandler instanceof RecordHandlerInterface)) {
            return;
        }

        foreach ($this->queueItemRepository->findOpenRemovals() as $removals) {
            $indexingService = $this->indexingServiceRepository
                ->findByUid($removals['serviceUid']);

            if (!($indexingService instanceof IndexingService)) {
                $this->logger?->warning(
                    'Documents may stay in the index, because their indexing service is not available',
                    [
                        'tableName'   => $removals['tableName'],
                        'recordCount' => count($removals['recordUids']),
                        'serviceUid'  => $removals['serviceUid'],
                    ],
                );
            } elseif (
                !$this->recordHandler->removeDocuments(
                    $indexingService,
                    $removals['tableName'],
                    $removals['recordUids'],
                )
            ) {
                continue;
            }

            $this->queueItemRepository->deleteByTableAndRecordUIDs(
                $removals['tableName'],
                $removals['recordUids'],
                $removals['serviceUid'],
                QueueItem::ACTION_REMOVE,
            );
        }
    }

    /**
     * Processes and indexes a batch of queue items.
     *
     * This method performs the core indexing functionality of the command:
     * 1. Retrieves a limited number of queue items from the repository
     * 2. Creates a progress bar for visual feedback during processing
     * 3. For each queue item:
     *    - Fetches the corresponding record from the database
     *    - Creates an appropriate indexer instance for the record type
     *    - Retrieves the indexing service configuration
     *    - Indexes the record using the indexer and service configuration
     *    - Removes the processed item from the queue
     *    - Updates the progress bar and registry
     * 4. Updates the last execution time in the queue status service
     * 5. Displays a success message upon completion
     *
     * A record that the search engine rejects as too big is logged and removed
     * from the queue without being indexed. A record that is closed
     * is not indexed, and its document is removed from every available
     * indexing service. An item whose handling failed for an environment reason,
     * such as a failed database query or a failed removal request, stays in the
     * queue and is handled again by a later run that reaches it. A record that
     * cannot be read, because it is deleted, hidden, not started yet, expired or
     * missing, is not indexed either. Its document is removed from every available
     * indexing service, and its queue item goes once no such removal failed. The files stay
     * in the queue while it is not known which of them content shows.
     *
     * @param int  $documentsToIndex   The maximum number of documents to process in this batch
     * @param bool $shownFilesAreKnown Whether the files that content shows could be determined
     *
     * @return void
     */
    private function indexItems(int $documentsToIndex, bool $shownFilesAreKnown): void
    {
        $this->io->text('Start indexing');
        $this->io->newLine();

        $queueItems = $this->queueItemRepository
            ->findAllLimited($documentsToIndex);

        $progressBar = $this->io->createProgressBar($queueItems->count());
        $progressBar->start();

        /** @var QueueItem $item */
        foreach ($queueItems as $item) {
            // The content that showed the file can be restricted by now
            if (!$shownFilesAreKnown && ($item->getTableName() === FileIndexer::TABLE)) {
                $progressBar->advance();

                continue;
            }

            // A record that was closed after it was queued is removed and never indexed.
            // The check runs by UID, because the record may be hidden or expired as well.
            if ($this->isClosedOrUnknown($item)) {
                $progressBar->advance();

                continue;
            }

            // Get the underlying record
            $record = $this->fetchRecord($item);

            // The database failed, so nothing is known about the record
            if ($record === false) {
                continue;
            }

            // The record cannot be read, so its document has to leave the index
            if ($record === null) {
                if ($this->removeDocumentOfMissingRecord($item)) {
                    $this->queueItemRepository->remove($item);
                    $this->persistenceManager->persistAll();
                }

                $progressBar->advance();

                continue;
            }

            // Find matching indexer
            $indexerInstance = $this->indexerFactory->makeInstanceByType($item->getTableName());

            $indexingService = $this->indexingServiceRepository
                ->findByUid($item->getServiceUid());

            try {
                // Perform indexing using each separate indexing service
                if ($indexingService instanceof IndexingService) {
                    $indexerInstance?->indexRecord(
                        $indexingService,
                        $record,
                    );
                }
            } catch (BadRequestException $exception) {
                if (!str_contains($exception->getMessage(), 'Record is too big')) {
                    throw $exception;
                }

                // The record still exceeds the search engine's size limit
                // (for file records even after content truncation, other
                // record types have no truncation step and may simply be
                // inherently oversized). Log it, then fall through to the
                // same removal as a successful run, instead of leaving it
                // in place where it would fail again on every future run.
                $this->logger?->warning(
                    'Record exceeds search engine size limit, removed from queue without indexing',
                    [
                        'tableName' => $item->getTableName(),
                        'recordUid' => $item->getRecordUid(),
                        'exception' => $exception->getMessage(),
                    ],
                );
            }

            // Remove index item from queue
            $this->queueItemRepository->remove($item);
            $this->persistenceManager->persistAll();

            $progressBar->advance();

            // Track progress in the registry
            $this->registry->set(
                Constants::EXTENSION_NAME,
                'index-queue-worker-progress',
                $progressBar->getProgressPercent(),
            );
        }

        $this->queueStatusService
            ->setLastExecutionTime(time());

        // @extensionScannerIgnoreLine
        $progressBar->finish();
        $this->io->newLine(2);

        $this->io->success('Indexing done');
    }

    /**
     * Tells whether a queue item must not be indexed because its record is closed,
     * or because that cannot be decided. A closed record is removed
     * from the index, and its queue item stays when that failed.
     *
     * @param QueueItem $item The queue item
     *
     * @return bool TRUE if the item is not indexed in this run
     */
    private function isClosedOrUnknown(QueueItem $item): bool
    {
        $policy = $this->accessRestrictionPolicy;

        if (
            !($policy instanceof AccessRestrictionPolicyInterface)
            || !($this->recordHandler instanceof RecordHandlerInterface)
            || !$policy->isEnabled()
        ) {
            return false;
        }

        try {
            $closed = $policy->findClosedRecordUids(
                $item->getTableName(),
                [$item->getRecordUid()],
                $policy->findClosedPageUids(),
            );
        } catch (AccessRestrictionException $exception) {
            $this->logger?->error(
                'The access to the record of a queue item could not be decided completely',
                [
                    'tableName' => $item->getTableName(),
                    'recordUid' => $item->getRecordUid(),
                    'exception' => $exception,
                ],
            );

            $closed = $exception->getClosedRecordUids();

            // Nothing is known about the record, so its queue item and its document stay
            if ($closed === []) {
                return true;
            }
        }

        if ($closed === []) {
            return false;
        }

        $this->removeDocumentOfItem(
            $this->recordHandler,
            $item,
            'A queue item was kept, because the document of its closed record could not be removed',
        );

        return true;
    }

    /**
     * Removes the document of a record that cannot be read from the index.
     *
     * @param QueueItem $item The queue item of the record
     *
     * @return bool TRUE if the queue item is done, FALSE if it has to stay
     */
    private function removeDocumentOfMissingRecord(QueueItem $item): bool
    {
        if (!($this->recordHandler instanceof RecordHandlerInterface)) {
            return false;
        }

        $removed = $this->removeDocumentOfItem(
            $this->recordHandler,
            $item,
            'A queue item was kept, because the document of its missing record could not be removed',
        );

        // The removal does not reach a hidden or deleted indexing service
        if (
            $removed
            && !($this->indexingServiceRepository->findByUid($item->getServiceUid()) instanceof IndexingService)
        ) {
            $this->logger?->warning(
                'A document may stay in the index, because its indexing service is not available',
                [
                    'tableName'  => $item->getTableName(),
                    'recordUid'  => $item->getRecordUid(),
                    'serviceUid' => $item->getServiceUid(),
                ],
            );
        }

        return $removed;
    }

    /**
     * Removes the document of the record of a queue item from the indexes of its table and
     * logs a removal that failed.
     *
     * @param RecordHandlerInterface $recordHandler  The record handler that removes the document
     * @param QueueItem              $item           The queue item of the record
     * @param string                 $failureMessage The message that is logged when the removal failed
     *
     * @return bool TRUE if no removal failed for an available indexing service, FALSE if the
     *              queue item has to stay
     */
    private function removeDocumentOfItem(
        RecordHandlerInterface $recordHandler,
        QueueItem $item,
        string $failureMessage,
    ): bool {
        if (
            $recordHandler->removeClosedRecords(
                $item->getTableName(),
                [$item->getRecordUid()],
            )
        ) {
            return true;
        }

        $this->logger?->error(
            $failureMessage,
            [
                'tableName' => $item->getTableName(),
                'recordUid' => $item->getRecordUid(),
            ],
        );

        return false;
    }

    /**
     * Retrieves the database record corresponding to a queue item.
     *
     * This method performs a database query to fetch the complete record that
     * is referenced by a queue item. It:
     * 1. Gets a query builder for the appropriate database table
     * 2. Builds a query to select all fields from the record with the specified UID
     * 3. Executes the query and returns the record as an associative array
     * 4. Catches any exceptions that might occur during the database operation
     *
     * The method is designed to be fault-tolerant, returning false if any errors
     * occur during the database operation rather than allowing exceptions to
     * propagate and potentially disrupt the entire indexing process. A record that
     * the query does not find is told apart from that, because only then its
     * document may be removed from the index.
     *
     * @param QueueItem $item The queue item containing table name and record UID information
     *
     * @return array<string, mixed>|false|null The record as an associative array, NULL if the record cannot be read, FALSE if the query failed
     */
    private function fetchRecord(QueueItem $item): array|false|null
    {
        try {
            $queryBuilder = $this->connectionPool
                ->getQueryBuilderForTable($item->getTableName());

            $record = $queryBuilder
                ->select('*')
                ->from($item->getTableName())
                ->where(
                    $queryBuilder->expr()->eq(
                        'uid',
                        $item->getRecordUid(),
                    ),
                )
                ->executeQuery()
                ->fetchAssociative();

            return ($record === false) ? null : $record;
        } catch (Throwable) {
            // Intentionally catching all exceptions: TYPO3's QueryBuilder methods declare
            // @throws annotations for Doctrine exceptions, but the actual exceptions may vary.
            // A failing query should not abort the entire indexing run.
            return false;
        }
    }

    /**
     * Returns the current progress percentage of the indexing process.
     *
     * This method implements the ProgressProviderCommandInterface by retrieving
     * the current progress from the TYPO3 registry. The progress is stored in the
     * registry during the indexing process by the indexItems() method, allowing
     * the scheduler to display accurate progress information.
     *
     * The progress value is stored in the registry as a decimal between 0 and 1,
     * but is returned as a percentage between 0 and 100 to conform to the
     * interface requirements. If no progress value is found in the registry
     * (e.g., if the command hasn't started yet), it returns 0.
     *
     * @return float The progress percentage as a value between 0 and 100
     */
    #[Override]
    public function getProgress(): float
    {
        /** @var int|null $progress */
        $progress = $this->registry->get(
            Constants::EXTENSION_NAME,
            'index-queue-worker-progress',
        );

        return $progress !== null ? $progress * 100.0 : 0;
    }
}
