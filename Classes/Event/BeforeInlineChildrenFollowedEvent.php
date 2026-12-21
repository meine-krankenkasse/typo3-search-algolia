<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Event;

/**
 * Dispatched before the inline children of a content element are added to the
 * content of a page. A listener can keep them out, for example when something
 * the element TCA does not describe hides the element from visitors.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final class BeforeInlineChildrenFollowedEvent
{
    /**
     * Whether the children of the element are added.
     */
    private bool $followsChildren = true;

    /**
     * Initializes the event.
     *
     * @param array<string, int|float|string|null>       $element        The full row of the parent about to be followed
     * @param list<array<string, int|float|string|null>> $pageElements   The visible live rows of the page, in query order
     * @param int[]                                      $excludedColPos The excluded colPos values
     */
    public function __construct(
        private readonly array $element,
        private readonly array $pageElements,
        private readonly array $excludedColPos,
    ) {
    }

    /**
     * Returns the full row of the parent whose children are about to be added.
     *
     * @return array<string, int|float|string|null>
     */
    public function getElement(): array
    {
        return $this->element;
    }

    /**
     * Returns all visible live content elements of the page, in query order.
     *
     * @return list<array<string, int|float|string|null>>
     */
    public function getPageElements(): array
    {
        return $this->pageElements;
    }

    /**
     * Returns the colPos values whose elements are only taken as inline children.
     *
     * @return int[]
     */
    public function getExcludedColPos(): array
    {
        return $this->excludedColPos;
    }

    /**
     * Keeps the inline children of the element out. The element itself is not affected.
     */
    public function skipChildren(): void
    {
        $this->followsChildren = false;
    }

    /**
     * Returns whether the inline children of the element are added.
     *
     * @return bool
     */
    public function followsChildren(): bool
    {
        return $this->followsChildren;
    }
}
