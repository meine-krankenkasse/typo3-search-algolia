<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\DataHandling;

use Doctrine\DBAL\Exception;
use Generator;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\IndexerInterface;

/**
 * Interface for the core handler for database record operations in the search indexing process.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
interface RecordHandlerInterface
{
    /**
     * Creates a generator that yields indexing service and indexer instance pairs.
     *
     * @param int    $rootPageId The root page UID to filter indexing services by page tree
     * @param string $tableName  The name of the database table to find indexing services for
     *
     * @return Generator A generator yielding pairs of IndexingService => IndexerInterface
     */
    public function createIndexerGenerator(int $rootPageId, string $tableName): Generator;

    /**
     * Updates records of one table in the indexing queue in one pass, by removing and re-adding them.
     *
     * The indexing services are resolved once, every service accepts or rejects the records
     * of the list with one lookup per block of records, and the documents of the records that
     * no consulted service of a search index accepts are removed from that index in blocks.
     *
     * When none of the indexing services consulted for a record that write to one search index
     * accepts it any more, its document is also removed from that index, and other indexes are
     * decided separately. The consulted services are the ones of the site of the records and, for
     * files, every file indexing service. The document is kept when a service that was not
     * consulted writes to the same index. A failure while removing documents is logged when a
     * logger is available and does not throw. A record that was just created normally has no
     * document, so the caller passes FALSE for it and no removal is attempted. A record that
     * moved to another site is decided over the services of both sites, so that the document
     * is only kept when a service of one of them accepts the record or when a service of a third
     * site writes to the same index.
     *
     * Records that are closed are decided first. Their documents are removed from every
     * available index of their table, whatever the caller passes for $removeRejectedDocuments,
     * and they are not queued. When it cannot be decided for all records whether they are
     * closed, those already known to be closed and the content elements already found to be
     * visible to nobody are removed all the same, and nothing else in the queue or in the
     * index changes. A failure after that decision, while the open records are queued again,
     * leaves them out of the queue until they are saved again. That is a database failure or,
     * for files, a listener that fails for the content that shows them.
     *
     * @param int      $rootPageId              The root page UID to filter indexing services by page tree
     * @param string   $tableName               The name of the database table containing the records
     * @param int[]    $recordUids              The unique identifiers of the records to update in the queue
     * @param bool     $removeRejectedDocuments Whether to remove the documents of records that no indexer accepts
     * @param int|null $previousRootPageId      The root page UID of the former site of moved records
     * @param int[]    $unaffectedServiceUids   The indexing services that keep their queue entries and accept no record
     *
     * @return void
     *
     * @throws Exception                  If a database error occurs during the queue operations
     * @throws AccessRestrictionException If a listener fails for the content that shows the files
     */
    public function updateRecordsInQueue(
        int $rootPageId,
        string $tableName,
        array $recordUids,
        bool $removeRejectedDocuments = true,
        ?int $previousRootPageId = null,
        array $unaffectedServiceUids = [],
    ): void;

    /**
     * Updates a page in the indexing queue when one of its content elements changes.
     *
     * @param int $rootPageId The root page UID to filter indexing services by page tree
     * @param int $pageId     The unique identifier of the page containing the modified content element
     *
     * @return void
     *
     * @throws Exception If a database error occurs during the queue operations
     */
    public function processPageOfContentElement(int $rootPageId, int $pageId): void;

    /**
     * Manages the indexing status of all content elements on a specific page.
     *
     * @param int        $pageId                    The unique identifier of the page containing the content elements
     * @param bool       $removePageContentElements Whether to remove elements from queue and index (true) or queue those that are not closed (false)
     * @param int[]|null $contentElementUids        The UIDs of the content elements, or NULL to look them up on the page
     *
     * @return void
     *
     * @throws Exception If a database error occurs during the queue or index operations
     */
    public function processContentElementsOfPage(
        int $pageId,
        bool $removePageContentElements,
        ?array $contentElementUids = null,
    ): void;

    /**
     * Retrieves the root page ID for a given record.
     *
     * @param array<string, int|string|null> $pageRecord The record data used for determining the page ID
     * @param string                         $tableName  The name of the table that the record belongs to
     * @param int                            $recordUid  The unique identifier of the record
     *
     * @return int The resolved root page ID
     */
    public function getRecordRootPageId(array $pageRecord, string $tableName, int $recordUid): int;

    /**
     * Removes several records of one table from the indexing queue and from the
     * search index of every available indexing service of the page tree of the given root page.
     * An open removal stays in the queue.
     *
     * The indexing services are resolved once for all records.
     *
     * @param int    $rootPageId The root page UID to filter indexing services by page tree
     * @param string $tableName  The database table name of the records
     * @param int[]  $recordUids The unique identifiers of the records
     *
     * @return void
     */
    public function removeRecords(
        int $rootPageId,
        string $tableName,
        array $recordUids,
    ): void;

    /**
     * Resolves the indexing services of the page tree of the given root page together
     * with their indexers, as the targets of a later removal.
     *
     * @param int    $rootPageId The root page UID to filter indexing services by page tree
     * @param string $tableName  The database table name of the records
     *
     * @return array<int, array{IndexingService, IndexerInterface}> The indexing services with their indexers
     */
    public function resolveIndexerTargets(
        int $rootPageId,
        string $tableName,
    ): array;

    /**
     * Removes several records of one table from the indexing queue and from the search
     * index of the given targets. An open removal stays in the queue.
     *
     * @param array<int, array{IndexingService, IndexerInterface}> $targets    The indexing services with their indexers, see resolveIndexerTargets()
     * @param string                                               $tableName  The database table name of the records
     * @param int[]                                                $recordUids The unique identifiers of the records
     *
     * @return void
     */
    public function removeRecordsFromTargets(
        array $targets,
        string $tableName,
        array $recordUids,
    ): void;

    /**
     * Removes records that are closed, or that cannot be read,
     * from the index of every available indexing service of their table.
     *
     * @param string $tableName  The database table name of the records
     * @param int[]  $recordUids The unique identifiers of the records
     *
     * @return bool FALSE if the removal failed for an available indexing service
     */
    public function removeClosedRecords(
        string $tableName,
        array $recordUids,
    ): bool;

    /**
     * Removes the documents of records from the index of one indexing service. The queue
     * is left as it is.
     *
     * @param IndexingService $indexingService The indexing service whose index holds the documents
     * @param string          $tableName       The database table name of the records
     * @param int[]           $recordUids      The unique identifiers of the records
     *
     * @return bool FALSE if a document was not removed
     */
    public function removeDocuments(
        IndexingService $indexingService,
        string $tableName,
        array $recordUids,
    ): bool;
}
