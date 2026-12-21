<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Content;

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
 * Resolves the content elements a page renders, following inline relations
 * from the elements of the included columns to their children.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
readonly class PageContentElementResolver implements PageContentElementResolverInterface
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

    #[Override]
    public function resolve(int $pageId, array $excludeColPos): array
    {
        /** @var list<array<string, int|float|string|null>> $rows */
        $rows = $this->contentRepository->findAllByPid($pageId, ['*']);

        if ($excludeColPos === []) {
            return $rows;
        }

        $taken   = [];
        $pending = [];

        foreach ($rows as $index => $row) {
            if (!in_array((int) $row['colPos'], $excludeColPos, true)) {
                $taken[$index] = true;
                $pending[]     = $row;
            }
        }

        $childrenByField = [];

        // Only taken rows are followed, so rows that are merely each other's parent stay out
        while ($pending !== []) {
            $parent = array_pop($pending);

            // A visitor who may not see the parent does not see its children either
            if (!$this->isOpenToAnonymousVisitors($parent)) {
                continue;
            }

            $fields = $this->inlineChildFields->ofType((string) $parent['CType']);

            if ($fields === []) {
                continue;
            }

            $event = new BeforeInlineChildrenFollowedEvent($parent, $rows, $excludeColPos);
            $this->eventDispatcher->dispatch($event);

            if (!$event->followsChildren()) {
                continue;
            }

            foreach ($fields as $field) {
                $childrenByField[$field] ??= $this->indexOpenRowsByParent($rows, $field);

                foreach ($childrenByField[$field][(int) $parent['uid']] ?? [] as $index) {
                    if (!isset($taken[$index])) {
                        $taken[$index] = true;
                        $pending[]     = $rows[$index];
                    }
                }
            }
        }

        return array_values(array_intersect_key($rows, $taken));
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
        $column = $GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group'] ?? '';

        return in_array((string) ($row[$column] ?? ''), ['', '0', '-1'], true);
    }
}
