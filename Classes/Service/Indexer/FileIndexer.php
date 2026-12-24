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
use Generator;
use MeineKrankenkasse\Typo3SearchAlgolia\Builder\DocumentBuilder;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\FileCollectionRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\FileRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\FileCollectionService;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\ShownFileFinder;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\TypoScriptService;
use MeineKrankenkasse\Typo3SearchAlgolia\Traits\FileEligibilityTrait;
use Override;
use RuntimeException;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Resource\Exception\ResourceDoesNotExistException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_filter;
use function array_keys;
use function array_slice;
use function array_unique;
use function array_values;
use function in_array;
use function uasort;

/**
 * Indexer for TYPO3 files and their metadata.
 *
 * This indexer is responsible for retrieving and processing files
 * from TYPO3 file collections, and those that content elements show, for indexing
 * in search engines. It handles:
 * - Filtering files by extension
 * - Checking if files are marked for indexing
 * - Processing file metadata
 * - Creating searchable documents from file records
 *
 * Files are important content assets in TYPO3 websites, including documents,
 * images, and other media that users may want to find through search.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
class FileIndexer extends AbstractIndexer
{
    use FileEligibilityTrait;

    /**
     * The database table name for file metadata.
     *
     * This constant defines the TYPO3 database table that stores file metadata.
     * It is used throughout the indexer to identify which table to query.
     */
    public const string TABLE = 'sys_file_metadata';

    /**
     * Constructor for the file indexer.
     *
     * Initializes the indexer with all required dependencies for database access,
     * site handling, page operations, search engine creation, queue management,
     * document building, file collection handling, file operations, and TypoScript access.
     *
     * @param ConnectionPool           $connectionPool           Database connection pool for executing queries
     * @param SiteFinder               $siteFinder               Service for finding and handling TYPO3 sites
     * @param PageRepository           $pageRepository           Repository for page-related operations
     * @param SearchEngineFactory      $searchEngineFactory      Factory for creating search engine instances
     * @param QueueItemRepository      $queueItemRepository      Repository for managing indexing queue items
     * @param DocumentBuilder          $documentBuilder          Builder for creating document objects
     * @param FileCollectionRepository $fileCollectionRepository Repository for file collection operations
     * @param FileRepository           $fileRepository           Repository for file operations
     * @param TypoScriptService        $typoScriptService        Service for TypoScript configuration access
     * @param FileCollectionService    $fileCollectionService    Service for file collection operations
     * @param ShownFileFinder|null     $shownFileFinder          Finds the files that content shows, none if omitted
     */
    public function __construct(
        ConnectionPool $connectionPool,
        SiteFinder $siteFinder,
        PageRepository $pageRepository,
        SearchEngineFactory $searchEngineFactory,
        QueueItemRepository $queueItemRepository,
        DocumentBuilder $documentBuilder,
        private readonly ResourceFactory $resourceFactory,
        private readonly FileCollectionRepository $fileCollectionRepository,
        private readonly FileRepository $fileRepository,
        private readonly TypoScriptService $typoScriptService,
        private readonly FileCollectionService $fileCollectionService,
        private readonly ?ShownFileFinder $shownFileFinder = null,
    ) {
        parent::__construct(
            $connectionPool,
            $siteFinder,
            $pageRepository,
            $searchEngineFactory,
            $queueItemRepository,
            $documentBuilder,
        );
    }

    /**
     * Returns the database table name that this indexer is responsible for.
     *
     * This method implements the abstract method from AbstractIndexer and
     * returns the sys_file_metadata table name, which is where TYPO3 stores
     * metadata for files.
     *
     * @return string The database table name (sys_file_metadata)
     */
    #[Override]
    public function getTable(): string
    {
        return self::TABLE;
    }

    /**
     * Returns the constraints used to query pages.
     *
     * This method overrides the parent implementation to return an empty array
     * because files belong to no page. The selected pages only limit the content
     * elements whose files are indexed.
     *
     * @param QueryBuilder $queryBuilder The query builder to use for creating expressions
     *
     * @return string[] An empty array as no page constraints are needed
     */
    #[Override]
    protected function getPagesQueryConstraint(QueryBuilder $queryBuilder): array
    {
        return [];
    }

    /**
     * Initializes a queue item record for indexing based on a given record UID.
     *
     * This method retrieves metadata associated with the specified record UID
     * and evaluates whether the corresponding file meets the criteria to be
     * enqueued for processing. The evaluation includes checks on file indexing
     * status, extension allowances, metadata existence, the no-search flag, a
     * location outside of any recycler folder and belonging to specific file
     * collections or being shown in content.
     *
     * @param int        $recordUid  The UID of the metadata record to initialize
     * @param int[]|null $shownFiles The files shown in content, read when they are needed if omitted
     *
     * @return array<array-key, int|string>|false Returns an associative array with queue item details
     *                                            if the file can be enqueued, or false otherwise
     *
     * @throws AccessRestrictionException If it cannot be decided which content elements are public
     */
    #[Override]
    protected function initQueueItemRecord(int $recordUid, ?array $shownFiles = null): array|bool
    {
        $file = $this->resolveFile($recordUid);

        if (!$file instanceof File) {
            return false;
        }

        if (!$this->isEligible($file, $this->typoScriptService->getAllowedFileExtensions())) {
            return false;
        }

        $collectionIds = $this->getCollectionIds($this->indexingService);

        if (
            !$this->fileCollectionService->isInAnyCollection($file, $collectionIds)
            && !in_array((int) $file->getMetaData()->offsetGet('uid'), $shownFiles ?? $this->findShownFiles(), true)
        ) {
            return false;
        }

        return [
            'table_name'  => $this->getTable(),
            'record_uid'  => $file->getMetaData()->offsetGet('uid'),
            'service_uid' => $this->indexingService?->getUid() ?? 0,
            'changed'     => (int) $file->getMetaData()->offsetGet('tstamp'),
            'priority'    => $this->getPriority(),
        ];
    }

    /**
     * Returns the files that content shows on the pages of the indexing service.
     *
     * @return int[] The UIDs of the file metadata
     *
     * @throws AccessRestrictionException If it cannot be decided which content elements are public
     */
    private function findShownFiles(): array
    {
        if (!($this->indexingService instanceof IndexingService)) {
            return [];
        }

        return $this->shownFileFinder?->findMetadataUids($this->indexingService) ?? [];
    }

    /**
     * Returns those of the given files that no selected file collection of an indexing service
     * holds.
     *
     * @param int[]           $recordUids      The UIDs of the file metadata
     * @param IndexingService $indexingService The file indexing service
     *
     * @return int[] The UIDs of the file metadata, with those whose file does not exist any more
     */
    public function findUidsOutsideOfCollections(array $recordUids, IndexingService $indexingService): array
    {
        $collectionIds = $this->getCollectionIds($indexingService);

        return array_filter(
            $recordUids,
            function (int $recordUid) use ($collectionIds): bool {
                $file = $this->resolveFile($recordUid);

                return !($file instanceof File)
                    || !$this->fileCollectionService->isInAnyCollection($file, $collectionIds);
            },
        );
    }

    /**
     * Returns the selected file collections of an indexing service.
     *
     * @param IndexingService|null $indexingService The file indexing service
     *
     * @return int[] The UIDs of the file collections
     */
    private function getCollectionIds(?IndexingService $indexingService): array
    {
        return GeneralUtility::intExplode(
            ',',
            $indexingService?->getFileCollections() ?? '',
            true,
        );
    }

    /**
     * Tells whether a list of allowed file extensions is configured.
     *
     * Without that list the indexer rejects every file, which is a statement
     * about the configuration and not about a file.
     *
     * @return bool TRUE if at least one file extension is allowed
     */
    public function hasAllowedFileExtensions(): bool
    {
        return $this->typoScriptService->getAllowedFileExtensions() !== [];
    }

    /**
     * Resolves the file of a metadata record.
     *
     * @param int $recordUid The UID of the sys_file_metadata record
     *
     * @return File|null The file, or NULL if the record has no file, the file does not exist any more or the identifier does not resolve to a file
     */
    private function resolveFile(int $recordUid): ?File
    {
        $fileUid = $this->fileRepository->getFileUidByMetadataUid($recordUid);

        if ($fileUid === false) {
            return null;
        }

        try {
            $file = $this->resourceFactory
                ->retrieveFileOrFolderObject((string) $fileUid);
        } catch (ResourceDoesNotExistException) {
            return null;
        }

        return ($file instanceof File) ? $file : null;
    }

    /**
     * Adds those of the given file metadata records that this indexer accepts to
     * the indexing queue.
     *
     * Overrides the parent implementation, because initQueueItemRecords() collects all files
     * of the indexing service and cannot be narrowed to a list of records. Each record runs
     * through the checks of enqueueOne().
     * A record is accepted when it resolves to an eligible file, which includes a
     * workspace version or translation that resolves to the live metadata record of
     * an eligible file, so the answer holds the given UIDs and not the resolved ones.
     *
     * @param int[] $recordUids The UIDs of the sys_file_metadata records to add
     *
     * @return int[] The given UIDs that this indexer accepts and that are in the queue now
     *
     * @throws RuntimeException           If no indexing service is set
     * @throws AccessRestrictionException If it cannot be decided which content elements are public
     * @throws Exception                  If a database error occurs
     */
    #[Override]
    public function enqueueEligible(array $recordUids): array
    {
        if (!($this->indexingService instanceof IndexingService)) {
            throw new RuntimeException('Missing indexing service instance.');
        }

        // Each record is resolved through the same checks as enqueueOne()
        $acceptedUids     = [];
        $queueItemRecords = [];

        // The shown files are read once for the whole list
        $shownFiles = $this->findShownFiles();

        foreach (array_unique($recordUids) as $recordUid) {
            $queueItemRecord = $this->initQueueItemRecord($recordUid, $shownFiles);

            if ($queueItemRecord === false) {
                continue;
            }

            $acceptedUids[] = $recordUid;

            $queueItemRecords[(int) $queueItemRecord['record_uid']] = $queueItemRecord;
        }

        if ($queueItemRecords === []) {
            return [];
        }

        $this->dequeueMultiple(array_keys($queueItemRecords));

        $this->queueItemRepository
            ->bulkInsert(array_values($queueItemRecords));

        return $acceptedUids;
    }

    /**
     * Prepares file records for addition to the indexing queue.
     *
     * This method overrides the parent implementation to handle the specific
     * requirements of file indexing. Instead of querying a database table directly,
     * it retrieves files from file collections and content elements, filters them by
     * extension and indexability, and prepares them for indexing.
     *
     * When queueItemRecordLimit is positive, the collected candidates are ordered by
     * the sys_file_metadata record's own tstamp descending (record_uid
     * descending as a deterministic tie-break, matching the same tie-break
     * AbstractIndexer::fetchRecords() and
     * AttributeOverviewModuleController::mostRecentlyChanged() use) BEFORE the
     * cap is applied, so a capped result reflects the actually
     * most-recently-changed eligible files rather than whatever order file
     * collection iteration happens to produce.
     *
     * This deliberately deviates from how AbstractIndexer::fetchRecords()
     * achieves the same guarantee: that method orders and caps entirely at
     * the SQL level (ORDER BY ... LIMIT), so the database itself discards
     * the excess rows and never materializes more than the limit in
     * PHP. This override has no equivalent SQL-level hook to delegate to,
     * because the files of a collection come from FAL's FileCollection/File
     * API (loadContents() plus iteration), which exposes no ordering or
     * capping primitive of its own, and the files shown in content are added
     * to them. Ordering therefore requires first materializing every eligible
     * candidate of all sources, then sorting that full in-memory set, then
     * slicing to the limit. For a very large set this is a real, accepted
     * cost of correctness, only paid with a positive limit. The unbounded
     * case (no limit, used by enqueueAll()) has to materialize every
     * eligible file regardless.
     *
     * @param int[] $recordUids Unused parameter, kept for compatibility with the parent method
     *
     * @return array<array-key, array<string, int|string>> Array of prepared file records
     *
     * @throws AccessRestrictionException If it cannot be decided which content is public
     */
    #[Override]
    protected function initQueueItemRecords(array $recordUids = []): array
    {
        $limit = $this->queueItemRecordLimit;

        $collectionIds = $this->getCollectionIds($this->indexingService);

        $serviceUid            = $this->indexingService?->getUid() ?? 0;
        $allowedFileExtensions = $this->typoScriptService->getAllowedFileExtensions();
        $items                 = [];
        $tstampsByRecordUid    = [];

        foreach ($this->collectFiles($collectionIds) as $file) {
            if (!$this->isEligible($file, $allowedFileExtensions)) {
                continue;
            }

            $metadataUid = $file->getMetaData()->offsetGet('uid');

            // See UNIQUE column key in ext_tables.sql => table_name, record_uid, service_uid
            $uniqueKey = $this->getTable() . '-' . $metadataUid . '-' . $serviceUid;

            // It's possible that a file appears multiple times in one or more collections. However,
            // the records are unique, so we don't need to add it again if it's already been queued.
            if (isset($items[$uniqueKey])) {
                continue;
            }

            $changed = (int) $file->getMetaData()->offsetGet('tstamp');

            $items[$uniqueKey] = [
                'table_name'  => $this->getTable(),
                'record_uid'  => $metadataUid,
                'service_uid' => $serviceUid,
                'changed'     => $changed,
                'priority'    => $this->getPriority(),
            ];

            // Only needed when capping (see this method's docblock), the
            // metadata is already loaded at this point via the offsetGet('uid')
            // call above, so reading its tstamp here adds no extra query.
            if ($limit > 0) {
                $tstampsByRecordUid[$metadataUid] = $changed;
            }
        }

        if ($limit > 0) {
            uasort(
                $items,
                static function (array $itemA, array $itemB) use ($tstampsByRecordUid): int {
                    $tstampComparison = $tstampsByRecordUid[$itemB['record_uid']] <=> $tstampsByRecordUid[$itemA['record_uid']];

                    return $tstampComparison !== 0
                        ? $tstampComparison
                        : ($itemB['record_uid'] <=> $itemA['record_uid']);
                },
            );

            $items = array_slice(
                $items,
                0,
                $limit,
                true,
            );
        }

        return array_values($items);
    }

    /**
     * Yields the files of the given file collections and then the files shown in content. A
     * file can occur more than once.
     *
     * @param int[] $collectionIds The file collections
     *
     * @return Generator<int, File> The files
     *
     * @throws AccessRestrictionException If it cannot be decided which content is public
     */
    private function collectFiles(array $collectionIds): Generator
    {
        // The repository answers an empty selection with every collection, which would index
        // more than the shown files
        $collections = (($collectionIds === []) && ($this->indexingService?->isIncludeShownFiles() === true))
            ? []
            : $this->fileCollectionRepository->findAllByCollectionUids($collectionIds);

        foreach ($collections as $collection) {
            // Load content of the collection
            $collection->loadContents();

            /** @var File $file */
            foreach ($collection as $file) {
                yield $file;
            }
        }

        foreach ($this->findShownFiles() as $metadataUid) {
            $file = $this->resolveFile($metadataUid);

            if ($file instanceof File) {
                yield $file;
            }
        }
    }
}
