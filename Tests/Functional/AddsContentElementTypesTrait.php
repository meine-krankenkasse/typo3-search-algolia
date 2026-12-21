<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional;

/**
 * Adds content element types with inline children to the TCA of a functional
 * test and inserts content elements of these types.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
trait AddsContentElementTypesTrait
{
    use AddsInlineChildRelationTrait;

    /**
     * The UID of the page the elements are inserted on.
     */
    private const int PAGE = 2;

    /**
     * A colPos whose elements are taken.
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
     * The states in which a record is not visible, by their label in a data set.
     */
    private const array UNAVAILABLE = [
        'hidden'                => ['hidden' => 1],
        'deleted'               => ['deleted' => 1],
        'past its end time'     => ['endtime' => self::LONG_AGO],
        'before its start time' => ['starttime' => self::FAR_FUTURE],
    ];

    /**
     * Adds the content element types and the columns their inline relations need.
     */
    private function addContentElementTypes(): void
    {
        // The database file is replaced between tests, an open connection would keep the old schema.
        // Closing it also drops the registered GREATEST function, which these tests do not call.
        $this->getConnectionPool()->getConnectionForTable('tt_content')->close();

        $this->addInlineChildRelation();
        $this->addColumn('tx_test_column_parent', 'INT DEFAULT 0 NOT NULL');
        $this->addColumn('tx_test_text_parent', "VARCHAR(255) DEFAULT '' NOT NULL");
        $this->addColumn('tx_test_override_parent', 'INT DEFAULT 0 NOT NULL');
        $this->addColumn('tx_test_partial_parent', 'INT DEFAULT 0 NOT NULL');
        $this->addColumn('tx_test_typed_parent', 'INT DEFAULT 0 NOT NULL');
        $this->addColumn('tx_test_typed_table', "VARCHAR(255) DEFAULT '' NOT NULL");

        // The foreign field of tx_test_ghost_children names no database column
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
            'test_both'      => 'tx_test_children, tx_test_column_children',
        ];

        foreach ($types as $type => $showitem) {
            $GLOBALS['TCA']['tt_content']['types'][$type] = ['showitem' => $showitem];
        }

        // The column is an inline relation, but only the type names the column of the children.
        // The overrides around it are no relation, so the reading has to go on before and after it.
        $GLOBALS['TCA']['tt_content']['columns']['tx_test_partial_children'] = [
            'config' => ['type' => 'inline', 'foreign_table' => 'tt_content'],
        ];
        $GLOBALS['TCA']['tt_content']['types']['test_partial'] = [
            'showitem'         => 'tx_test_partial_children',
            'columnsOverrides' => [
                'header'                   => ['config' => ['max' => 10]],
                'tx_test_partial_children' => ['config' => ['foreign_field' => 'tx_test_partial_parent']],
                'subheader'                => ['config' => ['max' => 10]],
            ],
        ];

        // The children of this relation name the table of their parent as well
        $GLOBALS['TCA']['tt_content']['columns']['tx_test_typed_children'] = [
            'config' => [
                'type'                => 'inline',
                'foreign_table'       => 'tt_content',
                'foreign_field'       => 'tx_test_typed_parent',
                'foreign_table_field' => 'tx_test_typed_table',
            ],
        ];
        $GLOBALS['TCA']['tt_content']['types']['test_typed'] = ['showitem' => 'tx_test_typed_children'];

        // This relation exists for one type only, the column itself is none
        $GLOBALS['TCA']['tt_content']['columns']['tx_test_override_children'] = [
            'config' => ['type' => 'passthrough'],
        ];
        $GLOBALS['TCA']['tt_content']['types']['test_override'] = [
            'showitem'         => 'tx_test_override_children',
            'columnsOverrides' => [
                'tx_test_override_children' => [
                    'config' => [
                        'type'          => 'inline',
                        'foreign_table' => 'tt_content',
                        'foreign_field' => 'tx_test_override_parent',
                    ],
                ],
            ],
        ];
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
}
