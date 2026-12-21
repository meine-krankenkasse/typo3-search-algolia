<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Content;

use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_key_exists;
use function array_push;
use function array_replace_recursive;
use function array_unique;
use function array_values;
use function is_string;

/**
 * Reads from the TCA, for the content element type of a parent, which columns of
 * an inline child content element hold the UID of that parent.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final class InlineChildFields
{
    /**
     * The fields by content element type, kept for the lifetime of the process.
     *
     * @var array<string, list<string>>
     */
    private array $fieldsByType = [];

    /**
     * Returns the columns of a child content element that hold the UID of a
     * parent of the given type.
     *
     * @param string $contentType The CType of the parent
     *
     * @return list<string> The names of the foreign fields
     */
    public function ofType(string $contentType): array
    {
        return $this->fieldsByType[$contentType] ??= $this->readFromTca($contentType);
    }

    /**
     * Collects the foreign fields of the inline relations a type offers.
     *
     * @param string $contentType The CType of the parent
     *
     * @return list<string> The names of the foreign fields
     */
    private function readFromTca(string $contentType): array
    {
        $typeConfiguration = $GLOBALS['TCA']['tt_content']['types'][$contentType] ?? [];
        $fields            = [];

        foreach ($this->columnsOfShowitem($typeConfiguration['showitem'] ?? '') as $column) {
            $config = array_replace_recursive(
                $GLOBALS['TCA']['tt_content']['columns'][$column]['config'] ?? [],
                $typeConfiguration['columnsOverrides'][$column]['config'] ?? [],
            );

            $foreignField = $config['foreign_field'] ?? '';

            if (($config['type'] ?? '') !== 'inline') {
                continue;
            }

            if (($config['foreign_table'] ?? '') !== 'tt_content') {
                continue;
            }

            // A relation with a table field or match fields is bound to more than the UID in
            // the foreign field, so that UID alone does not name the parent
            if (array_key_exists('foreign_table_field', $config)) {
                continue;
            }

            if (array_key_exists('foreign_match_fields', $config)) {
                continue;
            }

            if (!is_string($foreignField)) {
                continue;
            }

            if ($foreignField === '') {
                continue;
            }

            $fields[] = $foreignField;
        }

        return array_values(array_unique($fields));
    }

    /**
     * Returns the column names of a showitem list, those of its palettes included.
     *
     * @param string $showitem The showitem list of a type
     *
     * @return list<string> The names of the columns
     */
    private function columnsOfShowitem(string $showitem): array
    {
        $columns = [];

        foreach (GeneralUtility::trimExplode(',', $showitem, true) as $entry) {
            $parts = GeneralUtility::trimExplode(';', $entry);

            if ($parts[0] === '--palette--') {
                $paletteShowitem = $GLOBALS['TCA']['tt_content']['palettes'][$parts[2] ?? '']['showitem'] ?? '';

                array_push($columns, ...$this->columnsOfShowitem($paletteShowitem));
            } elseif (
                ($parts[0] !== '--div--')
                && ($parts[0] !== '--linebreak--')
            ) {
                $columns[] = $parts[0];
            }
        }

        return $columns;
    }
}
