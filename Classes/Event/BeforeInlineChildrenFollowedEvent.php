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
 * Dispatched before the resolver follows the inline relations of a content
 * element. A listener can stop it from doing so for this element, for example
 * when a setting the resolver does not evaluate hides the element from visitors.
 * Children in columns that are not excluded, and children that another followed
 * element holds, are not affected.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final class BeforeInlineChildrenFollowedEvent
{
    /**
     * Whether the inline relations of the element are followed.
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
     * Stops the resolver from following the inline relations of the element. The
     * element itself, children in columns that are not excluded and children that
     * another followed element holds are not affected.
     */
    public function skipChildren(): void
    {
        $this->followsChildren = false;
    }

    /**
     * Returns whether the inline relations of the element are followed.
     *
     * @return bool
     */
    public function followsChildren(): bool
    {
        return $this->followsChildren;
    }
}
