<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Service\Content;

use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\InlineChildFields;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\PageContentElementResolver;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\PageContentElementResolverInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AddsInlineChildRelationTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;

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
#[UsesClass(InlineChildFields::class)]
final class PageContentElementResolverTest extends AbstractFunctionalTestCase
{
    use AddsInlineChildRelationTrait;

    /**
     * The UID of the page whose elements are resolved.
     */
    private const int PAGE = 2;

    /**
     * A colPos the resolver takes elements from.
     */
    private const int OPEN = 1;

    /**
     * The colPos that is excluded, the one of inline children.
     */
    private const int EXCLUDED = 9999;

    /**
     * A timestamp in the past, for an end time that has passed.
     */
    private const int LONG_AGO = 1;

    /**
     * A timestamp in the future, for a start time that is not reached.
     */
    private const int FAR_FUTURE = 2147483647;

    /**
     * The resolver under test, as the container provides it.
     */
    private PageContentElementResolverInterface $subject;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The database file is replaced between tests, an open connection would keep the old schema.
        // Closing it also drops the registered GREATEST function, which these tests do not call.
        $this->getConnectionPool()->getConnectionForTable('tt_content')->close();

        $this->addInlineChildRelation();
        $this->addColumn('tx_test_column_parent', 'INT DEFAULT 0 NOT NULL');
        $this->addColumn('tx_test_text_parent', "VARCHAR(255) DEFAULT '' NOT NULL");

        foreach (
            [
                'tx_test_column_children' => 'tx_test_column_parent',
                'tx_test_text_children'   => 'tx_test_text_parent',
                'tx_test_ghost_children'  => 'tx_test_ghost_parent',
            ] as $column => $foreignField
        ) {
            $GLOBALS['TCA']['tt_content']['columns'][$column] = [
                'config' => [
                    'type'          => 'inline',
                    'foreign_table' => 'tt_content',
                    'foreign_field' => $foreignField,
                ],
            ];
        }

        $GLOBALS['TCA']['tt_content']['palettes']['colSet2Columns'] = ['showitem' => 'tx_test_column_children'];

        $types = [
            'test_plain'     => 'header',
            'test_accordion' => 'header, tx_test_children, tx_test_ghost_children',
            'test_cards'     => '--palette--;;colSet2Columns',
            'test_columns'   => 'tx_test_column_children',
            'test_text'      => 'tx_test_text_children',
        ];

        foreach ($types as $type => $showitem) {
            $GLOBALS['TCA']['tt_content']['types'][$type] = ['showitem' => $showitem];
        }

        $this->subject = $this->get(PageContentElementResolverInterface::class);
    }

    /**
     * Adds a column to the content element table.
     *
     * @param string $column     The name of the column
     * @param string $definition The SQL type of the column
     */
    private function addColumn(string $column, string $definition): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->executeStatement('ALTER TABLE tt_content ADD COLUMN ' . $column . ' ' . $definition);
    }

    /**
     * Inserts content elements, by default visible ones without a parent on the tested page.
     *
     * @param array<int, array<string, int|string>> $rows The column values by UID
     */
    private function insertElements(array $rows): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');

        foreach ($rows as $uid => $values) {
            $connection->insert(
                'tt_content',
                $values + [
                    'uid'    => $uid,
                    'pid'    => self::PAGE,
                    'CType'  => 'test_plain',
                    'header' => 'Element ' . $uid,
                    'colPos' => self::OPEN,
                ],
            );
        }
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

        yield 'open, parent field set, parent hidden' => [
            [10 => $accordion + ['hidden' => 1], 11 => ['tx_test_parent' => 10]],
            [11],
        ];

        yield 'excluded child of a taken parent' => [[10 => $accordion, 11 => $child], [10, 11]];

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

        yield 'excluded child shown at any login' => [[10 => $accordion, 11 => $child + ['fe_group' => '-2']], [10]];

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

        yield "taken parent that is its own child's child" => [
            [10 => $accordion + ['tx_test_parent' => 11], 11 => $accordion + $child],
            [10, 11],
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
     * @param array<int, array<string, int|string>> $rows
     * @param list<int>                             $expectedUids
     */
    #[Test]
    #[DataProvider('elementProvider')]
    public function resolveTakesTheElementsThePageRenders(array $rows, array $expectedUids): void
    {
        $this->insertElements($rows);

        self::assertSame($expectedUids, $this->resolveUids());
    }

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

    #[Test]
    public function resolveReturnsTheFullRows(): void
    {
        $this->insertElements([10 => ['CType' => 'test_accordion', 'bodytext' => 'Question']]);

        $rows = $this->subject->resolve(self::PAGE, [self::EXCLUDED]);

        self::assertSame('Question', $rows[0]['bodytext']);
    }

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

    #[Test]
    public function resolveReturnsNothingForAPageWithoutElements(): void
    {
        self::assertSame([], $this->subject->resolve(self::PAGE, [self::EXCLUDED]));
    }
}
