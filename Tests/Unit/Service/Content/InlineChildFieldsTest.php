<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\Service\Content;

use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\InlineChildFields;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_merge;

/**
 * Unit tests for InlineChildFields.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(InlineChildFields::class)]
final class InlineChildFieldsTest extends TestCase
{
    /**
     * The reader under test.
     */
    private InlineChildFields $subject;

    /**
     * Creates the reader under test.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = new InlineChildFields();
    }

    /**
     * Returns the TCA column of an inline relation to content elements.
     *
     * @param string                         $foreignField The column of the child that holds the UID of the parent
     * @param array<string, string|string[]> $config       Settings that are added to or replace those of the relation
     *
     * @return array{config: array<string, string|string[]>} The column
     */
    private function inlineColumn(string $foreignField, array $config = []): array
    {
        return [
            'config' => array_merge(
                [
                    'type'          => 'inline',
                    'foreign_table' => 'tt_content',
                    'foreign_field' => $foreignField,
                ],
                $config,
            ),
        ];
    }

    /**
     * Sets the TCA of the content element table.
     *
     * @param array<string, array<string, mixed>> $columns  The columns by name
     * @param array<string, array<string, mixed>> $types    The content element types by CType
     * @param array<string, array<string, mixed>> $palettes The palettes by name
     */
    private function setTca(array $columns, array $types, array $palettes = []): void
    {
        $GLOBALS['TCA']['tt_content'] = [
            'columns'  => $columns,
            'types'    => $types,
            'palettes' => $palettes,
        ];
    }

    /**
     * A column named in the showitem list is read, the dividers around it are not columns.
     */
    #[Test]
    public function ofTypeReturnsTheForeignFieldOfAColumnInShowitem(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => '--div--;General, header;Title, children']],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
    }

    /**
     * A column that is offered through a palette of the type counts like one in the showitem list.
     */
    #[Test]
    public function ofTypeReturnsTheForeignFieldOfAColumnThatOnlyAPaletteNames(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => 'header, --palette--;Label;childSet']],
            ['childSet' => ['showitem' => 'subheader, --linebreak--, children;Entries']],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
    }

    /**
     * Returns the settings that make a relation unusable for reading the parent.
     *
     * @return iterable<string, array{array<string, string|string[]>}> The settings by the reason
     */
    public static function unusableSettingsProvider(): iterable
    {
        yield 'no inline field' => [['type' => 'input']];
        yield 'other table' => [['foreign_table' => 'tx_test_item']];
        yield 'table field' => [['foreign_table_field' => 'parent_table']];
        yield 'match fields' => [['foreign_match_fields' => ['role' => 'child']]];
        yield 'empty foreign field' => [['foreign_field' => '']];
        yield 'foreign field that is no string' => [['foreign_field' => []]];
    }

    /**
     * A column that is left out does not end the reading of the columns after it.
     *
     * @param array<string, string|string[]> $settings The settings of the column in front of the valid one
     */
    #[Test]
    #[DataProvider('unusableSettingsProvider')]
    public function ofTypeReadsOnAfterAColumnItLeavesOut(array $settings): void
    {
        $this->setTca(
            [
                'items'    => $this->inlineColumn('other_uid', $settings),
                'children' => $this->inlineColumn('parent_uid'),
            ],
            ['accordion' => ['showitem' => 'items, children']],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
    }

    /**
     * A foreign field that two columns of a type share is named once.
     */
    #[Test]
    public function ofTypeNamesASharedForeignFieldOnce(): void
    {
        $this->setTca(
            ['left' => $this->inlineColumn('parent_uid'), 'right' => $this->inlineColumn('parent_uid')],
            ['columns' => ['showitem' => 'left, right']],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('columns'));
    }

    /**
     * Reading a palette adds to the columns found before it.
     */
    #[Test]
    public function ofTypeKeepsTheColumnsNamedBeforeAPalette(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => 'children, --palette--;;tail']],
            ['tail' => ['showitem' => 'header']],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
    }

    /**
     * A type can turn a column into an inline relation, which holds for that type only.
     */
    #[Test]
    public function ofTypeMergesTheColumnsOverridesOfTheType(): void
    {
        $this->setTca(
            ['children' => ['config' => ['type' => 'input']]],
            [
                'accordion' => [
                    'showitem'         => 'children',
                    'columnsOverrides' => ['children' => $this->inlineColumn('parent_uid')],
                ],
                'text' => ['showitem' => 'children'],
            ],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
        self::assertSame([], $this->subject->ofType('text'));
    }

    /**
     * An override of one setting leaves the other settings of the column in place.
     */
    #[Test]
    public function ofTypeKeepsTheRelationWhenTheTypeOverridesAnotherSetting(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            [
                'accordion' => [
                    'showitem'         => 'children',
                    'columnsOverrides' => ['children' => ['config' => ['maxitems' => 5]]],
                ],
            ],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
    }

    /**
     * A relation that also stores the table of the parent is not followed.
     */
    #[Test]
    public function ofTypeSkipsAColumnWithAForeignTableField(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid', ['foreign_table_field' => 'parent_table'])],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    /**
     * A relation that also matches further fields of the child is not followed.
     */
    #[Test]
    public function ofTypeSkipsAColumnWithForeignMatchFields(): void
    {
        $this->setTca(
            [
                'children' => [
                    'config' => [
                        'type'                 => 'inline',
                        'foreign_table'        => 'tt_content',
                        'foreign_field'        => 'parent_uid',
                        'foreign_match_fields' => ['fieldname' => 'children'],
                    ],
                ],
            ],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    /**
     * A relation that stores nothing in the child, such as an MM relation, is not followed.
     */
    #[Test]
    public function ofTypeSkipsARelationWithoutAForeignField(): void
    {
        $this->setTca(
            ['children' => ['config' => ['type' => 'inline', 'foreign_table' => 'tt_content', 'MM' => 'tx_test_mm']]],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    /**
     * A column of another type is not followed, whatever else its configuration holds.
     */
    #[Test]
    public function ofTypeSkipsAColumnThatIsNotAnInlineRelation(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid', ['type' => 'select'])],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    /**
     * Only children that are content elements are followed.
     */
    #[Test]
    public function ofTypeSkipsARelationToAnotherTable(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid', ['foreign_table' => 'tx_test_item'])],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    /**
     * A type without a TCA entry has no inline children.
     */
    #[Test]
    public function ofTypeReturnsNothingForAnUnknownType(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('unknown'));
    }

    /**
     * A palette that is named but not defined adds no column.
     */
    #[Test]
    public function ofTypeIgnoresAPaletteThatIsNotDefined(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => '--palette--;;missing']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    /**
     * Types that offer the same column each report its foreign field.
     */
    #[Test]
    public function ofTypeReturnsASharedForeignFieldForEachType(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            [
                'accordion' => ['showitem' => 'children'],
                'cards'     => ['showitem' => 'header, children'],
            ],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
        self::assertSame(['parent_uid'], $this->subject->ofType('cards'));
    }

    /**
     * A type with several inline columns reports each foreign field.
     */
    #[Test]
    public function ofTypeReturnsEveryInlineColumnOfAType(): void
    {
        $this->setTca(
            [
                'left'  => $this->inlineColumn('left_parent'),
                'right' => $this->inlineColumn('right_parent'),
            ],
            ['columns' => ['showitem' => 'left, right']],
        );

        self::assertSame(['left_parent', 'right_parent'], $this->subject->ofType('columns'));
    }
}
