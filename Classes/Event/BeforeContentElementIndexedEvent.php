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
 * Dispatched for a content element whenever it is decided whether the element may be in
 * the index, as a document of its own and as part of the text of its page. A listener can
 * keep the element out of both. An element that is kept out already because of its access
 * restriction, or because it is deleted, hidden or outside of its publication window, is
 * left out without the event.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
final class BeforeContentElementIndexedEvent
{
    /**
     * Whether a listener keeps the element out of the index.
     */
    private bool $excluded = false;

    /**
     * Initializes the event.
     *
     * @param array<string, int|float|string|null> $element The full row of the content element
     */
    public function __construct(
        private readonly array $element,
    ) {
    }

    /**
     * Returns the full row of the content element to decide.
     *
     * @return array<string, int|float|string|null> The row of the content element
     */
    public function getElement(): array
    {
        return $this->element;
    }

    /**
     * Keeps the element out of the index. The elements inside it are decided on their own.
     */
    public function exclude(): void
    {
        $this->excluded = true;
    }

    /**
     * Returns whether a listener keeps the element out of the index.
     *
     * @return bool TRUE if the element must not be in the index
     */
    public function isExcluded(): bool
    {
        return $this->excluded;
    }
}
