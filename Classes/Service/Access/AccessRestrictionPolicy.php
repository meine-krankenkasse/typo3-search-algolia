<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Access;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use Override;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_chunk;
use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function explode;
use function in_array;
use function is_array;
use function is_string;

/**
 * Decides from the database which records an anonymous frontend visitor cannot see.
 *
 * No result is kept between two calls, because a save can change the access of a
 * whole page tree at any time.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final readonly class AccessRestrictionPolicy implements AccessRestrictionPolicyInterface
{
    /**
     * The key of the extension configuration that switches the policy off.
     */
    private const string OPTION = 'excludeRestrictedContent';

    /**
     * The group values that grant access to a visitor who is not logged in, the empty
     * assignment and "Hide at login".
     */
    private const array ANONYMOUS_GROUPS = ['0', '-1'];

    /**
     * Initializes the policy.
     *
     * @param ConnectionPool         $connectionPool         The database connection pool
     * @param ExtensionConfiguration $extensionConfiguration The configuration of the extensions
     */
    public function __construct(
        private ConnectionPool $connectionPool,
        private ExtensionConfiguration $extensionConfiguration,
    ) {
    }

    /**
     * Tells whether closed records are kept out of the search index.
     *
     * @return bool FALSE only if the option is configured as zero or false
     */
    #[Override]
    public function isEnabled(): bool
    {
        try {
            $configuration = $this->extensionConfiguration->get(Constants::EXTENSION_NAME);
        } catch (Throwable) {
            // Without a readable configuration nothing may become public
            return true;
        }

        if (
            !is_array($configuration)
            || !array_key_exists(self::OPTION, $configuration)
        ) {
            return true;
        }

        return !in_array($configuration[self::OPTION], [false, 0, '0'], true);
    }

    /**
     * Returns the pages an anonymous visitor cannot open, with their translations.
     *
     * A page is closed by its own frontend groups or by being a backend user section.
     * A backend user section, and a restricted page that extends to its subpages, close
     * everything below them, across site roots and whatever their visibility is.
     *
     * @return array<int, true> The closed pages as keys, empty while the policy is disabled
     *
     * @throws AccessRestrictionException If the pages cannot be read
     */
    #[Override]
    public function findClosedPageUids(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        try {
            [$closed, $extending] = $this->findClosingPages();

            return $this->addTranslations(
                $this->addDescendants($closed, $extending),
            );
        } catch (Throwable $exception) {
            throw new AccessRestrictionException(
                'The closed pages could not be determined.',
                1795000001,
                $exception,
            );
        }
    }

    /**
     * Returns those of the given records an anonymous visitor cannot see.
     *
     * A record is closed by its own frontend groups or by those of its default language
     * record. A content element is closed on a closed page as well. Files are never
     * closed.
     *
     * @param string           $tableName      The table of the records
     * @param int[]            $recordUids     The records to decide
     * @param array<int, true> $closedPageUids The result of findClosedPageUids()
     *
     * @return int[] The closed records, empty while the policy is disabled
     *
     * @throws AccessRestrictionException If the records cannot be read
     */
    #[Override]
    public function findClosedRecordUids(
        string $tableName,
        array $recordUids,
        array $closedPageUids,
    ): array {
        if (
            ($recordUids === [])
            || !$this->isEnabled()
        ) {
            return [];
        }

        if ($tableName === 'pages') {
            return array_values(
                array_filter(
                    $recordUids,
                    static fn (int $uid): bool => isset($closedPageUids[$uid]),
                ),
            );
        }

        $groupField = $GLOBALS['TCA'][$tableName]['ctrl']['enablecolumns']['fe_group'] ?? null;

        if (
            ($tableName === 'sys_file_metadata')
            || !is_string($groupField)
            || ($groupField === '')
        ) {
            return [];
        }

        try {
            return $this->findClosedRows(
                $tableName,
                $groupField,
                $recordUids,
                $closedPageUids,
            );
        } catch (Throwable $exception) {
            throw new AccessRestrictionException(
                'The closed records could not be determined.',
                1795000002,
                $exception,
            );
        }
    }

    /**
     * Returns the pages that close access by their own settings.
     *
     * @return array{array<int, true>, int[]} The closed pages and those among them that close their subpages
     */
    private function findClosingPages(): array
    {
        $queryBuilder = $this->createPageQueryBuilder();

        $rows = $queryBuilder
            ->select('uid', 'fe_group', 'extendToSubpages', 'doktype')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->and(
                        $queryBuilder->expr()->neq('fe_group', $queryBuilder->createNamedParameter('')),
                        $queryBuilder->expr()->neq('fe_group', $queryBuilder->createNamedParameter('0')),
                    ),
                    $queryBuilder->expr()->eq(
                        'doktype',
                        $queryBuilder->createNamedParameter(
                            PageRepository::DOKTYPE_BE_USER_SECTION,
                            Connection::PARAM_INT,
                        ),
                    ),
                ),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $closed    = [];
        $extending = [];

        foreach ($rows as $row) {
            $uid             = (int) $row['uid'];
            $isBackendOnly   = ((int) $row['doktype']) === PageRepository::DOKTYPE_BE_USER_SECTION;
            $isRestricted    = $this->isRestricted((string) $row['fe_group']);
            $extendsSubpages = ((int) $row['extendToSubpages']) === 1;

            if (
                !$isBackendOnly
                && !$isRestricted
            ) {
                continue;
            }

            $closed[$uid] = true;

            if (
                $isBackendOnly
                || $extendsSubpages
            ) {
                $extending[] = $uid;
            }
        }

        return [$closed, $extending];
    }

    /**
     * Adds everything below the pages that close their subpages.
     *
     * @param array<int, true> $closed    The closed pages
     * @param int[]            $extending The pages that close their subpages
     *
     * @return array<int, true> The closed pages with the descendants
     */
    private function addDescendants(array $closed, array $extending): array
    {
        $visited = [];
        $level   = $extending;

        while ($level !== []) {
            foreach ($level as $uid) {
                $visited[$uid] = true;
            }

            $nextLevel = [];

            foreach (array_chunk($level, Constants::IN_LIST_BLOCK_SIZE) as $block) {
                foreach ($this->findPageUidsByField('pid', $block) as $childUid) {
                    $closed[$childUid] = true;

                    if (!isset($visited[$childUid])) {
                        $nextLevel[$childUid] = $childUid;
                    }
                }
            }

            $level = array_values($nextLevel);
        }

        return $closed;
    }

    /**
     * Adds the translations of the closed pages, because access is decided on the page
     * of the default language.
     *
     * @param array<int, true> $closed The closed pages
     *
     * @return array<int, true> The closed pages with their translations
     */
    private function addTranslations(array $closed): array
    {
        foreach (array_chunk(array_keys($closed), Constants::IN_LIST_BLOCK_SIZE) as $block) {
            foreach ($this->findPageUidsByField('l10n_parent', $block) as $translationUid) {
                $closed[$translationUid] = true;
            }
        }

        return $closed;
    }

    /**
     * Returns the live pages whose field holds one of the given page UIDs.
     *
     * @param string $field  The field to match, "pid" or "l10n_parent"
     * @param int[]  $values The page UIDs
     *
     * @return int[] The UIDs of the matching pages
     */
    private function findPageUidsByField(string $field, array $values): array
    {
        $queryBuilder = $this->createPageQueryBuilder();

        $uids = $queryBuilder
            ->select('uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->in(
                    $field,
                    $queryBuilder->quoteArrayBasedValueListToIntegerList($values),
                ),
            )
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map(
            static fn (int|string $uid): int => (int) $uid,
            $uids,
        );
    }

    /**
     * Creates a query builder for the live pages, whatever their visibility is.
     *
     * @return QueryBuilder The query builder
     */
    private function createPageQueryBuilder(): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');

        $queryBuilder
            ->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, 0));

        return $queryBuilder;
    }

    /**
     * Decides the rows of a table that has a frontend group column.
     *
     * @param string           $tableName      The table of the records
     * @param string           $groupField     The frontend group column of the table
     * @param int[]            $recordUids     The records to decide
     * @param array<int, true> $closedPageUids The closed pages
     *
     * @return int[] The closed records
     */
    private function findClosedRows(
        string $tableName,
        string $groupField,
        array $recordUids,
        array $closedPageUids,
    ): array {
        $parentField = $GLOBALS['TCA'][$tableName]['ctrl']['transOrigPointerField'] ?? null;
        $fields      = ['uid', 'pid', $groupField];

        if (
            is_string($parentField)
            && ($parentField !== '')
        ) {
            $fields[] = $parentField;
        } else {
            $parentField = null;
        }

        $closed = [];

        foreach (array_chunk($recordUids, Constants::IN_LIST_BLOCK_SIZE) as $block) {
            $rows    = $this->findRows($tableName, $fields, $block);
            $parents = [];

            if ($parentField !== null) {
                foreach ($rows as $row) {
                    $parentUid = (int) $row[$parentField];

                    if ($parentUid > 0) {
                        $parents[$parentUid] = $parentUid;
                    }
                }
            }

            $restrictedParents = [];

            foreach ($this->findRows($tableName, ['uid', $groupField], array_values($parents)) as $parent) {
                if ($this->isRestricted((string) $parent[$groupField])) {
                    $restrictedParents[(int) $parent['uid']] = true;
                }
            }

            foreach ($rows as $row) {
                if (
                    $this->isRestricted((string) $row[$groupField])
                    || (($parentField !== null) && isset($restrictedParents[(int) $row[$parentField]]))
                    || (($tableName === 'tt_content') && isset($closedPageUids[(int) $row['pid']]))
                ) {
                    $closed[] = (int) $row['uid'];
                }
            }
        }

        return $closed;
    }

    /**
     * Reads records by UID, hidden, expired and deleted ones included.
     *
     * @param string   $tableName  The table of the records
     * @param string[] $fields     The fields to read
     * @param int[]    $recordUids The records to read
     *
     * @return array<int, array<string, int|string|null>> The rows
     */
    private function findRows(string $tableName, array $fields, array $recordUids): array
    {
        if ($recordUids === []) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($tableName);

        $queryBuilder
            ->getRestrictions()
            ->removeAll();

        /** @var array<int, array<string, int|string|null>> $rows */
        $rows = $queryBuilder
            ->select(...$fields)
            ->from($tableName)
            ->where(
                $queryBuilder->expr()->in(
                    'uid',
                    $queryBuilder->quoteArrayBasedValueListToIntegerList($recordUids),
                ),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        return $rows;
    }

    /**
     * Tells whether a frontend group assignment excludes a visitor who is not logged in.
     * The value is judged like the core does, without trimming the list entries.
     *
     * @param string $groups The comma separated group list
     *
     * @return bool TRUE if only logged in visitors have access
     */
    private function isRestricted(string $groups): bool
    {
        if (
            ($groups === '')
            || ($groups === '0')
        ) {
            return false;
        }

        return array_intersect(explode(',', $groups), self::ANONYMOUS_GROUPS) === [];
    }
}
