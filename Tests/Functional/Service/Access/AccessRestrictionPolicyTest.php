<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Service\Access;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicy;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersContentElementListenerTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Container\ContainerInterface;
use TypeError;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;

use function array_keys;
use function array_map;
use function count;
use function range;
use function sort;

/**
 * Functional tests for AccessRestrictionPolicy.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(AccessRestrictionPolicy::class)]
#[CoversClass(AccessRestrictionException::class)]
#[UsesClass(BeforeContentElementIndexedEvent::class)]
final class AccessRestrictionPolicyTest extends AbstractFunctionalTestCase
{
    use RegistersContentElementListenerTrait;

    /**
     * The policy as the container builds it.
     */
    private AccessRestrictionPolicyInterface $subject;

    /**
     * Imports the page and content fixtures.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_content.csv');

        $this->subject = $this->get(AccessRestrictionPolicyInterface::class);
    }

    /**
     * Tests that the policy is enabled while the option is not configured.
     */
    #[Test]
    public function isEnabledWithoutAConfiguredOption(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']);

        self::assertTrue($this->subject->isEnabled());
    }

    /**
     * Provides the option values and whether the policy is enabled with them.
     *
     * @return array<string, array{bool|int|string, bool}>
     */
    public static function optionValues(): array
    {
        return [
            'boolean false' => [false, false],
            'integer zero'  => [0, false],
            'string zero'   => ['0', false],
            'string one'    => ['1', true],
            'boolean true'  => [true, true],
            'empty string'  => ['', true],
            'other text'    => ['off', true],
        ];
    }

    /**
     * Tests that only an explicit zero or false disables the policy.
     */
    #[Test]
    #[DataProvider('optionValues')]
    public function isEnabledUnlessTheOptionIsZeroOrFalse(bool|int|string $value, bool $expected): void
    {
        $this->setOption($value);

        self::assertSame($expected, $this->subject->isEnabled());
    }

    /**
     * Tests which pages are closed: restricted ones, everything below a restricted page
     * that extends to its subpages or below a backend user section, across site roots,
     * and the translations of closed pages. Deleted pages and workspace versions close
     * nothing, and a ring in the page tree ends the walk.
     */
    #[Test]
    public function findClosedPageUidsReturnsThePagesAnAnonymousVisitorCannotOpen(): void
    {
        $closed = array_keys($this->subject->findClosedPageUids());
        sort($closed);

        self::assertSame([2, 4, 5, 6, 7, 8, 12, 15, 16, 18, 19, 21], $closed);
    }

    /**
     * Tests that content elements are closed by their own restriction, by the one of
     * their default language record, hidden or not, and by a closed page.
     */
    #[Test]
    public function findClosedRecordUidsJudgesContentElements(): void
    {
        $closed = $this->subject->findClosedRecordUids(
            'tt_content',
            [1, 2, 3, 4, 5, 6, 7],
            $this->subject->findClosedPageUids(),
        );
        sort($closed);

        self::assertSame([2, 3, 4, 5, 6], $closed);
    }

    /**
     * Tests that pages are closed when they are part of the closed page set.
     */
    #[Test]
    public function findClosedRecordUidsJudgesPagesByTheClosedPageSet(): void
    {
        self::assertSame(
            [2, 15],
            $this->subject->findClosedRecordUids('pages', [1, 2, 3, 15], [2 => true, 15 => true]),
        );
    }

    /**
     * Tests that a record of any table with a frontend group column is judged by its
     * own value and the one of its default language record, not by its page.
     */
    #[Test]
    public function findClosedRecordUidsJudgesAnyTableWithAFrontendGroupColumn(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_demo_item');
        $connection->executeStatement(
            'CREATE TABLE tx_demo_item (uid INTEGER PRIMARY KEY, pid INTEGER, fe_group VARCHAR(255), l10n_parent INTEGER, deleted INTEGER DEFAULT 0)',
        );

        foreach ([[1, 1, '', 0], [2, 1, '4', 0], [3, 1, '', 2], [4, 2, '', 0]] as [$uid, $pid, $group, $parent]) {
            $connection->insert(
                'tx_demo_item',
                ['uid' => $uid, 'pid' => $pid, 'fe_group' => $group, 'l10n_parent' => $parent],
            );
        }

        $GLOBALS['TCA']['tx_demo_item']['ctrl'] = [
            'delete'                => 'deleted',
            'transOrigPointerField' => 'l10n_parent',
            'enablecolumns'         => ['fe_group' => 'fe_group'],
        ];

        $closed = $this->subject->findClosedRecordUids('tx_demo_item', [1, 2, 3, 4], [2 => true]);
        sort($closed);

        self::assertSame([2, 3], $closed);
    }

    /**
     * Tests that a content element is closed when a listener excludes it, next to those that
     * are restricted, and that the listener gets the full row of each other element once.
     */
    #[Test]
    public function findClosedRecordUidsClosesTheContentElementsAListenerExcludes(): void
    {
        $headers = [];

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event) use (&$headers): void {
                $element = $event->getElement();

                self::assertArrayHasKey('CType', $element);

                $headers[(int) $element['uid']][] = $element['header'];

                if ((int) $element['uid'] === 7) {
                    $event->exclude();
                }
            },
        );

        $closed = $this->subject->findClosedRecordUids('tt_content', [1, 2, 7], []);
        sort($closed);

        self::assertSame([2, 7], $closed);
        self::assertSame([1 => ['Open'], 7 => ['Translation of a missing element']], $headers);
    }

    /**
     * Tests that a listener decides about content elements while restricted records are
     * indexed, and that such records stay open then.
     */
    #[Test]
    public function aListenerDecidesWhileTheOptionIsDisabled(): void
    {
        $this->addContainerParentField();
        $this->insertContent(20, '', 2);
        $this->setOption('0');
        $this->excludeContentElements([1, 3]);

        self::assertTrue($this->subject->isEnabled());
        self::assertSame([], $this->subject->findClosedPageUids());
        self::assertSame([], $this->subject->findContainedContentUids('tt_content', [2]));
        self::assertSame([1, 3], $this->subject->findClosedRecordUids('tt_content', [1, 2, 3], []));
        self::assertSame([], $this->subject->findClosedRecordUids('pages', [1, 2], [2 => true]));
    }

    /**
     * Tests that no listener is asked about a content element that no visitor can see.
     */
    #[Test]
    public function findClosedRecordUidsAsksNoListenerAboutAnInvisibleElement(): void
    {
        $this->setOption('0');

        $askedUids = [];

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event) use (&$askedUids): void {
                $askedUids[] = (int) $event->getElement()['uid'];

                $event->exclude();
            },
        );

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $connection->update('tt_content', ['hidden' => 1], ['uid' => 1]);
        $connection->update('tt_content', ['deleted' => 1], ['uid' => 2]);
        $connection->update('tt_content', ['starttime' => 4102444800], ['uid' => 3]);
        $connection->update('tt_content', ['endtime' => 1000], ['uid' => 4]);

        self::assertSame([7], $this->subject->findClosedRecordUids('tt_content', [1, 2, 3, 4, 7], []));
        self::assertSame([7], $askedUids);
    }

    /**
     * Tests that the policy tells whether a listener decides about content elements.
     */
    #[Test]
    public function hasContentElementListenerTellsWhetherAListenerIsRegistered(): void
    {
        self::assertFalse($this->subject->hasContentElementListener());

        $this->excludeContentElements([]);

        self::assertTrue($this->subject->hasContentElementListener());
    }

    /**
     * Tests that an element that was excluded is reported as closed although a listener
     * fails for the same element afterwards.
     */
    #[Test]
    public function anExclusionIsKeptWhenAListenerFailsForTheSameElement(): void
    {
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event): never {
                $event->exclude();

                throw new TypeError('The rule cannot be read');
            },
        );

        try {
            $this->subject->findClosedRecordUids('tt_content', [1, 7], []);
            self::fail('The failing listener left no exception.');
        } catch (AccessRestrictionException $exception) {
            self::assertSame([1], $exception->getClosedRecordUids());
        }
    }

    /**
     * Tests that a listener that fails leaves the decision open, that its own error is kept
     * for the log, and that the elements known to be closed by then are reported all the same.
     */
    #[Test]
    public function aFailingListenerThrowsTheExceptionOfThePolicy(): void
    {
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event): void {
                if ((int) $event->getElement()['uid'] === 7) {
                    throw new TypeError('The rule cannot be read');
                }

                $event->exclude();
            },
        );

        try {
            $this->subject->findClosedRecordUids('tt_content', [1, 2, 7], []);
            self::fail('The failing listener was not reported');
        } catch (AccessRestrictionException $exception) {
            self::assertInstanceOf(TypeError::class, $exception->getPrevious());
            self::assertSame([2, 1], $exception->getClosedRecordUids());
        }
    }

    /**
     * Tests that a listener that cannot be built counts as a registered one that fails.
     */
    #[Test]
    public function aListenerThatCannotBeBuiltCountsAsAFailingOne(): void
    {
        $this->setOption('0');
        $this->get(ListenerProvider::class)
            ->addListener(BeforeContentElementIndexedEvent::class, 'missing-listener');

        self::assertTrue($this->subject->isEnabled());
        self::assertTrue($this->subject->hasContentElementListener());

        $this->expectException(AccessRestrictionException::class);

        $this->subject->findClosedRecordUids('tt_content', [1], []);
    }

    /**
     * Tests that a listener whose construction ends with an error counts as a registered one
     * that fails, and that the error is kept for the log.
     */
    #[Test]
    public function aListenerWhoseConstructionEndsWithAnErrorCountsAsAFailingOne(): void
    {
        $error     = new TypeError('The listener cannot be constructed');
        $container = self::createStub(ContainerInterface::class);
        $container->method('get')
            ->willThrowException($error);

        $listenerProvider = new ListenerProvider($container);
        $listenerProvider->addListener(BeforeContentElementIndexedEvent::class, 'failing-listener');

        $subject = new AccessRestrictionPolicy(
            $this->getConnectionPool(),
            $this->get(ExtensionConfiguration::class),
            new EventDispatcher($listenerProvider),
            $listenerProvider,
        );

        self::assertTrue($subject->hasContentElementListener());

        try {
            $subject->findClosedRecordUids('tt_content', [1], []);
            self::fail('The failing listener left no exception.');
        } catch (AccessRestrictionException $exception) {
            self::assertSame($error, $exception->getPrevious());
        }
    }

    /**
     * Tests that an element that no visitor can see is reported although a listener fails in
     * a later block than the one that holds the element.
     */
    #[Test]
    public function anInvisibleElementIsReportedWhenAListenerFailsInALaterBlock(): void
    {
        $lastUid = 5000 + Constants::IN_LIST_BLOCK_SIZE;
        $uids    = range(5000, $lastUid);

        self::assertGreaterThan(Constants::IN_LIST_BLOCK_SIZE, count($uids));

        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->bulkInsert(
                'tt_content',
                array_map(static fn (int $uid): array => [$uid, 1, ($uid === 5000) ? 1 : 0], $uids),
                ['uid', 'pid', 'hidden'],
            );

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (BeforeContentElementIndexedEvent $event) use ($lastUid): void {
                if ((int) $event->getElement()['uid'] === $lastUid) {
                    throw new TypeError('The rule cannot be read');
                }
            },
        );

        try {
            $this->subject->findClosedRecordUids('tt_content', $uids, []);
            self::fail('The failing listener left no exception.');
        } catch (AccessRestrictionException $exception) {
            self::assertSame([5000], $exception->getClosedRecordUids());
        }
    }

    /**
     * Tests that a listener is asked about the content elements behind the first block that is
     * read as well.
     */
    #[Test]
    public function findClosedRecordUidsAsksTheListenerBehindTheFirstBlock(): void
    {
        $lastUid = 5000 + Constants::IN_LIST_BLOCK_SIZE;
        $uids    = range(5000, $lastUid);

        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tt_content')
            ->bulkInsert(
                'tt_content',
                array_map(static fn (int $uid): array => [$uid, 1], $uids),
                ['uid', 'pid'],
            );

        $this->excludeContentElements([5000, $lastUid]);

        self::assertGreaterThan(Constants::IN_LIST_BLOCK_SIZE, count($uids));
        self::assertSame([5000, $lastUid], $this->subject->findClosedRecordUids('tt_content', $uids, []));
    }

    /**
     * Tests that a content element inside a container is closed by the restriction of
     * the container or of a container around it, and stays open inside an open one.
     */
    #[Test]
    public function findClosedRecordUidsClosesTheContentOfARestrictedContainer(): void
    {
        $this->addContainerParentField();

        $this->insertContent(20, '', 0);
        $this->insertContent(21, '3', 0);
        $this->insertContent(22, '', 20);
        $this->insertContent(23, '', 21);
        $this->insertContent(24, '', 23);
        $this->insertContent(25, '', 22);

        $closed = $this->subject->findClosedRecordUids('tt_content', [20, 21, 22, 23, 24, 25], []);
        sort($closed);

        self::assertSame([21, 23, 24], $closed);
    }

    /**
     * Tests that a chain of containers is followed to its end, so an element far below a
     * restricted container is closed whatever the number of containers between them.
     */
    #[Test]
    public function findClosedRecordUidsFollowsALongChainOfContainersToItsRestrictedTop(): void
    {
        $this->addContainerParentField();

        $this->insertContent(100, '3', 0);

        for ($uid = 101; $uid <= 115; ++$uid) {
            $this->insertContent($uid, '', $uid - 1);
        }

        self::assertSame([115], $this->subject->findClosedRecordUids('tt_content', [115], []));
    }

    /**
     * Tests that a content element inside a container is closed when the container is
     * closed by its default language record.
     */
    #[Test]
    public function findClosedRecordUidsClosesTheContentOfAContainerThatItsDefaultLanguageCloses(): void
    {
        $this->addContainerParentField();

        $this->insertContent(30, '3', 0);
        $this->insertContent(31, '', 0, 30);
        $this->insertContent(32, '', 31);

        self::assertSame([32], $this->subject->findClosedRecordUids('tt_content', [32], []));
    }

    /**
     * Tests that a ring of containers ends the walk and cannot be judged, so its elements
     * are closed.
     */
    #[Test]
    public function findClosedRecordUidsEndsForARingOfContainers(): void
    {
        $this->addContainerParentField();

        $this->insertContent(40, '', 41);
        $this->insertContent(41, '', 40);

        $closed = $this->subject->findClosedRecordUids('tt_content', [40, 41], []);
        sort($closed);

        self::assertSame([40, 41], $closed);
    }

    /**
     * Tests that a chain of containers longer than the limit cannot be judged, so the
     * element at its end is closed although no container of the chain is restricted, while
     * the element of a chain within the limit stays open.
     */
    #[Test]
    public function findClosedRecordUidsClosesTheEndOfAChainThatIsTooLongToJudge(): void
    {
        $this->addContainerParentField();

        $this->insertContent(200, '', 0);

        for ($uid = 201; $uid <= 230; ++$uid) {
            $this->insertContent($uid, '', $uid - 1);
        }

        // Element 200 has no parent, so element 200 + n has n parents.
        self::assertSame([230], $this->subject->findClosedRecordUids('tt_content', [230], []));
        self::assertSame([221], $this->subject->findClosedRecordUids('tt_content', [221], []));
        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [220], []));
        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [215], []));
        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [205], []));
    }

    /**
     * Tests that a content element attached to a record of another table by an inline
     * relation is closed by the restriction of that record, and stays open otherwise.
     */
    #[Test]
    public function findClosedRecordUidsClosesTheContentAttachedToARestrictedRecord(): void
    {
        $this->addInlineParentTable();

        $this->insertContent(50, '', 0, 0, 1);
        $this->insertContent(51, '', 0, 0, 2);
        $this->insertContent(52, '', 0, 0, 3);

        self::assertSame([51], $this->subject->findClosedRecordUids('tt_content', [50, 51, 52], []));
    }

    /**
     * Tests that the content elements inside a container are found with those inside a
     * container within it, and that an element of another container is not.
     */
    #[Test]
    public function findContainedContentUidsFindsTheElementsInsideAContainer(): void
    {
        $this->addContainerParentField();

        $this->insertContent(70, '', 0);
        $this->insertContent(71, '', 70);
        $this->insertContent(72, '', 71);
        $this->insertContent(73, '', 79);
        $this->insertContent(79, '', 0);

        $contained = $this->subject->findContainedContentUids('tt_content', [70]);
        sort($contained);

        self::assertSame([71, 72], $contained);
    }

    /**
     * Tests that a ring of containers ends the search and does not report the container
     * that the search started with.
     */
    #[Test]
    public function findContainedContentUidsEndsForARingOfContainers(): void
    {
        $this->addContainerParentField();

        $this->insertContent(75, '', 76);
        $this->insertContent(76, '', 75);

        self::assertSame([76], $this->subject->findContainedContentUids('tt_content', [75]));
    }

    /**
     * Tests that the content elements held by a record of another table by an inline
     * relation are found.
     */
    #[Test]
    public function findContainedContentUidsFindsTheElementsAttachedToARecord(): void
    {
        $this->addInlineParentTable();

        $this->insertContent(80, '', 0, 0, 1);
        $this->insertContent(81, '', 0, 0, 1);
        $this->insertContent(82, '', 0, 0, 2);

        $contained = $this->subject->findContainedContentUids('tx_demo_news', [1]);
        sort($contained);

        self::assertSame([80, 81], $contained);
    }

    /**
     * Tests that nothing is found for a table that holds no content elements and while the
     * policy is disabled.
     */
    #[Test]
    public function findContainedContentUidsFindsNothingWithoutARelationOrWhileDisabled(): void
    {
        $this->addContainerParentField();
        $this->insertContent(85, '', 0);
        $this->insertContent(86, '', 85);

        self::assertSame([], $this->subject->findContainedContentUids('sys_category', [85]));

        $this->setOption('0');

        self::assertSame([], $this->subject->findContainedContentUids('tt_content', [85]));
    }

    /**
     * Tests that an inline relation without a field that holds the parent is no relation of
     * a content element to a parent record.
     */
    #[Test]
    public function findClosedRecordUidsIgnoresInlineRelationsThatNameNoParentField(): void
    {
        $this->addInlineParentTable();

        $GLOBALS['TCA']['tx_demo_news']['columns']['pool'] = [
            'config' => [
                'type'          => 'inline',
                'foreign_table' => 'tt_content',
                'MM'            => 'tx_demo_news_content_mm',
            ],
        ];

        $this->insertContent(55, '', 0, 0, 2);
        $this->insertContent(56, '', 0, 0, 1);

        self::assertSame([55], $this->subject->findClosedRecordUids('tt_content', [55, 56], []));
        self::assertSame([55], $this->subject->findContainedContentUids('tx_demo_news', [2]));
    }

    /**
     * Tests that a relation with a field for the parent table closes a content element only
     * if that field names the table of the restricted record.
     */
    #[Test]
    public function findClosedRecordUidsReadsTheParentTableOfARelationThatNamesIt(): void
    {
        $this->addTypedRelations();

        // The restricted news record and the open content element have the same UID
        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_demo_news')
            ->insert('tx_demo_news', ['uid' => 70, 'pid' => 1, 'fe_group' => '4']);

        $this->insertContent(70, '');
        $this->insertTypedContent(56, 70, 'tx_demo_news');
        $this->insertTypedContent(57, 70, 'tt_content');
        $this->insertTypedContent(58, 1, 'tx_demo_news');
        $this->insertTypedContent(59, 70, '');

        self::assertSame([56], $this->subject->findClosedRecordUids('tt_content', [56, 57, 58, 59], []));
        self::assertSame([56], $this->subject->findContainedContentUids('tx_demo_news', [70]));
        self::assertSame([57], $this->subject->findContainedContentUids('tt_content', [70]));
    }

    /**
     * Tests that a restriction is passed on over several levels of relations that name the
     * parent table.
     */
    #[Test]
    public function findClosedRecordUidsFollowsAChainOfRelationsThatNameTheParentTable(): void
    {
        $this->addTypedRelations();

        $this->insertTypedContent(56, 2, 'tx_demo_news');
        $this->insertTypedContent(57, 56, 'tt_content');
        $this->insertTypedContent(58, 56, 'tx_demo_news');

        $contained = $this->subject->findContainedContentUids('tx_demo_news', [2]);
        sort($contained);

        self::assertSame([57], $this->subject->findClosedRecordUids('tt_content', [57, 58], []));
        self::assertSame([56, 57], $contained);
    }

    /**
     * Tests that a chain that is too long to judge closes its elements, and that a chain
     * whose last element at the depth limit names a table without a relation stays open.
     */
    #[Test]
    public function findClosedRecordUidsReadsTheParentTableAtTheDepthLimit(): void
    {
        $this->addTypedRelations();

        // The elements 100 and 101 are each other's parent, so their chain never ends
        $this->insertTypedContent(100, 101, 'tt_content');
        $this->insertTypedContent(101, 100, 'tt_content');

        // The policy reads the element 220 as the last one it follows from 200
        foreach (range(200, 219) as $uid) {
            $this->insertTypedContent($uid, $uid + 1, 'tt_content');
        }

        $this->insertTypedContent(220, 200, 'tx_demo_plain');

        self::assertSame([100, 101], $this->subject->findClosedRecordUids('tt_content', [100, 101, 200], []));
    }

    /**
     * Tests that a content element on an open page is closed when the page that holds it by an
     * inline relation is closed, by its own restriction or by a page above it that extends its
     * restriction to the subpages.
     */
    #[Test]
    public function findClosedRecordUidsClosesTheContentHeldByAClosedPage(): void
    {
        $this->addContentColumn('tx_demo_page_ref');

        $GLOBALS['TCA']['pages']['columns']['tx_demo_contents'] = [
            'config' => [
                'type'          => 'inline',
                'foreign_table' => 'tt_content',
                'foreign_field' => 'tx_demo_page_ref',
            ],
        ];

        // Page 2 is restricted, page 3 below it stays open, page 5 is closed by the page above it
        foreach ([60 => 2, 61 => 3, 62 => 5] as $uid => $parentPage) {
            $this->insertContent($uid, '');
            $this->get(ConnectionPool::class)
                ->getConnectionForTable('tt_content')
                ->update('tt_content', ['tx_demo_page_ref' => $parentPage], ['uid' => $uid]);
        }

        self::assertSame(
            [60, 62],
            $this->subject->findClosedRecordUids(
                'tt_content',
                [60, 61, 62],
                $this->subject->findClosedPageUids(),
            ),
        );
    }

    /**
     * Tests that a relation without a field for the parent table still closes its elements
     * when another relation shares its foreign field and names the table.
     */
    #[Test]
    public function findClosedRecordUidsKeepsRelationsApartThatShareTheirForeignField(): void
    {
        $this->addTypedRelations();

        $GLOBALS['TCA']['tx_demo_news']['columns']['tx_demo_typed']['config']['foreign_field'] = 'tx_demo_news_ref';

        $this->insertContent(64, '', 0, 0, 2);

        self::assertSame([64], $this->subject->findClosedRecordUids('tt_content', [64], []));
    }

    /**
     * Tests that an inline relation of a table without a frontend group column is no parent
     * relation, so the content attached to such a table neither closes nor fails a decision.
     */
    #[Test]
    public function findClosedRecordUidsIgnoresInlineRelationsOfTablesWithoutAFrontendGroupColumn(): void
    {
        $this->addInlineParentTable();
        $this->addContentColumn('tx_demo_plain_ref');

        $GLOBALS['TCA']['tt_content']['columns']['tx_demo_plain_ref'] = [
            'config' => ['type' => 'passthrough'],
        ];

        $GLOBALS['TCA']['tx_demo_plain'] = [
            'ctrl'    => ['delete' => 'deleted'],
            'columns' => [
                'content_elements' => [
                    'config' => [
                        'type'          => 'inline',
                        'foreign_table' => 'tt_content',
                        'foreign_field' => 'tx_demo_plain_ref',
                    ],
                ],
            ],
        ];

        $this->insertContent(57, '', 0, 0, 2);
        $this->insertContent(58, '', 0, 0, 1);

        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tt_content')
            ->update('tt_content', ['tx_demo_plain_ref' => 1], ['uid' => 58]);

        self::assertSame([57], $this->subject->findClosedRecordUids('tt_content', [57, 58], []));
        self::assertSame([], $this->subject->findContainedContentUids('tx_demo_plain', [1]));
    }

    /**
     * Tests that an inline relation of a table to another table than the content table, and
     * a column of another type that names the content table, are no parent relation, so an
     * element whose field holds a restricted record of the relation stays open.
     */
    #[Test]
    public function findClosedRecordUidsIgnoresInlineRelationsToOtherTables(): void
    {
        $this->addInlineParentTable();
        $this->addContentColumn('tx_demo_cat_ref');

        $GLOBALS['TCA']['tx_demo_news']['columns']['categories'] = [
            'config' => [
                'type'          => 'inline',
                'foreign_table' => 'sys_category',
                'foreign_field' => 'tx_demo_cat_ref',
            ],
        ];

        $GLOBALS['TCA']['tx_demo_news']['columns']['picked'] = [
            'config' => [
                'type'          => 'select',
                'foreign_table' => 'tt_content',
                'foreign_field' => 'tx_demo_cat_ref',
            ],
        ];

        $this->insertContent(59, '');

        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tt_content')
            ->update('tt_content', ['tx_demo_cat_ref' => 2], ['uid' => 59]);

        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [59], []));
        self::assertSame([], $this->subject->findContainedContentUids('tx_demo_news', [2]));
    }

    /**
     * Tests that the content of a restricted container stays open while the policy is
     * disabled.
     */
    #[Test]
    public function aDisabledPolicyClosesNoContentOfAContainer(): void
    {
        $this->addContainerParentField();
        $this->insertContent(60, '3', 0);
        $this->insertContent(61, '', 60);
        $this->setOption('0');

        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [61], []));
    }

    /**
     * Tests that files and tables without a frontend group column are never closed.
     */
    #[Test]
    public function findClosedRecordUidsNeverClosesFilesOrTablesWithoutTheColumn(): void
    {
        $GLOBALS['TCA']['sys_file_metadata']['ctrl']['enablecolumns']['fe_group'] = 'fe_groups';

        self::assertSame([], $this->subject->findClosedRecordUids('sys_file_metadata', [1], [1 => true]));
        self::assertSame([], $this->subject->findClosedRecordUids('sys_category', [1], [1 => true]));
    }

    /**
     * Tests that a disabled policy closes nothing.
     */
    #[Test]
    public function aDisabledPolicyClosesNothing(): void
    {
        $this->setOption('0');

        self::assertSame([], $this->subject->findClosedPageUids());
        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [2], [1 => true]));
    }

    /**
     * Tests that a failing database query is reported with the exception of the policy
     * and never as an open or closed record.
     */
    #[Test]
    public function aFailingQueryThrowsTheExceptionOfThePolicy(): void
    {
        $GLOBALS['TCA']['tx_missing_table']['ctrl'] = [
            'enablecolumns' => ['fe_group' => 'fe_group'],
        ];

        $this->expectException(AccessRestrictionException::class);

        $this->subject->findClosedRecordUids('tx_missing_table', [1], []);
    }

    /**
     * Adds the field that a container extension fills with the UID of the container
     * of a content element.
     */
    private function addContainerParentField(): void
    {
        $this->addContentColumn('tx_container_parent');

        $GLOBALS['TCA']['tt_content']['columns']['tx_container_parent'] = [
            'config' => [
                'type'          => 'select',
                'renderType'    => 'selectSingle',
                'foreign_table' => 'tt_content',
            ],
        ];
    }

    /**
     * Adds a table with a frontend group column whose records hold content elements
     * by an inline relation, the way a news record holds its content elements.
     */
    private function addInlineParentTable(): void
    {
        $this->addContentColumn('tx_demo_news_ref');

        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_demo_news');
        $connection->executeStatement(
            'CREATE TABLE tx_demo_news (uid INTEGER PRIMARY KEY, pid INTEGER, fe_group VARCHAR(255), deleted INTEGER DEFAULT 0)',
        );

        foreach ([[1, ''], [2, '4'], [3, '0']] as [$uid, $group]) {
            $connection->insert('tx_demo_news', ['uid' => $uid, 'pid' => 1, 'fe_group' => $group]);
        }

        $GLOBALS['TCA']['tt_content']['columns']['tx_demo_news_ref'] = [
            'config' => ['type' => 'passthrough'],
        ];

        $GLOBALS['TCA']['tx_demo_news'] = [
            'ctrl' => [
                'delete'        => 'deleted',
                'enablecolumns' => ['fe_group' => 'fe_group'],
            ],
            'columns' => [
                'content_elements' => [
                    'config' => [
                        'type'          => 'inline',
                        'foreign_table' => 'tt_content',
                        'foreign_field' => 'tx_demo_news_ref',
                    ],
                ],
            ],
        ];
    }

    /**
     * Adds inline relations of the news table and of the content table that share the column
     * of the parent and the column that names the table of the parent.
     */
    private function addTypedRelations(): void
    {
        $this->addInlineParentTable();
        $this->addContentColumn('tx_demo_other_ref');
        $this->addContentColumn('tx_demo_other_table', "VARCHAR(255) DEFAULT ''");

        foreach (['tx_demo_news', 'tt_content'] as $table) {
            $GLOBALS['TCA'][$table]['columns']['tx_demo_typed'] = [
                'config' => [
                    'type'                => 'inline',
                    'foreign_table'       => 'tt_content',
                    'foreign_field'       => 'tx_demo_other_ref',
                    'foreign_table_field' => 'tx_demo_other_table',
                ],
            ];
        }
    }

    /**
     * Inserts an open content element that names its parent by UID and table.
     *
     * @param int    $uid         The UID of the element
     * @param int    $parentUid   The UID of the parent
     * @param string $parentTable The table of the parent
     */
    private function insertTypedContent(int $uid, int $parentUid, string $parentTable): void
    {
        $this->insertContent($uid, '');

        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tt_content')
            ->update(
                'tt_content',
                ['tx_demo_other_ref' => $parentUid, 'tx_demo_other_table' => $parentTable],
                ['uid' => $uid],
            );
    }

    /**
     * Adds a column to the content table of the test database.
     *
     * @param string $column     The name of the column
     * @param string $definition The SQL type of the column
     */
    private function addContentColumn(string $column, string $definition = 'INT DEFAULT 0 NOT NULL'): void
    {
        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tt_content')
            ->executeStatement('ALTER TABLE tt_content ADD COLUMN ' . $column . ' ' . $definition);
    }

    /**
     * Inserts a content element on the open page of the fixtures.
     *
     * @param int    $uid               The UID of the element
     * @param string $group             The frontend groups of the element
     * @param int    $container         The UID of the container around it, none if zero
     * @param int    $translationParent The UID of its default language record, none if zero
     * @param int    $newsRecord        The UID of the record that holds it inline, none if zero
     */
    private function insertContent(
        int $uid,
        string $group,
        int $container = 0,
        int $translationParent = 0,
        int $newsRecord = 0,
    ): void {
        $row = [
            'uid'              => $uid,
            'pid'              => 1,
            'header'           => 'Element ' . $uid,
            'fe_group'         => $group,
            'l18n_parent'      => $translationParent,
            'sys_language_uid' => ($translationParent > 0) ? 1 : 0,
        ];

        if (isset($GLOBALS['TCA']['tt_content']['columns']['tx_container_parent'])) {
            $row['tx_container_parent'] = $container;
        }

        if (isset($GLOBALS['TCA']['tt_content']['columns']['tx_demo_news_ref'])) {
            $row['tx_demo_news_ref'] = $newsRecord;
        }

        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tt_content')
            ->insert('tt_content', $row);
    }

    /**
     * Sets the option of the extension configuration.
     *
     * @param bool|int|string $value The configured value
     */
    private function setOption(bool|int|string $value): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = $value;
    }
}
