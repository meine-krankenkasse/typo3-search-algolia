<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Result;
use MeineKrankenkasse\Typo3SearchAlgolia\Builder\DocumentBuilder;
use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\IndexerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\InScopeRecordUidProviderInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use Override;
use RuntimeException;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DefaultRestrictionContainer;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_chunk;
use function array_diff;
use function array_filter;
use function array_flip;
use function array_map;
use function array_push;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function intval;
use function time;

/**
 * Abstract base class for all indexers.
 *
 * This abstract class provides the foundation for all indexers in the system.
 * It implements common functionality for:
 *
 * - Indexing records in search engines
 * - Managing queue items for indexing
 * - Handling record retrieval with proper constraints
 * - Supporting page-based filtering
 * - Managing indexing service configurations
 *
 * Concrete indexer implementations should extend this class and implement
 * the required abstract methods to provide specific indexing behavior
 * for different content types (pages, content elements, files, etc.).
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
abstract class AbstractIndexer implements IndexerInterface, InScopeRecordUidProviderInterface
{
    /**
     * The currently used indexing service instance.
     *
     * This property stores the configuration for the current indexing operation,
     * including which search engine to use, which pages to index, and other
     * indexer-specific settings. It is set via the withIndexingService() method.
     */
    protected ?IndexingService $indexingService = null;

    /**
     * Whether hidden pages should be excluded from indexing or not.
     *
     * When set to true, pages marked as hidden in the TYPO3 backend will be
     * excluded from indexing operations. This affects both direct page indexing
     * and the retrieval of page hierarchies for recursive indexing.
     * It is set via the withExcludeHiddenPages() method.
     */
    protected bool $excludeHiddenPages = false;

    /**
     * Maximum number of records initQueueItemRecords() returns, 0 for unbounded.
     *
     * Only findRecordUidsInScope() sets it, on a clone of its own, so the
     * queueing methods always work with the complete eligible set. It is a
     * property rather than a parameter so initQueueItemRecords() keeps the
     * signature subclasses override.
     */
    protected int $queueItemRecordLimit = 0;

    /**
     * The page UIDs that the indexing service selects, while a list of records is queued.
     *
     * The walk through the selected page tree is the same for every block of a long list,
     * so it is read once for the list. The value is only held during enqueueEligible(), a
     * tree can change between two calls.
     *
     * @var int[]|null
     */
    private ?array $pagesOfQueueRun = null;

    /**
     * The pages closed to anonymous visitors, while a list of records is queued.
     *
     * Like the selected pages they are read once for a list and held only during
     * enqueueEligible(), because a save can change the access of a page at any time.
     *
     * @var array<int, true>|null
     */
    private ?array $closedPagesOfQueueRun = null;

    /**
     * Constructor for the abstract indexer.
     *
     * Initializes the indexer with all required dependencies for database access,
     * site handling, page operations, search engine creation, queue management,
     * and document building.
     *
     * @param ConnectionPool                        $connectionPool          Database connection pool for executing queries
     * @param SiteFinder                            $siteFinder              Service for finding and handling TYPO3 sites
     * @param PageRepository                        $pageRepository          Repository for page-related operations
     * @param SearchEngineFactory                   $searchEngineFactory     Factory for creating search engine instances
     * @param QueueItemRepository                   $queueItemRepository     Repository for managing indexing queue items
     * @param DocumentBuilder                       $documentBuilder         Builder for creating document objects
     * @param AccessRestrictionPolicyInterface|null $accessRestrictionPolicy Decides which records are closed to
     *                                                                       anonymous visitors, taken from the
     *                                                                       container if omitted
     */
    public function __construct(
        protected ConnectionPool $connectionPool,
        protected SiteFinder $siteFinder,
        protected PageRepository $pageRepository,
        protected SearchEngineFactory $searchEngineFactory,
        protected QueueItemRepository $queueItemRepository,
        private readonly DocumentBuilder $documentBuilder,
        private readonly ?AccessRestrictionPolicyInterface $accessRestrictionPolicy = null,
    ) {
    }

    /**
     * Indexes a single record in the search engine.
     *
     * This method performs the complete indexing process for a single record:
     *
     * 1. Creates a search engine instance based on the indexing service configuration
     * 2. Builds a document from the record using the document builder
     * 3. Opens the appropriate index in the search engine
     * 4. Updates the document in the search engine
     * 5. Commits the changes and closes the index
     *
     * @param IndexingService     $indexingService The indexing service configuration to use
     * @param array<string,mixed> $record          The record data to be indexed, containing
     *                                             database fields and values
     *
     * @return bool True if indexing was successful, false otherwise
     */
    #[Override]
    public function indexRecord(IndexingService $indexingService, array $record): bool
    {
        $searchEngineService = $this->searchEngineFactory
            ->makeInstanceBySearchEngineModel($indexingService->getSearchEngine());

        if (!($searchEngineService instanceof SearchEngineInterface)) {
            return false;
        }

        // Build the document
        $document = $this->documentBuilder
            ->setIndexer($this)
            ->setRecord($record)
            ->setIndexingService($indexingService)
            ->assemble()
            ->getDocument();

        $searchEngineService->indexOpen(
            $indexingService->getSearchEngine()->getIndexName(),
        );

        $result = $searchEngineService->documentUpdate($document);

        $searchEngineService->indexCommit();
        $searchEngineService->indexClose();

        return $result;
    }

    /**
     * Creates a new instance of the indexer with the specified indexing service.
     *
     * This method implements the immutable pattern by creating a clone of the current
     * indexer instance with a different indexing service configuration. This allows
     * for fluent method chaining without modifying the original instance.
     *
     * @param IndexingService $indexingService The indexing service configuration to use
     *
     * @return static A new instance with the specified indexing service
     */
    #[Override]
    public function withIndexingService(IndexingService $indexingService): IndexerInterface
    {
        $clone                  = clone $this;
        $clone->indexingService = $indexingService;

        return $clone;
    }

    /**
     * Creates a new instance of the indexer with the specified hidden pages exclusion setting.
     *
     * This method implements the immutable pattern by creating a clone of the current
     * indexer instance with a different setting for excluding hidden pages. This allows
     * for fluent method chaining without modifying the original instance.
     *
     * @param bool $excludeHiddenPages Whether to exclude hidden pages from indexing
     *
     * @return static A new instance with the specified hidden pages exclusion setting
     */
    #[Override]
    public function withExcludeHiddenPages(bool $excludeHiddenPages): IndexerInterface
    {
        $clone                     = clone $this;
        $clone->excludeHiddenPages = $excludeHiddenPages;

        return $clone;
    }

    /**
     * Removes a single record from the indexing queue.
     *
     * This method deletes the queue item for a specific record, effectively
     * removing it from the list of records to be indexed.
     *
     * @param int $recordUid The unique identifier of the record to remove from the queue
     *
     * @return IndexerInterface The current indexer instance for method chaining
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function dequeueOne(int $recordUid): IndexerInterface
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        $this->queueItemRepository
            ->deleteByTableAndRecordUIDs(
                $this->getTable(),
                [
                    $recordUid,
                ],
                (int) $this->indexingService->getUid(),
            );

        return $this;
    }

    /**
     * Removes multiple records from the indexing queue.
     *
     * This method deletes the queue items for a set of records, effectively
     * removing them from the list of records to be indexed.
     *
     * @param int[] $recordUids An array of record UIDs to remove from the queue
     *
     * @return IndexerInterface The current indexer instance for method chaining
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function dequeueMultiple(array $recordUids): IndexerInterface
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        $this->queueItemRepository
            ->deleteByTableAndRecordUIDs(
                $this->getTable(),
                $recordUids,
                (int) $this->indexingService->getUid(),
            );

        return $this;
    }

    /**
     * Removes all records of this indexer's type from the indexing queue.
     *
     * This method deletes all queue items associated with the current
     * indexing service and table, effectively clearing the queue for
     * this specific indexer configuration.
     *
     * @return IndexerInterface The current indexer instance for method chaining
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function dequeueAll(): IndexerInterface
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        $this->queueItemRepository
            ->deleteByIndexingService($this->indexingService);

        return $this;
    }

    /**
     * Adds a single record to the indexing queue.
     *
     * This method creates a queue item for a specific record, marking it
     * for indexing in the next indexing run.
     *
     * A record that is already in the queue counts as queued, so the result
     * is zero only for a record that is not eligible for this indexer.
     *
     * @param int $recordUid The unique identifier of the record to add to the queue
     *
     * @return int 1 if the record is in the queue, 0 if it is not eligible for indexing
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function enqueueOne(int $recordUid): int
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        $queueItemRecord = $this->initQueueItemRecord($recordUid);

        if ($queueItemRecord === false) {
            return 0;
        }

        $this->queueItemRepository
            ->insert($queueItemRecord);

        return 1;
    }

    /**
     * Adds records to the indexing queue whose documents have to leave the index.
     *
     * Only records that the queue worker cannot read are queued, which are the deleted,
     * hidden and expired ones, and the worker removes their documents. A record that can be
     * read is left out, because the worker would index it again. A record that is already
     * in the queue stays as it is.
     *
     * @param int[] $recordUids The UIDs of the records whose documents have to be removed
     *
     * @return int The number of queue items added
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function enqueueForRemoval(array $recordUids): int
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        $serviceUid = (int) $this->indexingService->getUid();

        $queueItemRecords = array_map(
            fn (int $recordUid): array => [
                'pid'         => 0,
                'table_name'  => $this->getTable(),
                'record_uid'  => $recordUid,
                'service_uid' => $serviceUid,
                'changed'     => time(),
                'priority'    => $this->getPriority(),
            ],
            $this->findUnreadableRecordUids($recordUids),
        );

        return $this->queueItemRepository
            ->bulkInsert($queueItemRecords);
    }

    /**
     * Returns those of the given records that the queue worker cannot read, which are the
     * records that are deleted, hidden or expired or that do not exist. The query uses the
     * restrictions of the worker.
     *
     * @param int[] $recordUids The UIDs of the records
     *
     * @return int[] The UIDs of the records that cannot be read
     *
     * @throws Exception If a database error occurs
     */
    private function findUnreadableRecordUids(array $recordUids): array
    {
        $readableUids = [];

        foreach (array_chunk($recordUids, Constants::IN_LIST_BLOCK_SIZE) as $block) {
            $queryBuilder = $this->connectionPool
                ->getQueryBuilderForTable($this->getTable());

            $rows = $queryBuilder
                ->select('uid')
                ->from($this->getTable())
                ->where(
                    $queryBuilder->expr()->in(
                        'uid',
                        $block,
                    ),
                )
                ->executeQuery()
                ->fetchFirstColumn();

            array_push($readableUids, ...array_map(intval(...), $rows));
        }

        return array_values(array_diff($recordUids, $readableUids));
    }

    /**
     * Adds those of the given records that this indexer accepts to the indexing queue.
     *
     * @param int[] $recordUids The UIDs of the records to add to the queue
     *
     * @return int[] The UIDs of the records that this indexer accepts and that are in the queue now
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function enqueueEligible(array $recordUids): array
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        // The lookup of a long list is made in blocks, so that no statement holds every UID.
        // An empty list has no block, so it queues nothing and does not mean every record
        $blocks = array_chunk(
            array_values(
                array_unique($recordUids),
            ),
            Constants::IN_LIST_BLOCK_SIZE,
        );

        // The selected page tree is read once for all blocks
        $this->pagesOfQueueRun = ($blocks !== []) ? $this->getPages() : null;

        $accepted = [];

        try {
            foreach ($blocks as $block) {
                $records = $this->initQueueItemRecords($block);

                $this->queueItemRepository->bulkInsert($records);

                foreach ($records as $record) {
                    $accepted[] = (int) $record['record_uid'];
                }
            }
        } finally {
            $this->pagesOfQueueRun       = null;
            $this->closedPagesOfQueueRun = null;
        }

        return $accepted;
    }

    /**
     * Adds all eligible records of this indexer's type to the indexing queue.
     *
     * This method creates queue items for all records that match the indexing
     * criteria defined by the current indexing service configuration.
     *
     * @return int The number of records successfully added to the queue
     *
     * @throws RuntimeException If no indexing service is set
     * @throws Exception        If a database error occurs
     */
    #[Override]
    public function enqueueAll(): int
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        return $this->queueItemRepository
            ->bulkInsert(
                $this->initQueueItemRecords(),
            );
    }

    /**
     * Returns the UIDs of records currently in scope for the current
     * indexing service, the same set enqueueAll() would queue, without
     * touching the queue.
     *
     * @param int $limit Maximum number of UIDs to return (applied as an SQL LIMIT
     *                   where supported), 0 for unbounded, i.e. the full in-scope
     *                   set enqueueAll() would queue. Pass a positive limit when
     *                   only a bounded preview is needed (e.g. the Attribute
     *                   Overview module's per-table representative record)
     *                   instead of materializing the full set.
     *
     * @return int[] The in-scope record UIDs
     *
     * @throws RuntimeException If no indexing service is set
     */
    #[Override]
    public function findRecordUidsInScope(int $limit = 0): array
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        $indexer                       = clone $this;
        $indexer->queueItemRecordLimit = $limit;

        $records = $indexer->initQueueItemRecords([]);

        // A subclass overriding initQueueItemRecords() may not know the
        // limit, so cap the result here as well.
        if ($limit > 0) {
            $records = array_slice(
                $records,
                0,
                $limit,
            );
        }

        return array_map(
            static fn (array $row): int => (int) $row['record_uid'],
            $records,
        );
    }

    /**
     * Prepares a single record for addition to the indexing queue.
     *
     * This method retrieves a record from the database and formats it for
     * insertion into the indexing queue. It applies page constraints and
     * additional indexer-specific constraints to ensure only eligible
     * records are queued.
     *
     * @param int $recordUid The unique identifier of the record to prepare
     *
     * @return array<array-key, int|string>|false The prepared record data or false if not found/eligible
     *
     * @throws Exception If a database error occurs
     */
    protected function initQueueItemRecord(int $recordUid): array|bool
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable($this->getTable());

        $constraints = array_merge(
            [],
            $this->getPagesQueryConstraint($queryBuilder),
            $this->getAdditionalQueryConstraints($queryBuilder),
        );

        $constraints[] = $queryBuilder->expr()->eq(
            'uid',
            $recordUid,
        );

        $record = $this
            ->fetchRecords($queryBuilder, $constraints)
            ->fetchAssociative();

        if ($record === false) {
            return false;
        }

        return $this->excludeClosedRecords([$record])[0] ?? false;
    }

    /**
     * Prepares multiple records for addition to the indexing queue.
     *
     * This method retrieves records from the database and formats them for
     * insertion into the indexing queue. It applies page constraints and
     * additional indexer-specific constraints to ensure only eligible
     * records are queued.
     *
     * If no record UIDs are provided, all eligible records (based on the
     * constraints) will be prepared for queuing.
     *
     * At most queueItemRecordLimit records are returned, 0 for unbounded. The
     * statement limits the rows. While closed records are left out, the limit counts
     * the open ones, so the ordered result is read in blocks of that size until enough
     * open records are found.
     *
     * @param int[] $recordUids Optional array of record UIDs to prepare
     *
     * @return array<array-key, array<string, int|string>> Array of prepared record data
     *
     * @throws Exception If a database error occurs
     */
    protected function initQueueItemRecords(array $recordUids = []): array
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable($this->getTable());

        // The pages of a queue run are known already. Their list stays out of the statement of
        // every block, and the rows are matched against it afterwards.
        $matchPagesAfterwards = ($recordUids !== [])
            && ($this->pagesOfQueueRun !== null)
            && ($this->pagesOfQueueRun !== []);

        $constraints = array_merge(
            [],
            $matchPagesAfterwards ? [] : $this->getPagesQueryConstraint($queryBuilder),
            $this->getAdditionalQueryConstraints($queryBuilder),
        );

        if ($recordUids !== []) {
            $constraints[] = $queryBuilder->expr()->in(
                'uid',
                $recordUids,
            );
        }

        // While closed records are left out, the limit counts the open ones
        if (
            ($this->queueItemRecordLimit > 0)
            && !$matchPagesAfterwards
            && $this->accessRestrictionPolicy()->isEnabled()
        ) {
            return $this->fetchOpenRecordsUpToLimit($recordUids);
        }

        $rows = $this
            ->fetchRecords(
                $queryBuilder,
                $constraints,
                $this->queueItemRecordLimit,
                $matchPagesAfterwards,
            )
            ->fetchAllAssociative();

        if (!$matchPagesAfterwards) {
            return $this->excludeClosedRecords($rows);
        }

        $pages   = array_flip($this->pagesOfQueueRun ?? []);
        $records = [];

        foreach ($rows as $row) {
            $pageUid = ($this->getTable() === PageIndexer::TABLE)
                ? (int) $row['record_uid']
                : (int) $row['page_uid'];

            unset($row['page_uid']);

            if (isset($pages[$pageUid])) {
                $records[] = $row;
            }
        }

        return $this->excludeClosedRecords($records);
    }

    /**
     * Reads the ordered records in blocks of the limit until the limit of open records
     * is reached or the table has no more, so no statement returns more than the limit.
     *
     * @param int[] $recordUids Optional array of record UIDs to prepare
     *
     * @return array<int, array<string, int|string>> The open records, at most the limit
     *
     * @throws Exception                  If a database error occurs
     * @throws AccessRestrictionException If it cannot be decided which records are closed
     */
    private function fetchOpenRecordsUpToLimit(array $recordUids): array
    {
        $limit  = $this->queueItemRecordLimit;
        $open   = [];
        $offset = 0;

        do {
            $queryBuilder = $this->connectionPool
                ->getQueryBuilderForTable($this->getTable());

            $constraints = array_merge(
                [],
                $this->getPagesQueryConstraint($queryBuilder),
                $this->getAdditionalQueryConstraints($queryBuilder),
            );

            if ($recordUids !== []) {
                $constraints[] = $queryBuilder->expr()->in('uid', $recordUids);
            }

            $rows = $this
                ->fetchRecords(
                    $queryBuilder,
                    $constraints,
                    $limit,
                    offset: $offset,
                )
                ->fetchAllAssociative();

            array_push($open, ...$this->excludeClosedRecords($rows));

            $offset += $limit;
        } while (
            (count($open) < $limit)
            && (count($rows) === $limit)
        );

        return array_slice($open, 0, $limit);
    }

    /**
     * Leaves out the records that are closed to anonymous visitors. The closed pages are
     * read once per queue run.
     *
     * @param array<int, array<string, int|string>> $records The records found for the queue
     *
     * @return array<int, array<string, int|string>> The open records
     *
     * @throws AccessRestrictionException If it cannot be decided which records are closed
     */
    private function excludeClosedRecords(array $records): array
    {
        if ($records === []) {
            return [];
        }

        $policy      = $this->accessRestrictionPolicy();
        $closedPages = $this->closedPagesOfQueueRun ?? $policy->findClosedPageUids();

        if ($this->pagesOfQueueRun !== null) {
            $this->closedPagesOfQueueRun = $closedPages;
        }

        $closed = array_flip(
            $policy->findClosedRecordUids(
                $this->getTable(),
                array_map(
                    static fn (array $row): int => (int) $row['record_uid'],
                    $records,
                ),
                $closedPages,
            ),
        );

        return array_values(
            array_filter(
                $records,
                static fn (array $row): bool => !isset($closed[(int) $row['record_uid']]),
            ),
        );
    }

    /**
     * Returns the policy that decides which records are closed to anonymous visitors.
     *
     * An indexer that was built without it, for example by a subclass of another
     * package, asks the container, so that no indexer queues closed records.
     *
     * @return AccessRestrictionPolicyInterface The policy
     */
    private function accessRestrictionPolicy(): AccessRestrictionPolicyInterface
    {
        return $this->accessRestrictionPolicy
            ?? GeneralUtility::makeInstance(AccessRestrictionPolicyInterface::class);
    }

    /**
     * Executes a database query to fetch records for indexing.
     *
     * This method prepares and executes a database query to retrieve records
     * that match the given constraints. It sets up the query with the appropriate
     * restrictions, selects the necessary fields, and formats the results for
     * use in the indexing queue.
     *
     * The method adds several literal fields to the query:
     *
     * - table_name: The name of the table being queried
     * - service_uid: The UID of the current indexing service
     * - changed: The timestamp when the record was last changed
     * - priority: The indexing priority for the record
     *
     * When a positive $limit is given, the result is additionally ordered by
     * the table's tstamp column descending (uid descending as a deterministic
     * tie-break, matching the same tie-break
     * AttributeOverviewModuleController::mostRecentlyChanged() uses), applied
     * BEFORE the SQL LIMIT. Without an ORDER BY, row order under LIMIT is
     * unspecified, so a capped result could silently omit the table's actual
     * most-recently-changed record whenever the table has more in-scope rows
     * than the limit. The unbounded case (no limit, used by enqueueAll() and
     * enqueueEligible() for the real indexing pipeline) intentionally keeps
     * no ORDER BY, this would only add cost with no behavioral benefit since
     * every in-scope row is fetched anyway.
     *
     * @param QueryBuilder $queryBuilder The query builder to use for the query
     * @param string[]     $constraints  An array of SQL constraint expressions
     * @param int          $limit        Maximum number of rows to fetch (via SQL LIMIT), 0 for unbounded
     * @param bool         $withPageUid  Whether the page of the record is selected as page_uid as well
     * @param int          $offset       Number of ordered rows to skip, used with a positive limit
     *
     * @return Result The database query result object
     */
    private function fetchRecords(
        QueryBuilder $queryBuilder,
        array $constraints,
        int $limit = 0,
        bool $withPageUid = false,
        int $offset = 0,
    ): Result {
        // Set up the query restrictions
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DefaultRestrictionContainer::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class));

        // Get the field statement for determining when a record was last changed
        $changedFieldStatement = $this->getChangedFieldStatement();

        $changedFieldStatement ??= 0;

        // Get the current indexing service UID
        $serviceUid = $this->indexingService?->getUid() ?? 0;

        // Prepare the literal fields to select
        $selectLiterals = [
            "'" . $this->getTable() . "' as table_name",
            "'" . $serviceUid . "' AS service_uid",
            $changedFieldStatement . ' AS changed',
            "'" . $this->getPriority() . "' AS priority",
        ];

        if ($withPageUid) {
            $selectLiterals[] = ($this->getTable() === PageIndexer::TABLE) ? 'uid AS page_uid' : 'pid AS page_uid';
        }

        // Build the query
        $queryBuilder
            ->select('uid AS record_uid')
            ->addSelectLiteral(...$selectLiterals)
            ->from($this->getTable())
            ->where(...$constraints);

        if ($limit > 0) {
            // Defensive fallback: every currently-registered indexer's table
            // defines ctrl.tstamp, so a table without one only occurs with a
            // future indexer. Covered by
            // AbstractIndexerFindRecordUidsInScopeTstampFallbackFunctionalTest,
            // which removes ctrl.tstamp from a real table's TCA at runtime and
            // asserts the ORDER BY falls back to 'uid'.
            $tstampField = $GLOBALS['TCA'][$this->getTable()]['ctrl']['tstamp'] ?? 'uid';

            $queryBuilder
                ->orderBy($tstampField, 'DESC')
                ->addOrderBy('uid', 'DESC');

            $queryBuilder
                ->setFirstResult($offset)
                ->setMaxResults($limit);
        }

        return $queryBuilder->executeQuery();
    }

    /**
     * Returns the indexing priority for records processed by this indexer.
     *
     * The priority determines the order in which records are processed during
     * indexing. Higher priority records are processed first.
     *
     * @return int The indexing priority (0 = normal priority)
     */
    protected function getPriority(): int
    {
        // TODO Currently not used
        return 0;
    }

    /**
     * Returns the query constraints for filtering records by page.
     *
     * This method creates SQL constraints to limit the records to those
     * that belong to the pages configured in the indexing service. For
     * page records themselves, it filters by UID; for other records,
     * it filters by PID (parent ID).
     *
     * @param QueryBuilder $queryBuilder The query builder to use for creating expressions
     *
     * @return string[] Array of SQL constraint expressions
     */
    protected function getPagesQueryConstraint(QueryBuilder $queryBuilder): array
    {
        $pageUIDs    = $this->getPages();
        $constraints = [];

        if ($pageUIDs !== []) {
            $constraints[] = $queryBuilder->expr()->in(
                ($this->getTable() === PageIndexer::TABLE) ? 'uid' : 'pid',
                $pageUIDs,
            );
        }

        return $constraints;
    }

    /**
     * Returns additional query constraints specific to this indexer.
     *
     * This method can be overridden by concrete indexer implementations
     * to add custom filtering logic. The default implementation returns
     * an empty array (no additional constraints).
     *
     * @param QueryBuilder $queryBuilder The query builder to use for creating expressions
     *
     * @return string[] Array of SQL constraint expressions
     */
    protected function getAdditionalQueryConstraints(QueryBuilder $queryBuilder): array
    {
        return [];
    }

    /**
     * Returns all page UIDs that should be considered for indexing.
     *
     * This method combines individually selected pages and recursively selected
     * page trees from the indexing service configuration. For recursive selections,
     * it retrieves all subpages up to a depth of MAX_PAGE_TREE_DEPTH levels.
     *
     * The method respects the excludeHiddenPages setting when retrieving
     * pages recursively.
     *
     * @return int[] Array of page UIDs to include in indexing
     */
    private function getPages(): array
    {
        if ($this->pagesOfQueueRun !== null) {
            return $this->pagesOfQueueRun;
        }

        // Get individually selected pages
        $pagesSingle = GeneralUtility::intExplode(
            ',',
            $this->indexingService?->getPagesSingle() ?? '',
            true,
        );

        // Get recursively selected page trees
        $pagesRecursive = GeneralUtility::intExplode(
            ',',
            $this->indexingService?->getPagesRecursive() ?? '',
            true,
        );

        // Recursively determine all associated pages and subpages
        $pageIds   = [[]];
        $pageIds[] = $pagesSingle;
        $pageIds[] = $this->pageRepository
            ->getPageIdsRecursive(
                $pagesRecursive,
                Constants::MAX_PAGE_TREE_DEPTH,
                // Include the parent pages
                true,
                // Whether to exclude hidden pages
                $this->excludeHiddenPages,
            );

        // Merge all page IDs and filter out empty values
        return array_filter(
            array_merge(...$pageIds),
            static fn (int $pageId): bool => $pageId !== 0,
        );
    }

    /**
     * Returns the SQL expression to determine when a record was last changed.
     *
     * This method creates an SQL expression that determines the most recent
     * timestamp between a record's creation/start time and its last modification
     * time. This is used to track when records need to be re-indexed.
     *
     * If the table has a starttime column, the method returns a GREATEST()
     * expression comparing starttime and tstamp. Otherwise, it returns just
     * the tstamp column.
     *
     * @return string|null SQL expression for the changed timestamp, or null if not available
     */
    protected function getChangedFieldStatement(): ?string
    {
        // Check if the table has a starttime column
        if (
            isset($GLOBALS['TCA'][$this->getTable()]['ctrl']['enablecolumns']['starttime'])
            && ($GLOBALS['TCA'][$this->getTable()]['ctrl']['enablecolumns']['starttime'] !== '')
        ) {
            // Return the greater of starttime and tstamp
            return 'GREATEST(' . $GLOBALS['TCA'][$this->getTable()]['ctrl']['enablecolumns']['starttime']
                . ', ' . $GLOBALS['TCA'][$this->getTable()]['ctrl']['tstamp'] . ')';
        }

        // Return just the tstamp column
        return $GLOBALS['TCA'][$this->getTable()]['ctrl']['tstamp'];
    }
}
