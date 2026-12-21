<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Content;

use Doctrine\DBAL\Exception;

/**
 * Resolves the content elements taken for a page.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
interface PageContentElementResolverInterface
{
    /**
     * Returns the visible live content elements of a page outside the excluded
     * columns and, in any column, their inline children on every level. Without
     * excluded columns all visible live elements are returned. User groups are not
     * looked at, the caller decides which of the elements a visitor may see.
     * A listener of BeforeInlineChildrenFollowedEvent can stop the inline relations
     * of a parent from being followed. Children in columns that are not excluded
     * are not affected, and neither are children that another followed parent holds.
     *
     * @param int   $pageId        The UID of the page
     * @param int[] $excludeColPos The colPos values whose elements are only taken as inline children
     *
     * @return list<array<string, int|float|string|null>> The full rows of all content element types
     *
     * @throws Exception If a database error occurs during the query
     */
    public function resolve(int $pageId, array $excludeColPos): array;
}
