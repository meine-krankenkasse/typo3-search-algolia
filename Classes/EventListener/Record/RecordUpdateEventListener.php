<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\EventListener\Record;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\PageAccessCascadeInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandlerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordUpdateEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepositoryInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\RecordRepositoryInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\ContentIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Utility\PublicationWindow;
use Psr\Log\LoggerInterface;

use function array_diff;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_values;
use function is_string;

/**
 * Event listener for handling record creation and update operations in the search indexing system.
 *
 * This listener responds to DataHandlerRecordUpdateEvent events that are dispatched
 * when records are created or modified in the TYPO3 backend or through the DataHandler API.
 * It ensures that the search index is updated to reflect the changes to the record.
 *
 * The listener performs the following tasks:
 * - Determines the root page ID for the updated record to establish the correct indexing context
 * - Checks if the record is enabled (not hidden, deleted, excluded from the search, outside
 *   of its publication window or below a hidden page that extends its state to its
 *   subpages) to decide whether to index it
 * - Updates an enabled record in the indexing queue to ensure it will be re-indexed, and
 *   removes a record that is not enabled from the queue and the index
 * - For content elements, also processes the page that contains the element
 *   to ensure that page's index entry is updated to reflect the changes to the content
 * - For pages, also processes the content elements on the page and, when the state they
 *   inherit changed, its subpages
 *   to ensure that the entire page tree is properly indexed
 * - Decides the translations and the content elements inside a record again when its
 *   frontend groups changed, because their access follows the record
 *
 * This listener is essential for maintaining the integrity of the search index
 * when content is created or modified in the TYPO3 system.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
class RecordUpdateEventListener
{
    /**
     * The current record update event being processed.
     *
     * This property stores the DataHandlerRecordUpdateEvent that triggered this listener.
     * It provides access to information about the created or modified record, including
     * the table name, record UID, and changed fields. This information is used to determine
     * what actions need to be taken to update the search index.
     */
    private DataHandlerRecordUpdateEvent $event;

    /**
     * Initializes the event listener with required dependencies.
     *
     * This constructor injects the services needed for handling record update operations:
     * - The RecordHandler service provides methods for working with database records
     *   in the context of search indexing, including determining root page IDs,
     *   updating records in the queue and index, and processing related records.
     * - The RecordRepository service provides methods for retrieving information
     *   about database records, particularly for finding the parent page ID of
     *   content elements that are being modified.
     * - The PageRepository service provides methods for retrieving page information
     *   and navigating page hierarchies, which is necessary for updating the entire
     *   page tree when a page is modified.
     *
     * @param RecordHandlerInterface                $recordHandler           The record handler service for database operations
     * @param RecordRepositoryInterface             $recordRepository        The repository for accessing generic database records
     * @param PageRepositoryInterface               $pageRepository          The repository for page-related operations
     * @param PageAccessCascadeInterface|null       $pageAccessCascade       Carries a changed page access over to the page tree, none if omitted
     * @param AccessRestrictionPolicyInterface|null $accessRestrictionPolicy Decides which records are closed to
     *                                                                       anonymous visitors, none if omitted
     * @param LoggerInterface|null                  $logger                  Logger for failures that must not abort the editor's action
     */
    public function __construct(
        private readonly RecordHandlerInterface $recordHandler,
        private readonly RecordRepositoryInterface $recordRepository,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly ?PageAccessCascadeInterface $pageAccessCascade = null,
        private readonly ?AccessRestrictionPolicyInterface $accessRestrictionPolicy = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Processes the record update event and updates the search index accordingly.
     *
     * This method is automatically called by the event dispatcher when a DataHandlerRecordUpdateEvent
     * is dispatched. It performs the following tasks:
     *
     * 1. Stores the event for later reference
     * 2. Determines the root page ID for the updated record to establish the correct indexing context
     * 3. Checks if the record is enabled (not hidden, deleted, excluded from the search,
     *    outside of its publication window or below a hidden page that extends its state to
     *    its subpages) to decide whether to index it
     * 4. Updates an enabled record in the indexing queue to ensure it will be re-indexed with its
     *    new content, and removes a record that is not enabled from the queue and the index
     * 5. For content elements, also processes the page that contains the element
     *    to ensure that page's index entry is updated to reflect the changes to the content,
     *    and decides the other elements of the page again while a listener decides about
     *    content elements
     * 6. For pages, also processes the content elements on the page and, when the state that
     *    the page passes on to its subpages changed, the subpages, to ensure that the page tree
     *    is properly indexed
     * 7. For pages whose frontend group, extension to subpages or page type changed, and for
     *    saves that name no field, decides the whole tree again while closed records are
     *    excluded, which removes the documents that became closed and queues the ones that
     *    became open
     * 8. For default language records of a table with a frontend group field, pages and file
     *    metadata excepted, decides their translations again, because the access of a
     *    translation follows its default language record
     * 9. For saves of such a record that name the frontend group or no field, decides the
     *    content elements inside it again, as in a container or held by an inline relation,
     *    because their access follows the record
     *
     * The method handles different types of records differently:
     * - Regular records are simply updated in the queue and index
     * - Content elements trigger an update of their parent page's index entry
     * - Pages trigger an update of their content elements and, when the state that they pass
     *   on to their subpages changed, of their subpages
     *
     * @param DataHandlerRecordUpdateEvent $event The record update event containing information about the created or modified record
     *
     * @return void
     */
    public function __invoke(DataHandlerRecordUpdateEvent $event): void
    {
        $this->event = $event;

        $pageRecord = $this->pageRepository
            ->getPageRecord(
                $this->event->getTable(),
                $this->event->getRecordUid(),
            );

        // Determine the root page ID for the event record
        $rootPageId = $this->recordHandler
            ->getRecordRootPageId(
                $pageRecord,
                $this->event->getTable(),
                $this->event->getRecordUid(),
            );

        // Nothing below a hidden page that extends its state can be reached in the frontend
        $isBelowHidingPage = $this->isBelowHidingPage($pageRecord);

        $isRecordEnabled = !$isBelowHidingPage
            && $this->isRecordEnabled(
                $pageRecord,
                $this->event->getTable(),
            );

        // Update record at queue and index. A record that was just created has no document, and
        // a save of fields that cannot change an indexer's verdict leaves the documents of the
        // indexes that reject the record as they are, so neither costs a removal request.
        $this->processRecordUpdate(
            $rootPageId,
            [$this->event->getRecordUid()],
            $isRecordEnabled,
            !$this->event->isNew() && $this->canChangeAcceptance(),
        );

        // The access to a translation follows its default record, which no save of the
        // translation announces
        $translationUids = $this->decideTranslations($rootPageId, $isBelowHidingPage);

        // The content inside a container or a record that holds it is closed or open together
        // with it, which no save of the content announces
        $this->decideContainedContent($rootPageId, $isBelowHidingPage, $translationUids);

        // Update the page if required
        if ($this->isContentElementUpdate()) {
            // Only a page indexing service that includes the content elements queues the page again
            $pageId = $this->recordRepository
                ->findPid(
                    ContentIndexer::TABLE,
                    $this->event->getRecordUid(),
                );

            // Process page update
            if ($pageId !== false) {
                $this->recordHandler
                    ->processPageOfContentElement($rootPageId, $pageId);

                $this->decideOtherContentOfPage($rootPageId, $pageId, $isBelowHidingPage);
            }
        }

        // Handle the update of the page and its content elements
        if ($this->isPageUpdate()) {
            // Update all content elements of the page
            $this->recordHandler
                ->processContentElementsOfPage(
                    $this->event->getRecordUid(),
                    !$isRecordEnabled,
                );

            $subtreeEnabled = $this->decideSubtree(
                $this->event->getTable(),
                $this->event->getRecordUid(),
                $this->event->getFields(),
            );

            if ($subtreeEnabled !== null) {
                $subtreeEnabled = $subtreeEnabled && !$isBelowHidingPage;

                // A page that is hidden and extends that state, or lies below one, hides its
                // subpages, so the walk includes the subpages that are hidden themselves and
                // removes everything below
                $subPageIds = $this->pageRepository
                    ->getPageIdsRecursive(
                        [
                            $this->event->getRecordUid(),
                        ],
                        Constants::MAX_PAGE_TREE_DEPTH,
                        false,
                        $subtreeEnabled,
                    );

                if ($subPageIds !== []) {
                    $this->processRecordUpdate(
                        $rootPageId,
                        $subPageIds,
                        $subtreeEnabled,
                        false,
                    );

                    // The content elements of all subpages in one call. An element of a page
                    // that is not accepted any more is left out by the indexer
                    $this->recordHandler
                        ->processContentElementsOfPage(
                            $this->event->getRecordUid(),
                            !$subtreeEnabled,
                            $this->recordRepository->findUidsByPids('tt_content', $subPageIds),
                        );
                }
            }

            if (
                ($this->accessRestrictionPolicy?->isEnabled() === true)
                && $this->changesPageAccess()
            ) {
                $this->pageAccessCascade?->apply(
                    $this->event->getRecordUid(),
                    $rootPageId,
                );
            }
        }
    }

    /**
     * Decides the translations of a saved record, which are closed or open together with
     * it, whether the saved record is enabled or not.
     *
     * @param int  $rootPageId        The root page of the saved record
     * @param bool $isBelowHidingPage Whether a hidden page above the record hides it, so that
     *                                the translations are removed and not queued
     *
     * @return int[] The translations of the saved record, empty if none were decided
     */
    private function decideTranslations(
        int $rootPageId,
        bool $isBelowHidingPage,
    ): array {
        $tableName = $this->event->getTable();

        if (
            !($this->accessRestrictionPolicy instanceof AccessRestrictionPolicyInterface)
            || !$this->accessRestrictionPolicy->isEnabled()
            || ($this->findGroupColumn($tableName) === null)
        ) {
            return [];
        }

        $translationUids = $this->recordRepository
            ->findTranslationUids($tableName, [$this->event->getRecordUid()]);

        if ($translationUids === []) {
            return [];
        }

        $this->removeOrQueue($rootPageId, $tableName, $translationUids, $isBelowHidingPage);

        return $translationUids;
    }

    /**
     * Returns the frontend group column that decides the access to the records of a table.
     *
     * @param string $tableName The table of the records
     *
     * @return string|null The column, none for pages, file metadata and a table without one
     */
    private function findGroupColumn(string $tableName): ?string
    {
        if (
            ($tableName === 'pages')
            || ($tableName === 'sys_file_metadata')
        ) {
            return null;
        }

        $groupColumn = $GLOBALS['TCA'][$tableName]['ctrl']['enablecolumns']['fe_group'] ?? null;

        return is_string($groupColumn) ? $groupColumn : null;
    }

    /**
     * Removes records that a hidden page above them hides, and queues the others again.
     *
     * @param int    $rootPageId        The root page of the records
     * @param string $tableName         The table of the records
     * @param int[]  $recordUids        The records to decide
     * @param bool   $isBelowHidingPage Whether a hidden page above the records hides them
     *
     * @return void
     */
    private function removeOrQueue(
        int $rootPageId,
        string $tableName,
        array $recordUids,
        bool $isBelowHidingPage,
    ): void {
        if ($isBelowHidingPage) {
            $this->recordHandler
                ->removeRecords(
                    $rootPageId,
                    $tableName,
                    $recordUids,
                );

            return;
        }

        $this->recordHandler
            ->updateRecordsInQueue(
                $rootPageId,
                $tableName,
                $recordUids,
                false,
            );
    }

    /**
     * Decides the content elements inside a saved record, which are closed or open together
     * with it.
     *
     * That is the content of a container and the content that a record holds by an inline
     * relation, as a news record does. The elements are decided when the save names the
     * frontend groups or no field at all, as the publish of a workspace change does.
     *
     * @param int   $rootPageId        The root page of the saved record
     * @param bool  $isBelowHidingPage Whether a hidden page above the record hides it, so that
     *                                 the content is removed and not queued
     * @param int[] $translationUids   The translations of the saved record, whose content is decided as well
     *
     * @return void
     */
    private function decideContainedContent(
        int $rootPageId,
        bool $isBelowHidingPage,
        array $translationUids,
    ): void {
        $tableName   = $this->event->getTable();
        $fields      = $this->event->getFields();
        $groupColumn = $this->findGroupColumn($tableName);

        if (
            !($this->accessRestrictionPolicy instanceof AccessRestrictionPolicyInterface)
            || !$this->accessRestrictionPolicy->isEnabled()
            || ($groupColumn === null)
            || (
                ($fields !== [])
                && !array_key_exists($groupColumn, $fields)
            )
        ) {
            return;
        }

        try {
            $containedUids = $this->accessRestrictionPolicy
                ->findContainedContentUids(
                    $tableName,
                    [$this->event->getRecordUid(), ...$translationUids],
                );
        } catch (AccessRestrictionException $exception) {
            // The save goes on without deciding the content, as the other consumers of the policy do
            $this->logger?->error(
                'The content inside the record was not decided, because it could not be determined',
                [
                    'tableName' => $tableName,
                    'recordUid' => $this->event->getRecordUid(),
                    'exception' => $exception,
                ],
            );

            return;
        }

        if ($containedUids === []) {
            return;
        }

        $this->removeOrQueue($rootPageId, ContentIndexer::TABLE, $containedUids, $isBelowHidingPage);
    }

    /**
     * Decides the other content elements of the page of a saved content element while a
     * listener decides about content elements, because its answer can depend on the saved one.
     *
     * @param int  $rootPageId        The root page of the saved content element
     * @param int  $pageId            The page of the saved content element
     * @param bool $isBelowHidingPage Whether a hidden page above the page hides it, in which case no
     *                                element of the page is in the index
     *
     * @return void
     */
    private function decideOtherContentOfPage(
        int $rootPageId,
        int $pageId,
        bool $isBelowHidingPage,
    ): void {
        if (
            $isBelowHidingPage
            || ($this->accessRestrictionPolicy?->hasContentElementListener() !== true)
        ) {
            return;
        }

        $this->recordHandler
            ->updateRecordsInQueue(
                $rootPageId,
                ContentIndexer::TABLE,
                array_values(
                    array_diff(
                        $this->recordRepository->findUidsByPids(ContentIndexer::TABLE, [$pageId]),
                        [$this->event->getRecordUid()],
                    ),
                ),
                false,
            );
    }

    /**
     * Tells whether the save of a page can change who may open its tree. That is the case
     * when it names a field of the access, or when it names no field, as the publish of a
     * workspace change does.
     *
     * @return bool TRUE if the tree of the page is decided again
     */
    private function changesPageAccess(): bool
    {
        $fields = $this->event->getFields();

        return ($fields === [])
            || array_key_exists('fe_group', $fields)
            || array_key_exists('extendToSubpages', $fields)
            || array_key_exists('doktype', $fields);
    }

    /**
     * Decides whether the subpages of a saved page are decided with it, and in which direction.
     *
     * The state that a page hides its subpages is the one of a page that is hidden, or not yet
     * or no longer published, and has Extend to subpages enabled. Only such a page takes its
     * subpages with it, and a page that is hidden or outside of its window without that leaves
     * them alone. The subtree is decided when one of the fields hidden, starttime, endtime or
     * extendToSubpages is part of the save, because the state changed. It is also decided for a
     * save that names no field at all, as the publish of a workspace change does, because a
     * page that is shown again does not say so. Such a save is decided for a page that extends
     * its state or is hidden, so that the publish which switched the extension off on a page
     * that stays hidden queues the subpages again.
     *
     * @param string                    $tableName     The name of the database table containing the record
     * @param int                       $recordUid     The unique identifier of the record
     * @param array<string, int|string> $updatedFields The fields that were updated, with their new values
     *
     * @return bool|null NULL if the subpages are not decided, TRUE if they are enabled, FALSE if the page hides them
     */
    private function decideSubtree(
        string $tableName,
        int $recordUid,
        array $updatedFields = [],
    ): ?bool {
        $record = $this->pageRepository
            ->getPageRecord(
                $tableName,
                $recordUid,
                'hidden, starttime, endtime, extendToSubpages',
                false,
            );

        if ($record === []) {
            return null;
        }

        // A page that has not started or has ended hides its subpages like a hidden one
        $hidden  = PublicationWindow::isHiddenOrOutside($record);
        $extends = ((int) ($record['extendToSubpages'] ?? 0)) === 1;

        $fieldsNamed = isset($updatedFields['hidden'])
            || isset($updatedFields['starttime'])
            || isset($updatedFields['endtime'])
            || isset($updatedFields['extendToSubpages']);

        // A save that names no field is the publish of a workspace change. It is decided for a
        // page that hides or has hidden its subpages, which also covers the publish that
        // switched the extension off on a page that stays hidden
        if (
            !$fieldsNamed
            && (
                ($updatedFields !== [])
                || (!$extends && !$hidden)
            )
        ) {
            return null;
        }

        // A save that leaves the extension untouched on a page that does not extend decides no subpages
        if (
            !$extends
            && ($updatedFields !== [])
            && !isset($updatedFields['extendToSubpages'])
        ) {
            return null;
        }

        return !$hidden || !$extends;
    }

    /**
     * Tells whether the save can change whether an indexer accepts the saved record.
     *
     * A save that names no field, such as an undelete or the publish of a workspace change,
     * can. Otherwise only the fields that decide the acceptance count: the columns that
     * enable, hide, time or delete a record, its parent, its language and its translation
     * parent, the search flag, the page type, the content element type and the categories of
     * a file.
     *
     * @return bool TRUE if the documents of the indexes that reject the record may have to go
     */
    private function canChangeAcceptance(): bool
    {
        $fields = $this->event->getFields();

        if ($fields === []) {
            return true;
        }

        $ctrl = $GLOBALS['TCA'][$this->event->getTable()]['ctrl'] ?? [];

        $decisiveFields = array_filter(
            [
                'pid',
                'no_search',
                'doktype',
                'CType',
                'categories',
                $ctrl['delete'] ?? null,
                $ctrl['languageField'] ?? null,
                $ctrl['transOrigPointerField'] ?? null,
                $ctrl['enablecolumns']['disabled'] ?? null,
                $ctrl['enablecolumns']['starttime'] ?? null,
                $ctrl['enablecolumns']['endtime'] ?? null,
                $ctrl['enablecolumns']['fe_group'] ?? null,
            ],
            is_string(...),
        );

        return array_intersect_key($fields, array_flip($decisiveFields)) !== [];
    }

    /**
     * Updates records of the saved table in the indexing queue and the search engine index.
     *
     * 1. If the records are enabled (not hidden, deleted, excluded from the search, outside
     *    of its publication window or below a hidden page that extends its state):
     *    - Removes them from the indexing queue and adds those that are open to anonymous
     *      visitors back for re-indexing with their updated content, see
     *      RecordHandlerInterface::updateRecordsInQueue(). That
     *      method also removes the documents from each search index in which no consulted
     *      indexer accepts a record, unless the caller asks for no removal.
     * 2. If the records are disabled:
     *    - Removes them from the indexing queue and their documents from the search index.
     *
     * The indexing services that are configured for the table and the root page of the
     * records are found by the record handler, so the records are updated in all relevant
     * search indices, even if several indexing services are configured for the same table.
     *
     * @param int   $rootPageId              The root page UID to establish the correct indexing context
     * @param int[] $recordUids              The unique identifiers of the records to update
     * @param bool  $isRecordEnabled         TRUE if the records are enabled and should be indexed, FALSE if they should be removed from the index
     * @param bool  $removeRejectedDocuments Whether the documents of enabled records that no indexer accepts are removed, FALSE for a record that was just created, for a save of fields that cannot change the verdict and for the subpages of a saved page
     *
     * @return void
     */
    private function processRecordUpdate(
        int $rootPageId,
        array $recordUids,
        bool $isRecordEnabled,
        bool $removeRejectedDocuments,
    ): void {
        if ($isRecordEnabled) {
            $this->recordHandler
                ->updateRecordsInQueue(
                    $rootPageId,
                    $this->event->getTable(),
                    $recordUids,
                    $removeRejectedDocuments,
                );

            return;
        }

        $this->recordHandler
            ->removeRecords(
                $rootPageId,
                $this->event->getTable(),
                $recordUids,
            );
    }

    /**
     * Determines if a record is enabled based on specific conditions.
     *
     * @param array<string, int|string|null> $record    The record data to evaluate.
     * @param string                         $tableName The name of the database table the record belongs to.
     *
     * @return bool True if the record is enabled, false otherwise.
     */
    private function isRecordEnabled(array $record, string $tableName): bool
    {
        return !(
            ($record === [])
            || (isset($GLOBALS['TCA'][$tableName]['ctrl']['enablecolumns']['disabled'])
                && ($record[$GLOBALS['TCA'][$tableName]['ctrl']['enablecolumns']['disabled']] !== 0))
            || (isset($GLOBALS['TCA'][$tableName]['ctrl']['delete'])
                && ($record[$GLOBALS['TCA'][$tableName]['ctrl']['delete']] !== 0))
            // Record is excluded from the search
            || ((($tableName === 'pages') || ($tableName === 'sys_file_metadata'))
                && ($record['no_search'] !== 0))
            // The indexer does not accept a page outside of its publication window
            || (($tableName === 'pages') && PublicationWindow::isOutside($record))
        );
    }

    /**
     * Tells whether the saved record lies on a page that a hidden ancestor hides.
     *
     * Only pages and content elements are decided this way, because they are the records
     * that the frontend shows through the page tree.
     *
     * @param array<string, int|string|null> $record The saved record
     *
     * @return bool TRUE if an ancestor of the page of the record hides it
     */
    private function isBelowHidingPage(array $record): bool
    {
        $pageId = match ($this->event->getTable()) {
            'pages'      => $this->event->getRecordUid(),
            'tt_content' => (int) ($record['pid'] ?? 0),
            default      => 0,
        };

        return ($pageId > 0)
            && $this->pageRepository->hasHidingAncestor($pageId);
    }

    /**
     * Determines if the updated record is a content element.
     *
     * This helper method checks if the table name of the updated record is 'tt_content',
     * which indicates that the record is a content element. Content elements require
     * special handling when updated, as the page that contains the element needs to
     * be updated in the search index to reflect the changes to the content.
     *
     * This method is used in the __invoke method to determine whether additional
     * processing is needed for the page that contains the updated content element.
     *
     * @return bool TRUE if the updated record is a content element, FALSE otherwise
     */
    private function isContentElementUpdate(): bool
    {
        return $this->event->getTable() === 'tt_content';
    }

    /**
     * Determines if the updated record is a page.
     *
     * This helper method checks if the table name of the updated record is 'pages',
     * which indicates that the record is a page. Pages require special handling when
     * updated, as the content elements on the page and, in some cases, its subpages need
     * to be processed to ensure that the page tree is properly indexed.
     *
     * This method is used in the __invoke method to determine whether additional
     * processing is needed for content elements and subpages when a page is updated.
     * This is particularly important for maintaining the integrity of the search index
     * when page properties that affect visibility or access are changed.
     *
     * @return bool TRUE if the updated record is a page, FALSE otherwise
     */
    private function isPageUpdate(): bool
    {
        return $this->event->getTable() === 'pages';
    }
}
