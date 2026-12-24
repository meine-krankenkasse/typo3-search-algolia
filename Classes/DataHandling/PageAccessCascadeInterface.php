<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\DataHandling;

/**
 * Carries a change of the access to a page over to the whole page tree below it.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
interface PageAccessCascadeInterface
{
    /**
     * Removes the closed pages and content elements of the tree from the indexes and
     * queues the open ones. Does nothing while the access policy is disabled. When the
     * content elements cannot all be decided, those that are certainly closed and those
     * already found to be visible to nobody are removed, and nothing is queued.
     *
     * @param int $pageUid    The page whose tree is decided
     * @param int $rootPageId The root page of the site the page belongs to
     *
     * @return void
     */
    public function apply(
        int $pageUid,
        int $rootPageId,
    ): void;

    /**
     * Decides the tree of a moved page when the move closes or opens it, which is the
     * case when the page is closed after the move or its former parent is closed.
     *
     * @param int      $pageUid     The moved page
     * @param int      $rootPageId  The root page of the site the page was moved to
     * @param int|null $previousPid The former parent of the page, none if it is unknown,
     *                              in which case only the moved page itself is checked
     *
     * @return void
     */
    public function applyAfterMove(
        int $pageUid,
        int $rootPageId,
        ?int $previousPid,
    ): void;
}
