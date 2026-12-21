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
    private InlineChildFields $subject;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = new InlineChildFields();
    }

    /**
     * Returns the TCA column of an inline relation to content elements.
     *
     * @param string                $foreignField The column of the child that holds the UID of the parent
     * @param array<string, string> $config       Settings that are added to or replace those of the relation
     *
     * @return array{config: array<string, string>}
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
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $types
     * @param array<string, array<string, mixed>> $palettes
     */
    private function setTca(array $columns, array $types, array $palettes = []): void
    {
        $GLOBALS['TCA']['tt_content'] = [
            'columns'  => $columns,
            'types'    => $types,
            'palettes' => $palettes,
        ];
    }

    #[Test]
    public function ofTypeReturnsTheForeignFieldOfAColumnInShowitem(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => '--div--;General, header;Title, children']],
        );

        self::assertSame(['parent_uid'], $this->subject->ofType('accordion'));
    }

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

    #[Test]
    public function ofTypeSkipsAColumnWithAForeignTableField(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid', ['foreign_table_field' => 'parent_table'])],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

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

    #[Test]
    public function ofTypeSkipsARelationToAnotherTable(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid', ['foreign_table' => 'tx_test_item'])],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

    #[Test]
    public function ofTypeReturnsNothingForAnUnknownType(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => 'children']],
        );

        self::assertSame([], $this->subject->ofType('unknown'));
    }

    #[Test]
    public function ofTypeIgnoresAPaletteThatIsNotDefined(): void
    {
        $this->setTca(
            ['children' => $this->inlineColumn('parent_uid')],
            ['accordion' => ['showitem' => '--palette--;;missing']],
        );

        self::assertSame([], $this->subject->ofType('accordion'));
    }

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
