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
     * columns and, in any column, their inline children, where the child, its
     * parent and a chain of visible inline parents above it are open to anonymous
     * visitors. One open chain is enough, and a parent that is not visible ends a
     * chain. Without excluded columns all visible live elements are returned.
     * A listener of BeforeInlineChildrenFollowedEvent can stop the
     * inline relations of a parent from being followed. This does not affect
     * children in columns that are not excluded or held by another followed parent.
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
