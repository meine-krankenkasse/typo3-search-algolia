<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\DataHandling;

use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandler;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersContentElementListenerTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Functional tests for the removal of closed records.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(RecordHandler::class)]
final class ClosedRecordRemovalTest extends AbstractFunctionalTestCase
{
    use RegistersContentElementListenerTrait;

    /**
     * The table of the indexing queue.
     */
    private const string QUEUE_TABLE = 'tx_typo3searchalgolia_domain_model_queueitem';

    /**
     * The removals the search engine was asked for, as table and record UIDs.
     *
     * @var array<int, array{string, int[]}>
     */
    private array $removals = [];

    /**
     * Imports the access fixtures and the indexing services.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/access_pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/access_content.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/tx_typo3searchalgolia_domain_model_searchengine.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/tx_typo3searchalgolia_domain_model_indexingservice.csv');
    }

    /**
     * Tests that an update removes the closed records from the index and queues the open ones.
     */
    #[Test]
    public function updateRecordsInQueueRemovesClosedRecordsAndQueuesOpenOnes(): void
    {
        $this->subject()->updateRecordsInQueue(1, 'tt_content', [1, 2]);

        self::assertSame([['tt_content', [2]]], $this->removals);
        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that an update removes a content element that a listener excludes from the index
     * and queues the others.
     */
    #[Test]
    public function updateRecordsInQueueRemovesTheContentElementsAListenerExcludes(): void
    {
        $this->excludeContentElements([1]);

        $this->subject()->updateRecordsInQueue(1, 'tt_content', [1, 7]);

        self::assertSame([['tt_content', [1]]], $this->removals);
        self::assertSame([7], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that an update removes a content element inside a restricted container from
     * the index and queues the one inside an open container.
     */
    #[Test]
    public function updateRecordsInQueueRemovesTheContentOfARestrictedContainer(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $connection->executeStatement(
            'ALTER TABLE tt_content ADD COLUMN tx_container_parent INT DEFAULT 0 NOT NULL',
        );

        $GLOBALS['TCA']['tt_content']['columns']['tx_container_parent'] = [
            'config' => [
                'type'          => 'select',
                'renderType'    => 'selectSingle',
                'foreign_table' => 'tt_content',
            ],
        ];

        foreach ([[20, 2], [21, 1]] as [$uid, $container]) {
            $connection->insert(
                'tt_content',
                [
                    'uid'                 => $uid,
                    'pid'                 => 1,
                    'header'              => 'Inside ' . $container,
                    'tx_container_parent' => $container,
                ],
            );
        }

        $this->subject()->updateRecordsInQueue(1, 'tt_content', [20, 21]);

        self::assertSame([['tt_content', [20]]], $this->removals);
        self::assertSame([21], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that an update removes a content element that names a restricted element as its
     * parent by UID and table, and queues the one that names another table.
     */
    #[Test]
    public function updateRecordsInQueueRemovesTheChildOfARestrictedElementThatNamesItsTable(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $connection->executeStatement('ALTER TABLE tt_content ADD COLUMN tx_demo_ref INT DEFAULT 0 NOT NULL');
        $connection->executeStatement("ALTER TABLE tt_content ADD COLUMN tx_demo_table VARCHAR(255) DEFAULT ''");

        $GLOBALS['TCA']['tt_content']['columns']['tx_demo_children'] = [
            'config' => [
                'type'                => 'inline',
                'foreign_table'       => 'tt_content',
                'foreign_field'       => 'tx_demo_ref',
                'foreign_table_field' => 'tx_demo_table',
            ],
        ];

        foreach ([[22, 'tt_content'], [23, 'tx_demo_plain']] as [$uid, $parentTable]) {
            $connection->insert(
                'tt_content',
                [
                    'uid'           => $uid,
                    'pid'           => 1,
                    'header'        => 'Child in ' . $parentTable,
                    'tx_demo_ref'   => 2,
                    'tx_demo_table' => $parentTable,
                ],
            );
        }

        $this->subject()->updateRecordsInQueue(1, 'tt_content', [22, 23]);

        self::assertSame([['tt_content', [22]]], $this->removals);
        self::assertSame([23], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that an update of closed records alone leaves the queue items of other
     * records in place.
     */
    #[Test]
    public function updateRecordsInQueueKeepsOtherQueueItemsWhenEveryRecordIsClosed(): void
    {
        $this->queueContentElement(1);

        $this->subject()->updateRecordsInQueue(1, 'tt_content', [2]);

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a closed record is removed although no indexing service of the given
     * page tree is consulted for it.
     */
    #[Test]
    public function updateRecordsInQueueRemovesAClosedRecordOutsideTheConsultedPageTree(): void
    {
        $this->subject()->updateRecordsInQueue(99, 'tt_content', [2]);

        self::assertSame([['tt_content', [2]]], $this->removals);
    }

    /**
     * Tests that a successful removal takes the queue item of the closed record along and
     * leaves the one of an open record in place.
     */
    #[Test]
    public function removeClosedRecordsDequeuesTheClosedRecordAfterTheRemoval(): void
    {
        $this->queueContentElement(1);
        $this->queueContentElement(2);

        self::assertTrue($this->subject()->removeClosedRecords('tt_content', [2]));

        self::assertSame([['tt_content', [2]]], $this->removals);
        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a failed removal is reported and keeps the queue item.
     */
    #[Test]
    public function removeClosedRecordsKeepsTheQueueItemWhenTheRemovalFails(): void
    {
        $this->queueContentElement(2);

        $engine = self::createStub(SearchEngineInterface::class);
        $engine->method('withIndexName')
            ->willReturnSelf();
        $engine->method('deleteManyFromIndex')
            ->willThrowException(new RuntimeException('unreachable'));

        self::assertFalse($this->subject($engine)->removeClosedRecords('tt_content', [2]));
        self::assertSame([2], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a removal without a search engine service is reported as failed.
     */
    #[Test]
    public function removeClosedRecordsFailsWithoutASearchEngineService(): void
    {
        $this->queueContentElement(2);

        $searchEngineFactory = self::createStub(SearchEngineFactory::class);
        $searchEngineFactory->method('makeInstanceBySearchEngineModel')
            ->willReturn(null);

        self::assertFalse(
            $this->createSubject($searchEngineFactory, $this->policy())->removeClosedRecords('tt_content', [2]),
        );
        self::assertSame([2], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that nothing is removed or queued when the access cannot be decided.
     */
    #[Test]
    public function updateRecordsInQueueChangesNothingWhenTheAccessCannotBeDecided(): void
    {
        $this->queueContentElement(1);

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->method('findClosedPageUids')
            ->willThrowException(new AccessRestrictionException('failed'));

        $subject = $this->createSubject($this->searchEngineFactory(), $policy);

        $subject->updateRecordsInQueue(1, 'tt_content', [1, 2]);
        $subject->processContentElementsOfPage(1, false);

        self::assertSame([], $this->removals);
        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the content elements already known to be closed are removed when a listener
     * fails for another one, that nothing is queued then, and that the failure is logged.
     */
    #[Test]
    public function updateRecordsInQueueRemovesTheClosedRecordsWhenAListenerFails(): void
    {
        $this->queueContentElement(7);
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event): void {
                if ((int) $event->getElement()['uid'] === 7) {
                    throw new RuntimeException('The rule cannot be read');
                }

                $event->exclude();
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Records were not queued, because the access to them is unknown',
                self::callback(
                    static fn (array $context): bool => ($context['tableName'] === 'tt_content')
                        && ($context['recordUids'] === [1, 2, 7])
                        && ($context['exception'] instanceof AccessRestrictionException),
                ),
            );

        $this->createSubject($this->searchEngineFactory(), $this->policy(), $logger)
            ->updateRecordsInQueue(1, 'tt_content', [1, 2, 7]);

        self::assertSame([['tt_content', [2, 1]]], $this->removals);
        self::assertSame([7], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the document of a content element that no visitor can see is removed while a
     * failing listener is registered. No listener is asked about such an element. It is saved
     * on its own and together with an element the listener fails for.
     *
     * @param array<string, int> $fields     The fields that take the element out of the frontend
     * @param int[]              $recordUids The updated content elements
     */
    #[Test]
    #[DataProvider('invisibleElementProvider')]
    public function updateRecordsInQueueRemovesAnInvisibleElementWhenAListenerFails(
        array $fields,
        array $recordUids,
    ): void {
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (): never {
                throw new RuntimeException('The rule cannot be read');
            },
        );

        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->update('tt_content', $fields, ['uid' => 7]);

        $this->subject()->updateRecordsInQueue(1, 'tt_content', $recordUids);

        self::assertSame([['tt_content', [7]]], $this->removals);
        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Returns the ways to take a content element out of the frontend.
     *
     * @return array<string, array{array<string, int>, int[]}> The changed fields and the updated elements
     */
    public static function invisibleElementProvider(): array
    {
        return [
            'expired'                        => [['endtime' => 1000], [7]],
            'not started'                    => [['starttime' => 4102444800], [7]],
            'hidden'                         => [['hidden' => 1], [7]],
            'deleted'                        => [['deleted' => 1], [7]],
            'expired behind an open element' => [['endtime' => 1000], [1, 7]],
        ];
    }

    /**
     * Tests that a disabled option queues a restricted record.
     */
    #[Test]
    public function updateRecordsInQueueQueuesARestrictedRecordWhileTheOptionIsDisabled(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = '0';

        $this->subject()->updateRecordsInQueue(1, 'tt_content', [2]);

        self::assertSame([], $this->removals);
        self::assertSame([2], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the handler built by the container removes closed records.
     */
    #[Test]
    public function theHandlerOfTheContainerAsksThePolicy(): void
    {
        $this->queueContentElement(1);

        // No service exists for this engine, so no request leaves the test
        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_searchengine')
            ->update('tx_typo3searchalgolia_domain_model_searchengine', ['engine' => 'none'], ['uid' => 1]);

        $this->get(RecordHandler::class)->updateRecordsInQueue(1, 'tt_content', [2], false);

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Creates the handler with the policy of the container.
     *
     * @param SearchEngineInterface|null $engine The search engine, one that records the removals if omitted
     */
    private function subject(?SearchEngineInterface $engine = null): RecordHandler
    {
        return $this->createSubject($this->searchEngineFactory($engine), $this->policy());
    }

    /**
     * Creates a factory that returns the given search engine.
     *
     * @param SearchEngineInterface|null $engine The search engine, one that records the removals if omitted
     */
    private function searchEngineFactory(?SearchEngineInterface $engine = null): SearchEngineFactory
    {
        if (!($engine instanceof SearchEngineInterface)) {
            $engine = self::createStub(SearchEngineInterface::class);
            $engine->method('withIndexName')
                ->willReturnSelf();
            $engine->method('deleteManyFromIndex')
                ->willReturnCallback(
                    function (string $tableName, array $recordUids): void {
                        $this->removals[] = [$tableName, $recordUids];
                    },
                );
        }

        $searchEngineFactory = self::createStub(SearchEngineFactory::class);
        $searchEngineFactory->method('makeInstanceBySearchEngineModel')
            ->willReturn($engine);

        return $searchEngineFactory;
    }

    /**
     * Returns the policy of the container.
     */
    private function policy(): AccessRestrictionPolicyInterface
    {
        return $this->get(AccessRestrictionPolicyInterface::class);
    }

    /**
     * Creates the handler under test.
     *
     * @param SearchEngineFactory              $searchEngineFactory The factory of the search engines
     * @param AccessRestrictionPolicyInterface $policy              The access policy
     * @param LoggerInterface|null             $logger              The logger, none if omitted
     */
    private function createSubject(
        SearchEngineFactory $searchEngineFactory,
        AccessRestrictionPolicyInterface $policy,
        ?LoggerInterface $logger = null,
    ): RecordHandler {
        $connectionPool = $this->getConnectionPool();

        return new RecordHandler(
            $searchEngineFactory,
            $this->get(IndexerFactory::class),
            new PageRepository($connectionPool),
            $this->get(IndexingServiceRepository::class),
            new ContentRepository($connectionPool),
            logger: $logger,
            accessRestrictionPolicy: $policy,
        );
    }

    /**
     * Adds a queue item for a content element of the content indexing service.
     *
     * @param int $recordUid The content element
     */
    private function queueContentElement(int $recordUid): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable(self::QUEUE_TABLE)
            ->insert(
                self::QUEUE_TABLE,
                ['table_name' => 'tt_content', 'record_uid' => $recordUid, 'service_uid' => 2],
            );
    }
}
