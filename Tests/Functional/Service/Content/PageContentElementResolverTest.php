<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Service\Content;

use Closure;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\InlineChildFields;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\PageContentElementResolver;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\PageContentElementResolverInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AddsContentElementTypesTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_column;
use function array_is_list;
use function sort;

/**
 * Functional tests for PageContentElementResolver.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(PageContentElementResolver::class)]
#[UsesClass(BeforeInlineChildrenFollowedEvent::class)]
#[UsesClass(ContentRepository::class)]
#[UsesClass(InlineChildFields::class)]
final class PageContentElementResolverTest extends AbstractFunctionalTestCase
{
    use AddsContentElementTypesTrait;

    /**
     * The resolver under test, as the container provides it.
     */
    private PageContentElementResolverInterface $subject;

    /**
     * Adds the content element types and fetches the resolver from the container.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->addContentElementTypes();

        $this->subject = $this->get(PageContentElementResolverInterface::class);
    }

    /**
     * Returns the sorted UIDs of the elements the resolver takes.
     *
     * @param int[] $excludeColPos
     *
     * @return list<int|float|string|null>
     */
    private function resolveUids(array $excludeColPos = [self::EXCLUDED]): array
    {
        $rows = $this->subject->resolve(self::PAGE, $excludeColPos);

        self::assertTrue(array_is_list($rows));

        $uids = array_column($rows, 'uid');
        sort($uids);

        return $uids;
    }

    /**
     * Returns content element rows and the UIDs that are taken from them.
     *
     * @return iterable<string, array{array<int, array<string, int|string>>, list<int>}>
     */
    public static function elementProvider(): iterable
    {
        $accordion = ['CType' => 'test_accordion'];
        $child     = ['colPos' => self::EXCLUDED, 'tx_test_parent' => 10];

        yield 'open, no parent' => [[10 => []], [10]];

        yield 'open with a user group, no parent' => [[10 => ['fe_group' => '1']], [10]];

        yield 'excluded, no parent' => [[10 => ['colPos' => self::EXCLUDED]], []];

        yield 'excluded element without a parent before an open one' => [
            [10 => ['colPos' => self::EXCLUDED], 20 => []],
            [20],
        ];

        yield 'open, parent field set, parent hidden' => [
            [10 => $accordion + ['hidden' => 1], 11 => ['tx_test_parent' => 10]],
            [11],
        ];

        yield 'excluded child of a taken parent' => [[10 => $accordion, 11 => $child], [10, 11]];

        yield 'parent with two children' => [[10 => $accordion, 11 => $child, 12 => $child], [10, 11, 12]];

        yield 'open parent beside a parent with a user group' => [
            [10 => $accordion, 11 => $child, 20 => $accordion + ['fe_group' => '1']],
            [10, 11, 20],
        ];

        yield 'type with two inline fields, one child each' => [
            [
                10 => ['CType' => 'test_both'],
                11 => $child,
                12 => ['colPos' => self::EXCLUDED, 'tx_test_column_parent' => 10],
            ],
            [10, 11, 12],
        ];

        $unavailable = [
            'hidden'                => ['hidden' => 1],
            'deleted'               => ['deleted' => 1],
            'past its end time'     => ['endtime' => self::LONG_AGO],
            'before its start time' => ['starttime' => self::FAR_FUTURE],
        ];

        foreach ($unavailable as $label => $state) {
            yield 'excluded child, parent ' . $label => [[10 => $accordion + $state, 11 => $child], []];

            yield 'excluded child ' . $label . ', parent taken' => [
                [10 => $accordion, 11 => $child + $state],
                [10],
            ];
        }

        yield 'excluded child, parent type without the field' => [[10 => [], 11 => $child], [10]];

        yield 'excluded child, parent type without TCA entry' => [
            [10 => ['CType' => 'test_unknown'], 11 => $child],
            [10],
        ];

        yield 'excluded child, parent on another page' => [[10 => $accordion + ['pid' => 3], 11 => $child], []];

        yield 'excluded child of an excluded child, whole chain taken' => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
                11 => $child,
                20 => $accordion,
            ],
            [10, 11, 20],
        ];

        yield 'excluded child of an excluded child, grandparent hidden' => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
                11 => $child,
                20 => $accordion + ['hidden' => 1],
            ],
            [],
        ];

        yield 'excluded child with a user group' => [[10 => $accordion, 11 => $child + ['fe_group' => '1']], [10]];

        yield 'excluded child with show at any login' => [[10 => $accordion, 11 => $child + ['fe_group' => '-2']], [10]];

        yield 'excluded child hidden at any login' => [
            [10 => $accordion, 11 => $child + ['fe_group' => '-1']],
            [10, 11],
        ];

        yield 'excluded child with empty user group' => [
            [10 => $accordion, 11 => $child + ['fe_group' => '']],
            [10, 11],
        ];

        yield 'excluded child with user group 0' => [
            [10 => $accordion, 11 => $child + ['fe_group' => '0']],
            [10, 11],
        ];

        yield 'excluded child, parent with a user group' => [
            [10 => $accordion + ['fe_group' => '1'], 11 => $child],
            [10],
        ];

        yield 'excluded grandchild, grandparent with a user group' => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
                11 => $child,
                20 => $accordion + ['fe_group' => '1'],
            ],
            [20],
        ];

        $openChild = $accordion + ['tx_test_parent' => 20];

        yield 'excluded child, open parent below an element with a user group' => [
            [10 => $openChild, 11 => $child, 20 => $accordion + ['fe_group' => '1']],
            [10, 20],
        ];

        yield 'excluded child, open parent below an excluded element with a user group' => [
            [
                10 => $openChild,
                11 => $child,
                20 => $accordion + ['colPos' => self::EXCLUDED, 'fe_group' => '1'],
            ],
            [10],
        ];

        yield 'excluded child, user group at the top of a longer chain' => [
            [
                10 => $openChild,
                11 => $child,
                20 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 30],
                30 => $accordion + ['fe_group' => '1'],
            ],
            [10, 30],
        ];

        yield 'excluded child, open parent below an open element' => [
            [10 => $openChild, 11 => $child, 20 => $accordion],
            [10, 11, 20],
        ];

        yield 'excluded child, open chain over several excluded elements' => [
            [
                10 => $openChild,
                11 => $child,
                20 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 30],
                30 => $accordion,
            ],
            [10, 11, 20, 30],
        ];

        yield 'excluded child, one of two elements above the parent is open' => [
            [
                10 => $openChild + ['tx_test_column_parent' => 30],
                11 => $child,
                20 => $accordion + ['fe_group' => '1'],
                30 => ['CType' => 'test_cards'],
            ],
            [10, 11, 20, 30],
        ];

        yield 'excluded child, parent below a hidden element' => [
            [10 => $openChild, 11 => $child, 20 => $accordion + ['hidden' => 1]],
            [10, 11],
        ];

        yield 'excluded child, parent hidden at any login' => [
            [10 => $accordion + ['fe_group' => '-1'], 11 => $child],
            [10, 11],
        ];

        yield 'open workspace row' => [[10 => $accordion, 11 => ['t3ver_wsid' => 1]], [10]];

        yield 'excluded workspace child' => [[10 => $accordion, 11 => $child + ['t3ver_wsid' => 1]], [10]];

        yield 'string column as foreign field' => [
            [10 => ['CType' => 'test_text'], 11 => ['colPos' => self::EXCLUDED, 'tx_test_text_parent' => '10']],
            [10, 11],
        ];

        yield 'non-numeric value in a string column' => [
            [10 => ['CType' => 'test_text'], 11 => ['colPos' => self::EXCLUDED, 'tx_test_text_parent' => '10abc']],
            [10],
        ];

        $columnChild = ['colPos' => self::EXCLUDED, 'tx_test_column_parent' => 10];

        yield 'field offered through a palette' => [[10 => ['CType' => 'test_cards'], 11 => $columnChild], [10, 11]];

        yield 'two parent types with different foreign fields' => [
            [
                10 => $accordion,
                11 => $child,
                20 => ['CType' => 'test_cards'],
                21 => ['colPos' => self::EXCLUDED, 'tx_test_column_parent' => 20],
            ],
            [10, 11, 20, 21],
        ];

        yield 'foreign field shared with a second type' => [
            [10 => ['CType' => 'test_columns'], 11 => $columnChild],
            [10, 11],
        ];

        yield 'two parent fields, one parent valid' => [
            [
                10 => ['CType' => 'test_cards'],
                11 => $columnChild + ['tx_test_parent' => 20],
                20 => $accordion + ['hidden' => 1],
            ],
            [10, 11],
        ];

        // A ring of inline relations has no top element, so it is not open by itself
        yield "taken parent that is its own child's child" => [
            [10 => $accordion + ['tx_test_parent' => 11], 11 => $accordion + $child],
            [10],
        ];

        yield 'ring below an open top element' => [
            [
                10 => $accordion + ['tx_test_parent' => 11, 'tx_test_column_parent' => 30],
                11 => $accordion + $child,
                30 => ['CType' => 'test_cards'],
            ],
            [10, 11, 30],
        ];

        yield "excluded rows that are each other's parent" => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 11],
                11 => $accordion + $child,
            ],
            [],
        ];
    }

    /**
     * The rows of the page decide which elements are taken for it.
     *
     * @param array<int, array<string, int|string>> $rows
     * @param list<int>                             $expectedUids
     */
    #[Test]
    #[DataProvider('elementProvider')]
    public function resolveTakesTheExpectedElements(array $rows, array $expectedUids): void
    {
        $this->insertElements($rows);

        self::assertSame($expectedUids, $this->resolveUids());
    }

    /**
     * The public alias of the container hands the resolver to code that fetches it.
     */
    #[Test]
    public function theContainerOffersTheResolverAsAPublicService(): void
    {
        self::assertTrue($this->getContainer()->has(PageContentElementResolverInterface::class));
    }

    /**
     * Without excluded columns every visible live element is returned, whatever its user group.
     */
    #[Test]
    public function resolveReturnsEveryLiveRowWithoutExcludedColumns(): void
    {
        $this->insertElements([
            10 => [],
            11 => ['colPos' => self::EXCLUDED, 'fe_group' => '1'],
            12 => ['hidden' => 1],
            13 => ['t3ver_wsid' => 1],
        ]);

        self::assertSame([10, 11], $this->resolveUids([]));
    }

    /**
     * A child keeps its place in the query result and is not moved behind its parent.
     */
    #[Test]
    public function resolveKeepsTheOrderOfTheQuery(): void
    {
        $this->insertElements([
            10 => ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
            20 => ['CType' => 'test_accordion'],
        ]);

        $rows = $this->subject->resolve(self::PAGE, [self::EXCLUDED]);

        self::assertSame([10, 20], array_column($rows, 'uid'));
    }

    /**
     * Callers get every column of a row.
     */
    #[Test]
    public function resolveReturnsTheFullRows(): void
    {
        $this->insertElements([10 => ['CType' => 'test_accordion', 'bodytext' => 'Question']]);

        $rows = $this->subject->resolve(self::PAGE, [self::EXCLUDED]);

        self::assertSame('Question', $rows[0]['bodytext']);
    }

    /**
     * Without a user group column in the TCA no child is restricted.
     */
    #[Test]
    public function resolveDoesNotFilterChildrenWithoutAUserGroupColumnInTca(): void
    {
        unset($GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group']);

        $this->insertElements([
            10 => ['CType' => 'test_accordion'],
            11 => ['colPos' => self::EXCLUDED, 'tx_test_parent' => 10, 'fe_group' => '1'],
        ]);

        self::assertSame([10, 11], $this->resolveUids());
    }

    /**
     * A page without content elements yields an empty list.
     */
    #[Test]
    public function resolveReturnsNothingForAPageWithoutElements(): void
    {
        self::assertSame([], $this->subject->resolve(self::PAGE, [self::EXCLUDED]));
    }

    /**
     * Returns the UID of the parent a listener skips and the UIDs that are still taken.
     *
     * @return iterable<string, array{int, list<int>}>
     */
    public static function skippedParentProvider(): iterable
    {
        yield 'first parent of the page' => [10, [10, 20, 21]];

        yield 'later parent of the page' => [20, [10, 11, 12, 20]];
    }

    /**
     * A listener keeps the children of one parent out, those of other parents stay.
     *
     * @param list<int> $expectedUids
     */
    #[Test]
    #[DataProvider('skippedParentProvider')]
    public function resolveDoesNotFollowAParentThatAListenerSkips(int $skippedUid, array $expectedUids): void
    {
        $this->insertElements([
            10 => ['CType' => 'test_accordion'],
            11 => ['CType' => 'test_accordion', 'colPos' => self::EXCLUDED, 'tx_test_parent' => 10],
            12 => ['colPos' => self::EXCLUDED, 'tx_test_parent' => 11],
            20 => ['CType' => 'test_accordion'],
            21 => ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
        ]);

        $subject = $this->createSubject(
            static function (BeforeInlineChildrenFollowedEvent $event) use ($skippedUid): void {
                if ($event->getElement()['uid'] === $skippedUid) {
                    $event->skipChildren();
                }
            },
        );

        $uids = array_column($subject->resolve(self::PAGE, [self::EXCLUDED]), 'uid');

        self::assertSame($expectedUids, $uids);
    }

    /**
     * A listener gets what it needs to judge the parent, restricted rows included.
     */
    #[Test]
    public function resolveHandsTheParentThePageRowsAndTheExcludedColumnsToListeners(): void
    {
        $this->insertElements([
            10 => ['CType' => 'test_accordion', 'bodytext' => 'Question'],
            11 => ['colPos' => self::EXCLUDED, 'tx_test_parent' => 10, 'fe_group' => '1'],
        ]);

        $events  = [];
        $subject = $this->createSubject(
            static function (BeforeInlineChildrenFollowedEvent $event) use (&$events): void {
                $events[] = $event;
            },
        );

        $subject->resolve(self::PAGE, [self::EXCLUDED]);

        self::assertCount(1, $events);
        self::assertSame(10, $events[0]->getElement()['uid']);
        self::assertSame('Question', $events[0]->getElement()['bodytext']);
        self::assertSame([10, 11], array_column($events[0]->getPageElements(), 'uid'));
        self::assertSame([self::EXCLUDED], $events[0]->getExcludedColPos());
    }

    /**
     * Returns content element rows and excluded columns for which no parent is
     * about to be followed.
     *
     * @return iterable<string, array{array<int, array<string, int|string>>, list<int>}>
     */
    public static function noFollowedParentProvider(): iterable
    {
        $child = ['colPos' => self::EXCLUDED, 'tx_test_parent' => 10];

        yield 'parent with a user group' => [
            [10 => ['CType' => 'test_accordion', 'fe_group' => '1'], 11 => $child],
            [self::EXCLUDED],
        ];

        yield 'parent type without inline fields' => [[10 => [], 11 => $child], [self::EXCLUDED]];

        yield 'no excluded columns' => [[10 => ['CType' => 'test_accordion'], 11 => $child], []];
    }

    /**
     * No event is dispatched for a parent without an open chain, for a type without
     * inline fields or without excluded columns.
     *
     * @param array<int, array<string, int|string>> $rows
     * @param list<int>                             $excludeColPos
     */
    #[Test]
    #[DataProvider('noFollowedParentProvider')]
    public function resolveDispatchesNoEventWithoutAParentToFollow(array $rows, array $excludeColPos): void
    {
        $this->insertElements($rows);

        $events  = [];
        $subject = $this->createSubject(
            static function (BeforeInlineChildrenFollowedEvent $event) use (&$events): void {
                $events[] = $event;
            },
        );

        $subject->resolve(self::PAGE, $excludeColPos);

        self::assertSame([], $events);
    }

    /**
     * Returns a resolver whose events go to the given listener.
     *
     * @param Closure(BeforeInlineChildrenFollowedEvent): void $listener
     *
     * @return PageContentElementResolver
     */
    private function createSubject(Closure $listener): PageContentElementResolver
    {
        $dispatcher = self::createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')
            ->willReturnCallback(
                static function (BeforeInlineChildrenFollowedEvent $event) use ($listener): object {
                    $listener($event);

                    return $event;
                },
            );

        return new PageContentElementResolver(
            new ContentRepository($this->getConnectionPool()),
            new InlineChildFields(),
            $dispatcher,
        );
    }
}
