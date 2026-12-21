<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\Event;

use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for BeforeInlineChildrenFollowedEvent.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(BeforeInlineChildrenFollowedEvent::class)]
final class BeforeInlineChildrenFollowedEventTest extends TestCase
{
    /**
     * The event follows the children until a listener skips them.
     */
    #[Test]
    public function followsChildrenUntilTheyAreSkipped(): void
    {
        $event = new BeforeInlineChildrenFollowedEvent(['uid' => 1], [['uid' => 1]], [9999]);

        self::assertTrue($event->followsChildren());

        $event->skipChildren();

        self::assertFalse($event->followsChildren());
    }
}
