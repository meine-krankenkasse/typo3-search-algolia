<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Access;

/**
 * Decides which records must not reach a search index, because an anonymous frontend
 * visitor cannot see them or because a listener excludes them.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
interface AccessRestrictionPolicyInterface
{
    /**
     * Tells whether any records are kept out of the search index, because they are
     * restricted or because a listener decides about content elements.
     *
     * @return bool FALSE only if the option is configured as zero or false and no listener is registered
     */
    public function isEnabled(): bool;

    /**
     * Tells whether a listener decides which content elements are in the index.
     *
     * @return bool TRUE if a listener of BeforeContentElementIndexedEvent is registered
     */
    public function hasContentElementListener(): bool;

    /**
     * Returns the pages an anonymous visitor cannot open, with their translations.
     *
     * @return array<int, true> The closed pages as keys, empty while restricted records are indexed
     *
     * @throws AccessRestrictionException If the pages cannot be read
     */
    public function findClosedPageUids(): array;

    /**
     * Returns those of the given records an anonymous visitor cannot see, and the content
     * elements that a listener excludes.
     *
     * @param string           $tableName      The table of the records
     * @param int[]            $recordUids     The records to decide
     * @param array<int, true> $closedPageUids The result of findClosedPageUids()
     *
     * @return int[] The closed records, empty while the policy is disabled
     *
     * @throws AccessRestrictionException If the records cannot be read or a listener fails
     */
    public function findClosedRecordUids(
        string $tableName,
        array $recordUids,
        array $closedPageUids,
    ): array;

    /**
     * Returns the content elements that belong to the given records, directly or through
     * a container within a container, so that a change of the access of a record can be
     * carried over to them.
     *
     * A content element belongs to the container that names it or to the record that holds
     * it by an inline relation. The given records are not part of the result.
     *
     * @param string $tableName  The table of the records
     * @param int[]  $recordUids The records whose content is looked for
     *
     * @return int[] The contained content elements, empty while restricted records are indexed
     *
     * @throws AccessRestrictionException If the content elements cannot be read
     */
    public function findContainedContentUids(
        string $tableName,
        array $recordUids,
    ): array;
}
