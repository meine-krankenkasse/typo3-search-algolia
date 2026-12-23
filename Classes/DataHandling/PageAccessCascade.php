<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\DataHandling;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\RecordRepositoryInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Utility\PublicationWindow;
use Override;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_chunk;
use function array_diff;
use function array_keys;
use function array_values;

/**
 * Walks a page tree after the access to one of its pages changed or the tree moved.
 *
 * The walk follows every page type and language and crosses site roots, because the
 * access to a page is inherited across them. The site of each page is taken from the
 * walk, since rootlines can still be those of the former place when a hook runs.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final readonly class PageAccessCascade implements PageAccessCascadeInterface
{
    /**
     * The fields of a page that the walk reads.
     */
    private const array PAGE_FIELDS = [
        'uid',
        'pid',
        'is_siteroot',
        'hidden',
        'starttime',
        'endtime',
        'extendToSubpages',
    ];

    /**
     * Initializes the cascade.
     *
     * @param AccessRestrictionPolicyInterface $accessRestrictionPolicy Decides which records are closed
     * @param RecordHandlerInterface           $recordHandler           Removes and queues the records
     * @param RecordRepositoryInterface        $recordRepository        Finds the content elements of pages
     * @param ConnectionPool                   $connectionPool          The database connection pool
     * @param LoggerInterface|null             $logger                  Logger for failures that must not abort a save
     */
    public function __construct(
        private AccessRestrictionPolicyInterface $accessRestrictionPolicy,
        private RecordHandlerInterface $recordHandler,
        private RecordRepositoryInterface $recordRepository,
        private ConnectionPool $connectionPool,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Removes the closed pages and content elements of the tree from the indexes and
     * queues the open ones. Pages that lie below a hidden or expired page which extends
     * to its subpages are not queued. When the content elements cannot all be decided, those
     * that are certainly closed are removed and nothing is queued.
     *
     * @param int $pageUid    The page whose tree is decided
     * @param int $rootPageId The root page of the site the page belongs to
     *
     * @return void
     */
    #[Override]
    public function apply(
        int $pageUid,
        int $rootPageId,
    ): void {
        if (!$this->accessRestrictionPolicy->isEnabled()) {
            return;
        }

        $pages = $this->walkTree($pageUid, $rootPageId);

        if ($pages === []) {
            return;
        }

        $pageUids    = array_keys($pages);
        $contentUids = $this->recordRepository->findUidsByPids('tt_content', $pageUids);

        try {
            $closedPageUids = $this->accessRestrictionPolicy->findClosedPageUids();
            $closedPages    = $this->accessRestrictionPolicy
                ->findClosedRecordUids(
                    'pages',
                    $pageUids,
                    $closedPageUids,
                );
        } catch (AccessRestrictionException $exception) {
            $this->logUndecidedTree($pageUid, $exception);

            return;
        }

        $this->recordHandler->removeClosedRecords('pages', $closedPages);

        try {
            $closedContent = $this->accessRestrictionPolicy
                ->findClosedRecordUids(
                    'tt_content',
                    $contentUids,
                    $closedPageUids,
                );
        } catch (AccessRestrictionException $exception) {
            $this->logUndecidedTree($pageUid, $exception);

            // A failing listener must not keep content in the index that is known to be closed
            $this->recordHandler->removeClosedRecords('tt_content', $exception->getClosedRecordUids());

            return;
        }

        $this->recordHandler->removeClosedRecords('tt_content', $closedContent);

        /** @var array<int, int[]> $openPagesByRoot */
        $openPagesByRoot = [];

        foreach (array_diff($pageUids, $closedPages) as $uid) {
            [$pageRootId, $isBelowHiddenPage] = $pages[$uid];

            if (!$isBelowHiddenPage) {
                $openPagesByRoot[$pageRootId][] = $uid;
            }
        }

        foreach ($openPagesByRoot as $pageRootId => $openPageUids) {
            // Records an indexing service rejects for another reason keep their documents,
            // which are decided by the save that rejected them
            $this->recordHandler
                ->updateRecordsInQueue(
                    $pageRootId,
                    'pages',
                    $openPageUids,
                    false,
                );

            $openContentUids = array_values(
                array_diff(
                    $this->recordRepository->findUidsByPids('tt_content', $openPageUids),
                    $closedContent,
                ),
            );

            $this->recordHandler
                ->updateRecordsInQueue(
                    $pageRootId,
                    'tt_content',
                    $openContentUids,
                    false,
                );
        }
    }

    /**
     * Decides the tree of a moved page when the move closes or opens it.
     *
     * @param int      $pageUid     The moved page
     * @param int      $rootPageId  The root page of the site the page was moved to
     * @param int|null $previousPid The former parent of the page, none if it is unknown,
     *                              in which case only the moved page itself is checked
     *
     * @return void
     */
    #[Override]
    public function applyAfterMove(
        int $pageUid,
        int $rootPageId,
        ?int $previousPid,
    ): void {
        if (!$this->accessRestrictionPolicy->isEnabled()) {
            return;
        }

        try {
            $closedPageUids = $this->accessRestrictionPolicy->findClosedPageUids();
        } catch (AccessRestrictionException $exception) {
            $this->logger?->error(
                'A moved page tree was not decided, because the access to its records is unknown',
                [
                    'pageUid'   => $pageUid,
                    'exception' => $exception,
                ],
            );

            return;
        }

        if (
            isset($closedPageUids[$pageUid])
            || (($previousPid !== null) && isset($closedPageUids[$previousPid]))
        ) {
            $this->apply($pageUid, $rootPageId);
        }
    }

    /**
     * Logs that the records of a page tree could not all be decided.
     *
     * @param int                        $pageUid   The page whose tree was to be decided
     * @param AccessRestrictionException $exception The failure
     *
     * @return void
     */
    private function logUndecidedTree(
        int $pageUid,
        AccessRestrictionException $exception,
    ): void {
        $this->logger?->error(
            'A page tree was not decided, because the access to its records is unknown',
            [
                'pageUid'   => $pageUid,
                'exception' => $exception,
            ],
        );
    }

    /**
     * Reads the page, its translations and everything below it.
     *
     * @param int $pageUid    The page the walk starts at
     * @param int $rootPageId The root page of the site of that page
     *
     * @return array<int, array{int, bool}> For each page its root page and whether it lies below a
     *                                      hidden or expired page that extends to its subpages
     */
    private function walkTree(
        int $pageUid,
        int $rootPageId,
    ): array {
        $start = $this->findPages('uid', [$pageUid])[0] ?? null;

        if ($start === null) {
            return [];
        }

        $isBelowHiddenPage = $this->isBelowHiddenPage((int) $start['pid']);
        $pages             = [$pageUid => [$rootPageId, $isBelowHiddenPage]];

        foreach ($this->findPages('l10n_parent', [$pageUid]) as $translation) {
            $pages[(int) $translation['uid']] = [$rootPageId, $isBelowHiddenPage];
        }

        // The pages whose subpages are read next, with the state they pass on
        $level = [$pageUid => [$rootPageId, $isBelowHiddenPage || $this->hidesItsSubpages($start)]];

        while ($level !== []) {
            $nextLevel = [];

            foreach (array_chunk(array_keys($level), Constants::IN_LIST_BLOCK_SIZE) as $block) {
                foreach ($this->findPages('pid', $block) as $page) {
                    $uid = (int) $page['uid'];

                    // A ring in the page tree leads back to a page that is read already
                    if (isset($pages[$uid])) {
                        continue;
                    }

                    [$parentRootId, $isHiddenAbove] = $level[(int) $page['pid']];

                    $pageRootId  = ((int) $page['is_siteroot'] === 1) ? $uid : $parentRootId;
                    $pages[$uid] = [$pageRootId, $isHiddenAbove];

                    $nextLevel[$uid] = [$pageRootId, $isHiddenAbove || $this->hidesItsSubpages($page)];
                }
            }

            $level = $nextLevel;
        }

        return $pages;
    }

    /**
     * Tells whether the given page or one of its ancestors is hidden or expired and
     * extends to its subpages.
     *
     * @param int $pageUid The parent of the page the walk starts at
     *
     * @return bool TRUE if everything below the page is hidden
     */
    private function isBelowHiddenPage(int $pageUid): bool
    {
        $visited = [];

        while (
            ($pageUid > 0)
            && !isset($visited[$pageUid])
        ) {
            $visited[$pageUid] = true;

            $page = $this->findPages('uid', [$pageUid])[0] ?? null;

            if ($page === null) {
                return false;
            }

            if ($this->hidesItsSubpages($page)) {
                return true;
            }

            $pageUid = (int) $page['pid'];
        }

        return false;
    }

    /**
     * Tells whether a page hides everything below it.
     *
     * @param array<string, int|string|null> $page The page
     *
     * @return bool TRUE if the page is hidden or outside of its publication window and extends that state
     */
    private function hidesItsSubpages(array $page): bool
    {
        return (((int) ($page['extendToSubpages'] ?? 0)) === 1)
            && PublicationWindow::isHiddenOrOutside($page);
    }

    /**
     * Returns the live pages whose field holds one of the given values, hidden and
     * expired pages included.
     *
     * @param string $field  The field to match
     * @param int[]  $values The page UIDs
     *
     * @return array<int, array<string, int|string|null>> The pages, ordered by UID
     */
    private function findPages(
        string $field,
        array $values,
    ): array {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');

        $this->restrictToLivePages($queryBuilder);

        /** @var array<int, array<string, int|string|null>> $rows */
        $rows = $queryBuilder
            ->select(...self::PAGE_FIELDS)
            ->from('pages')
            ->where(
                $queryBuilder->expr()->in(
                    $field,
                    $queryBuilder->quoteArrayBasedValueListToIntegerList($values),
                ),
            )
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();

        return $rows;
    }

    /**
     * Restricts a page query to the live pages that are not deleted.
     *
     * @param QueryBuilder $queryBuilder The query builder
     *
     * @return void
     */
    private function restrictToLivePages(QueryBuilder $queryBuilder): void
    {
        $queryBuilder
            ->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, 0));
    }
}
