<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional;

use Closure;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use Symfony\Component\DependencyInjection\ContainerInterface;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;

use function in_array;

/**
 * Registers a listener of BeforeContentElementIndexedEvent in the container of a
 * functional test.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
trait RegistersContentElementListenerTrait
{
    /**
     * Registers a listener that keeps the given content elements out of the index.
     *
     * @param int[] $excludedUids The UIDs of the content elements
     */
    private function excludeContentElements(array $excludedUids): void
    {
        $this->registerContentElementListener(
            static function (BeforeContentElementIndexedEvent $event) use ($excludedUids): void {
                if (in_array((int) $event->getElement()['uid'], $excludedUids, true)) {
                    $event->exclude();
                }
            },
        );
    }

    /**
     * Registers a listener of the event.
     *
     * @param Closure(BeforeContentElementIndexedEvent): void $listener The listener
     */
    private function registerContentElementListener(Closure $listener): void
    {
        $container = $this->getContainer();

        if (!($container instanceof ContainerInterface)) {
            self::fail('The test container cannot register a service');
        }

        $container->set('content-element-listener', $listener);

        $this->get(ListenerProvider::class)
            ->addListener(BeforeContentElementIndexedEvent::class, 'content-element-listener');
    }
}
