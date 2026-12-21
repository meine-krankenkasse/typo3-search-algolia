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
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepositoryInterface;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_intersect_key;
use function array_pop;
use function array_values;
use function in_array;
use function is_numeric;

/**
 * Resolves the content elements taken for a page, following inline relations
 * from the elements of the included columns to their children.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final readonly class PageContentElementResolver implements PageContentElementResolverInterface
{
    /**
     * Initializes the resolver.
     *
     * @param ContentRepositoryInterface $contentRepository The source of the content elements of a page
     * @param InlineChildFields          $inlineChildFields The inline child fields of the content element types
     * @param EventDispatcherInterface   $eventDispatcher   The dispatcher that lets a site stop a parent from being followed
     */
    public function __construct(
        private ContentRepositoryInterface $contentRepository,
        private InlineChildFields $inlineChildFields,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * Returns the elements taken for a page, as the interface describes them.
     *
     * @param int   $pageId        The UID of the page
     * @param int[] $excludeColPos The colPos values whose elements are only taken as inline children
     *
     * @return list<array<string, int|float|string|null>> The full rows of all content element types
     *
     * @throws Exception If a database error occurs during the query
     */
    #[Override]
    public function resolve(int $pageId, array $excludeColPos): array
    {
        /** @var list<array<string, int|float|string|null>> $rows */
        $rows = $this->contentRepository->findAllByPid($pageId, ['*']);

        if ($excludeColPos === []) {
            return $rows;
        }

        $children  = $this->indexOpenChildren($rows);
        $openChain = $this->findOpenChains($rows, $children);
        $taken     = [];
        $pending   = [];

        foreach ($rows as $index => $row) {
            if (!in_array((int) $row['colPos'], $excludeColPos, true)) {
                $taken[$index] = true;
                $pending[]     = $index;
            }
        }

        // Only taken rows are followed, so rows that are merely each other's parent stay out
        while ($pending !== []) {
            $index = array_pop($pending);

            // A parent without an open chain of inline parents keeps its children back
            if (!isset($openChain[$index])) {
                continue;
            }

            // A type without inline fields has nothing to follow
            if (!isset($children[$index])) {
                continue;
            }

            $event = new BeforeInlineChildrenFollowedEvent($rows[$index], $rows, $excludeColPos);
            $this->eventDispatcher->dispatch($event);

            if (!$event->followsChildren()) {
                continue;
            }

            foreach ($children[$index] as $child) {
                if (!isset($taken[$child])) {
                    $taken[$child] = true;
                    $pending[]     = $child;
                }
            }
        }

        return array_values(array_intersect_key($rows, $taken));
    }

    /**
     * Lists for each row of a type with inline fields its children that are open
     * to anonymous visitors.
     *
     * @param list<array<string, int|float|string|null>> $rows The content elements of the page
     *
     * @return array<int, list<int>> The keys of the children by the key of the parent
     */
    private function indexOpenChildren(array $rows): array
    {
        $rowsByField = [];
        $children    = [];

        foreach ($rows as $index => $row) {
            $fields = $this->inlineChildFields->ofType((string) $row['CType']);

            if ($fields === []) {
                continue;
            }

            $children[$index] = [];

            foreach ($fields as $field) {
                $rowsByField[$field] ??= $this->indexOpenRowsByParent($rows, $field);

                foreach ($rowsByField[$field][(int) $row['uid']] ?? [] as $child) {
                    $children[$index][] = $child;
                }
            }
        }

        return $children;
    }

    /**
     * Returns the rows that are open to anonymous visitors together with a chain
     * of visible inline parents up to an element without one. One open chain is
     * enough. A parent that is not visible ends a chain, its user group and those
     * above it are not looked at. A ring of inline relations has no such element
     * and is not open by itself.
     *
     * @param list<array<string, int|float|string|null>> $rows     The content elements of the page
     * @param array<int, list<int>>                      $children The open children by the key of the parent
     *
     * @return array<int, true> The keys of these rows
     */
    private function findOpenChains(array $rows, array $children): array
    {
        $isChild = [];

        foreach ($children as $childrenOfParent) {
            foreach ($childrenOfParent as $child) {
                $isChild[$child] = true;
            }
        }

        $open    = [];
        $pending = [];

        foreach ($rows as $index => $row) {
            if (
                !isset($isChild[$index])
                && $this->isOpenToAnonymousVisitors($row)
            ) {
                $open[$index] = true;
                $pending[]    = $index;
            }
        }

        while ($pending !== []) {
            foreach ($children[array_pop($pending)] ?? [] as $child) {
                if (!isset($open[$child])) {
                    $open[$child] = true;
                    $pending[]    = $child;
                }
            }
        }

        return $open;
    }

    /**
     * Groups the rows open to anonymous visitors by the parent UID a field holds.
     *
     * @param list<array<string, int|float|string|null>> $rows  The content elements of the page
     * @param string                                     $field The column that holds the parent UID
     *
     * @return array<int, list<int>> The keys of the rows by parent UID
     */
    private function indexOpenRowsByParent(array $rows, string $field): array
    {
        $children = [];

        foreach ($rows as $index => $row) {
            $parentUid = $row[$field] ?? null;

            if (
                is_numeric($parentUid)
                && $this->isOpenToAnonymousVisitors($row)
            ) {
                $children[(int) $parentUid][] = $index;
            }
        }

        return $children;
    }

    /**
     * Returns whether the access setting of a row lets anonymous visitors see it.
     *
     * @param array<string, int|float|string|null> $row The content element
     *
     * @return bool
     */
    private function isOpenToAnonymousVisitors(array $row): bool
    {
        // The group -1 is "hide at login", so anonymous visitors see such a row
        $column = $GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group'] ?? '';

        return in_array((string) ($row[$column] ?? ''), ['', '0', '-1'], true);
    }
}
