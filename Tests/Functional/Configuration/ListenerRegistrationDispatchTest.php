<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Configuration;

use Generator;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\AfterDocumentAssembledEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\CreateUniqueDocumentIdEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordDeletedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordDeleteEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordDeleteRefusedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordMoveEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordUpdateEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Model\Document;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\IndexerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Configuration\Event\BeforeTcaOverridesEvent;
use TYPO3\CMS\Core\Resource\Event\AfterFileAddedEvent;
use TYPO3\CMS\Core\Resource\Event\AfterFileCopiedEvent;
use TYPO3\CMS\Core\Resource\Event\AfterFileDeletedEvent;
use TYPO3\CMS\Core\Resource\Event\AfterFileMovedEvent;
use TYPO3\CMS\Core\Resource\Event\AfterFileRenamedEvent;
use TYPO3\CMS\Core\Resource\Event\AfterFileReplacedEvent;
use TYPO3\CMS\Core\Resource\Event\BeforeFileDeletedEvent;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\FolderInterface;
use TYPO3\CMS\Lowlevel\Event\ModifyBlindedConfigurationOptionsEvent;
use TYPO3\CMS\Workspaces\Event\AfterRecordPublishedEvent;

use function class_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Functional tests for the event listeners that the extension registers.
 *
 * The registrations are read from the service configuration, each listener is taken
 * from the container and called with an event of the registered type. A listener whose
 * method does not accept the registered event, or whose registration names another
 * event than the method takes, fails with a type error.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversNothing]
final class ListenerRegistrationDispatchTest extends AbstractFunctionalTestCase
{
    /**
     * Core extensions required for the listeners of the optional extensions.
     *
     * @var array<non-empty-string>
     */
    protected array $coreExtensionsToLoad = [
        'extbase',
        'fluid',
        'workspaces',
        'lowlevel',
        'scheduler',
    ];

    /**
     * Imports the page tree that the listeners of the page events read, because they
     * fail with a missing page without it.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/pages.csv');
    }

    /**
     * Provides one registration of an event listener for each tag in the service
     * configuration.
     *
     * @return Generator<string, array{string, string, string}>
     */
    public static function registeredListeners(): Generator
    {
        $configuration = Yaml::parseFile(__DIR__ . '/../../../Configuration/Services.yaml');
        $services      = is_array($configuration['services'] ?? null) ? $configuration['services'] : [];

        foreach ($services as $className => $definition) {
            if (
                !is_array($definition)
                || !is_array($definition['tags'] ?? null)
            ) {
                continue;
            }

            foreach ($definition['tags'] as $tag) {
                if (
                    !is_array($tag)
                    || (($tag['name'] ?? null) !== 'event.listener')
                    || !is_string($tag['event'] ?? null)
                ) {
                    continue;
                }

                $method = is_string($tag['method'] ?? null) ? $tag['method'] : '__invoke';

                yield $className . '::' . $method . ' => ' . $tag['event'] => [$className, $method, $tag['event']];
            }
        }
    }

    /**
     * Tests that a listener from the container takes the event it is registered for.
     * The event of an optional extension that is not installed is skipped.
     *
     * @param string $className  The listener class
     * @param string $method     The method that handles the event
     * @param string $eventClass The event the listener is registered for
     */
    #[Test]
    #[DataProvider('registeredListeners')]
    public function theListenerTakesTheEventItIsRegisteredFor(
        string $className,
        string $method,
        string $eventClass,
    ): void {
        if (!class_exists($eventClass)) {
            self::markTestSkipped(sprintf('The event %s is not installed.', $eventClass));
        }

        $event = $this->createEvent($eventClass);

        self::assertInstanceOf($eventClass, $event);

        $listener = $this->get($className);

        self::assertIsObject($listener);

        $callable = [$listener, $method];

        self::assertIsCallable($callable);

        // A listener that does not accept the event fails with a type error
        $callable($event);
    }

    /**
     * Creates an event of the given class with stubs for its collaborators.
     *
     * @param string $eventClass The event class
     *
     * @return object The event of the given class
     */
    private function createEvent(string $eventClass): object
    {
        $file = self::createStub(FileInterface::class);

        return match ($eventClass) {
            CreateUniqueDocumentIdEvent::class => new CreateUniqueDocumentIdEvent(self::createStub(SearchEngineInterface::class), 'pages', 1),
            AfterDocumentAssembledEvent::class => new AfterDocumentAssembledEvent(
                new Document(self::createStub(IndexerInterface::class), []),
                self::createStub(IndexerInterface::class),
                new IndexingService(),
                [],
            ),
            DataHandlerRecordUpdateEvent::class           => new DataHandlerRecordUpdateEvent('pages', 1),
            DataHandlerRecordMoveEvent::class             => new DataHandlerRecordMoveEvent('pages', 1, 2),
            DataHandlerRecordDeleteEvent::class           => new DataHandlerRecordDeleteEvent('pages', 1),
            DataHandlerRecordDeletedEvent::class          => new DataHandlerRecordDeletedEvent('pages', 1),
            DataHandlerRecordDeleteRefusedEvent::class    => new DataHandlerRecordDeleteRefusedEvent('pages', 1),
            AfterFileAddedEvent::class                    => new AfterFileAddedEvent($file, self::createStub(Folder::class)),
            AfterFileDeletedEvent::class                  => new AfterFileDeletedEvent($file),
            BeforeFileDeletedEvent::class                 => new BeforeFileDeletedEvent($file),
            AfterFileCopiedEvent::class                   => new AfterFileCopiedEvent($file, self::createStub(Folder::class), '/copy.pdf', $file),
            AfterFileMovedEvent::class                    => new AfterFileMovedEvent($file, self::createStub(Folder::class), self::createStub(FolderInterface::class)),
            AfterFileRenamedEvent::class                  => new AfterFileRenamedEvent($file, 'renamed.pdf'),
            AfterFileReplacedEvent::class                 => new AfterFileReplacedEvent($file, '/tmp/replacement.pdf'),
            AfterRecordPublishedEvent::class              => new AfterRecordPublishedEvent('pages', 1, 1),
            ModifyBlindedConfigurationOptionsEvent::class => new ModifyBlindedConfigurationOptionsEvent([], 'TYPO3_CONF_VARS'),
            BeforeTcaOverridesEvent::class                => new BeforeTcaOverridesEvent([]),
            default                                       => self::fail(sprintf('The test has no event of the type %s, add one for the new registration.', $eventClass)),
        };
    }
}
