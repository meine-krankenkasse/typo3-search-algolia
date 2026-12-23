<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional;

use Symfony\Component\DependencyInjection\ContainerInterface;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;

/**
 * Registers event listeners in the container of a functional test.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
trait RegistersEventListenerTrait
{
    /**
     * Registers a listener of an event.
     *
     * @param class-string $eventClass The class of the event
     * @param object       $listener   The invokable listener
     */
    private function registerEventListener(
        string $eventClass,
        object $listener,
    ): void {
        $container = $this->getContainer();

        if (!($container instanceof ContainerInterface)) {
            self::fail('The test container cannot register a service');
        }

        $serviceId = 'event-listener-' . $eventClass;
        $container->set($serviceId, $listener);

        $this->get(ListenerProvider::class)
            ->addListener($eventClass, $serviceId);
    }
}
