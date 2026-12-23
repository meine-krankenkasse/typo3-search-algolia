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
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Utility\PublicationWindow;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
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
use function array_diff;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_replace_recursive;
use function array_unique;
use function array_values;
use function explode;
use function in_array;
use function is_array;
use function is_string;

/**
 * Decides from the database which records an anonymous frontend visitor cannot see, and asks
 * the listeners of a site which content elements it keeps out of the index.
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
     * The key of the extension configuration that lets restricted records into the index.
     */
    private const string OPTION = 'excludeRestrictedContent';

    /**
     * The group values that grant access to a visitor who is not logged in, the empty
     * assignment and "Hide at login".
     */
    private const array ANONYMOUS_GROUPS = ['0', '-1'];

    /**
     * The field that a container extension fills with the UID of the container of a content
     * element.
     */
    private const string CONTAINER_PARENT_FIELD = 'tx_container_parent';

    /**
     * The number of parents that are followed from a content element. A chain that is longer
     * cannot be judged, so the elements below it count as closed. That is also what ends a
     * ring of parents.
     */
    private const int MAX_PARENT_DEPTH = 20;

    /**
     * Initializes the policy.
     *
     * @param ConnectionPool            $connectionPool         The database connection pool
     * @param ExtensionConfiguration    $extensionConfiguration The configuration of the extensions
     * @param EventDispatcherInterface  $eventDispatcher        The dispatcher that lets a site decide per content element
     * @param ListenerProviderInterface $listenerProvider       The provider that knows whether a site does so
     */
    public function __construct(
        private ConnectionPool $connectionPool,
        private ExtensionConfiguration $extensionConfiguration,
        private EventDispatcherInterface $eventDispatcher,
        private ListenerProviderInterface $listenerProvider,
    ) {
    }

    /**
     * Tells whether any records are kept out of the search index, because they are
     * restricted or because a listener decides about content elements.
     *
     * @return bool FALSE only if the option is configured as zero or false and no listener is registered
     */
    #[Override]
    public function isEnabled(): bool
    {
        return $this->excludesRestrictedRecords()
            || $this->hasContentElementListener();
    }

    /**
     * Tells whether a listener decides which content elements are in the index.
     *
     * @return bool TRUE if a listener of BeforeContentElementIndexedEvent is registered
     */
    #[Override]
    public function hasContentElementListener(): bool
    {
        $listeners = $this->listenerProvider
            ->getListenersForEvent(new BeforeContentElementIndexedEvent([]));

        try {
            foreach ($listeners as $ignored) {
                return true;
            }
        } catch (Throwable) {
            // The loop builds the listener. One that cannot be built is registered all the
            // same, and the dispatch reports its failure.
            return true;
        }

        return false;
    }

    /**
     * Tells whether the records an anonymous visitor cannot see are kept out of the index.
     *
     * @return bool FALSE only if the option is configured as zero or false
     */
    private function excludesRestrictedRecords(): bool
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
     * @return array<int, true> The closed pages as keys, empty while restricted records are indexed
     *
     * @throws AccessRestrictionException If the pages cannot be read
     */
    #[Override]
    public function findClosedPageUids(): array
    {
        if (!$this->excludesRestrictedRecords()) {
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
     * Returns those of the given records an anonymous visitor cannot see, and the content
     * elements that a listener excludes.
     *
     * A record is closed by its own frontend groups or by those of its default language
     * record. A content element is closed on a closed page as well, and inside a restricted
     * parent, which is a container or a record that holds it by an inline relation. A page
     * that holds it is closed by the pages above it as well. Files are never closed. A
     * listener is asked about each content element that is visible and not closed already,
     * also while restricted records are indexed.
     *
     * @param string           $tableName      The table of the records
     * @param int[]            $recordUids     The records to decide
     * @param array<int, true> $closedPageUids The result of findClosedPageUids()
     *
     * @return int[] The closed records, empty while the policy is disabled
     *
     * @throws AccessRestrictionException If the records cannot be read or a listener fails
     */
    #[Override]
    public function findClosedRecordUids(
        string $tableName,
        array $recordUids,
        array $closedPageUids,
    ): array {
        if ($recordUids === []) {
            return [];
        }

        $closed = $this->excludesRestrictedRecords()
            ? $this->findRestrictedRecordUids($tableName, $recordUids, $closedPageUids)
            : [];

        if (
            ($tableName !== 'tt_content')
            || !$this->hasContentElementListener()
        ) {
            return $closed;
        }

        return [
            ...$closed,
            ...$this->findExcludedContentUids($recordUids, $closed),
        ];
    }

    /**
     * Returns those of the given content elements that a listener excludes.
     *
     * No listener is asked about an element that is deleted, hidden or outside of its
     * publication window, because the indexers reject it anyway.
     *
     * @param int[] $contentUids The content elements to decide
     * @param int[] $closed      Those of them that are closed already, for which no listener is asked
     *
     * @return int[] The excluded content elements
     *
     * @throws AccessRestrictionException If the content elements cannot be read or a listener fails
     */
    private function findExcludedContentUids(
        array $contentUids,
        array $closed,
    ): array {
        $excluded  = [];
        $invisible = [];
        $undecided = array_diff($contentUids, $closed);

        try {
            foreach (array_chunk($undecided, Constants::IN_LIST_BLOCK_SIZE) as $block) {
                $visibleRows = [];

                // Sorted out before a listener is asked, because one that fails ends the loop
                foreach ($this->findRows('tt_content', ['*'], $block) as $row) {
                    if (
                        ((int) $row['deleted'] === 1)
                        || PublicationWindow::isHiddenOrOutside($row)
                    ) {
                        $invisible[] = (int) $row['uid'];
                    } else {
                        $visibleRows[] = $row;
                    }
                }

                foreach ($visibleRows as $row) {
                    $event = new BeforeContentElementIndexedEvent($row);

                    try {
                        $this->eventDispatcher->dispatch($event);
                    } finally {
                        // An exclusion is final, also when a listener fails after it
                        if ($event->isExcluded()) {
                            $excluded[] = (int) $row['uid'];
                        }
                    }
                }
            }
        } catch (Throwable $exception) {
            throw new AccessRestrictionException(
                'It could not be determined which content elements a listener excludes.',
                1795000004,
                $exception,
                [...$closed, ...$excluded, ...$invisible],
            );
        }

        return $excluded;
    }

    /**
     * Returns those of the given records an anonymous visitor cannot see.
     *
     * @param string           $tableName      The table of the records
     * @param int[]            $recordUids     The records to decide
     * @param array<int, true> $closedPageUids The closed pages
     *
     * @return int[] The restricted records
     *
     * @throws AccessRestrictionException If the records cannot be read
     */
    private function findRestrictedRecordUids(
        string $tableName,
        array $recordUids,
        array $closedPageUids,
    ): array {
        if ($tableName === 'pages') {
            return array_values(
                array_filter(
                    $recordUids,
                    static fn (int $uid): bool => isset($closedPageUids[$uid]),
                ),
            );
        }

        $groupField = $this->findGroupField($tableName);

        if (
            ($tableName === 'sys_file_metadata')
            || ($groupField === null)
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
     * Returns the content elements that belong to the given records, directly or through a
     * container within a container.
     *
     * The given records are not part of the result, and each element is reported once, so a
     * ring of containers ends the search.
     *
     * @param string $tableName  The table of the records
     * @param int[]  $recordUids The records whose content is looked for
     *
     * @return int[] The contained content elements, empty while restricted records are indexed
     *
     * @throws AccessRestrictionException If the content elements cannot be read
     */
    #[Override]
    public function findContainedContentUids(
        string $tableName,
        array $recordUids,
    ): array {
        if (
            ($recordUids === [])
            || !$this->excludesRestrictedRecords()
        ) {
            return [];
        }

        try {
            $relations = $this->findContentParentRelations();
            $visited   = ($tableName === 'tt_content') ? array_flip($recordUids) : [];
            $contained = [];
            $level     = [[$tableName, $recordUids]];

            while ($level !== []) {
                $nextLevel = [];

                foreach ($level as [$parentTable, $parentUids]) {
                    foreach ($relations as [$relationTable, $field, , $tableField]) {
                        if ($relationTable !== $parentTable) {
                            continue;
                        }

                        $found = [];

                        foreach (array_chunk($parentUids, Constants::IN_LIST_BLOCK_SIZE) as $block) {
                            foreach ($this->findContentUidsByField($field, $block, $tableField, $parentTable) as $uid) {
                                if (!isset($visited[$uid])) {
                                    $visited[$uid] = true;
                                    $contained[]   = $uid;
                                    $found[]       = $uid;
                                }
                            }
                        }

                        if ($found !== []) {
                            $nextLevel[] = ['tt_content', $found];
                        }
                    }
                }

                $level = $nextLevel;
            }

            return $contained;
        } catch (Throwable $exception) {
            throw new AccessRestrictionException(
                'The contained content elements could not be determined.',
                1795000003,
                $exception,
            );
        }
    }

    /**
     * Returns the live content elements whose field holds one of the given UIDs, hidden and
     * expired ones included.
     *
     * @param string $field       The field of the content table
     * @param int[]  $values      The UIDs of the parent records
     * @param string $tableField  The field that has to name the table of the parent, none if empty
     * @param string $parentTable The table of the parent records
     *
     * @return int[] The UIDs of the content elements
     */
    private function findContentUidsByField(
        string $field,
        array $values,
        string $tableField,
        string $parentTable,
    ): array {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');

        $queryBuilder
            ->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, 0));

        $constraints = [
            $queryBuilder->expr()->in(
                $field,
                $queryBuilder->quoteArrayBasedValueListToIntegerList($values),
            ),
        ];

        if ($tableField !== '') {
            $constraints[] = $queryBuilder->expr()->eq(
                $tableField,
                $queryBuilder->createNamedParameter($parentTable),
            );
        }

        $uids = $queryBuilder
            ->select('uid')
            ->from('tt_content')
            ->where(...$constraints)
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map(
            static fn (int|string $uid): int => (int) $uid,
            $uids,
        );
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
     * @param int              $depth          The number of parents that were followed to reach these records
     *
     * @return int[] The closed records
     */
    private function findClosedRows(
        string $tableName,
        string $groupField,
        array $recordUids,
        array $closedPageUids,
        int $depth = 0,
    ): array {
        $parentField = $GLOBALS['TCA'][$tableName]['ctrl']['transOrigPointerField'] ?? null;
        $fields      = ['uid', 'pid', $groupField];
        $relations   = ($tableName === 'tt_content') ? $this->findContentParentRelations() : [];

        if (
            is_string($parentField)
            && ($parentField !== '')
        ) {
            $fields[] = $parentField;
        } else {
            $parentField = null;
        }

        foreach ($relations as [, $relationField, , $tableField]) {
            $fields[] = $relationField;

            if ($tableField !== '') {
                $fields[] = $tableField;
            }
        }

        $fields = array_values(array_unique($fields));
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

            $closedByParent = $this->findRowsOfClosedParents(
                $relations,
                $rows,
                $closedPageUids,
                $depth,
            );

            foreach ($rows as $row) {
                if (
                    $this->isRestricted((string) $row[$groupField])
                    || (($parentField !== null) && isset($restrictedParents[(int) $row[$parentField]]))
                    || (($tableName === 'tt_content') && isset($closedPageUids[(int) $row['pid']]))
                    || (($tableName === 'pages') && isset($closedPageUids[(int) $row['uid']]))
                    || isset($closedByParent[(int) $row['uid']])
                ) {
                    $closed[] = (int) $row['uid'];
                }
            }
        }

        return $closed;
    }

    /**
     * Returns the relations by which a content element belongs to a parent record, from the
     * TCA alone.
     *
     * A parent is the container of a container extension, which names it in the field
     * tx_container_parent, or a record of a table with a frontend group column that holds the
     * element by an inline relation, as a news record does. A relation without a foreign
     * field, such as a plain MM relation, names no parent in the element and is not read.
     *
     * @return list<array{string, string, string, string}> The table of the parent, the field of the content element that holds the UID of the parent, the frontend group column of the parent table, and the field of the content element that names the table of the parent, empty without one
     */
    private function findContentParentRelations(): array
    {
        $relations = [];

        if (isset($GLOBALS['TCA']['tt_content']['columns'][self::CONTAINER_PARENT_FIELD])) {
            $containerGroupField = $this->findGroupField('tt_content');

            if ($containerGroupField !== null) {
                $relations[] = ['tt_content', self::CONTAINER_PARENT_FIELD, $containerGroupField, ''];
            }
        }

        /** @var array<string, array<string, mixed>> $definitions */
        $definitions = $GLOBALS['TCA'] ?? [];

        foreach ($definitions as $parentTable => $definition) {
            $parentGroupField = $this->findGroupField((string) $parentTable);
            $columns          = $definition['columns'] ?? [];

            if (
                ($parentGroupField === null)
                || !is_array($columns)
            ) {
                continue;
            }

            foreach ($this->columnConfigurations($definition, $columns) as $config) {
                $foreignField = $config['foreign_field'] ?? '';
                $tableField   = $config['foreign_table_field'] ?? '';

                if (
                    (($config['type'] ?? '') !== 'inline')
                    || (($config['foreign_table'] ?? '') !== 'tt_content')
                    || !is_string($foreignField)
                    || !is_string($tableField)
                    || ($foreignField === '')
                ) {
                    continue;
                }

                // Several types can offer the same relation
                $relations[$parentTable . '.' . $foreignField . '.' . $tableField] = [
                    (string) $parentTable,
                    $foreignField,
                    $parentGroupField,
                    $tableField,
                ];
            }
        }

        return array_values($relations);
    }

    /**
     * Returns the configurations of the columns of a table, those a record type
     * overrides included.
     *
     * @param array<string, mixed>    $definition The TCA of the table
     * @param array<array-key, mixed> $columns    The columns of the table
     *
     * @return list<array<array-key, mixed>> The configurations
     */
    private function columnConfigurations(array $definition, array $columns): array
    {
        $configurations = [];

        foreach ($columns as $column) {
            $config = is_array($column) ? ($column['config'] ?? []) : [];

            if (is_array($config)) {
                $configurations[] = $config;
            }
        }

        $types = $definition['types'] ?? [];

        foreach (is_array($types) ? $types : [] as $type) {
            $overrides = is_array($type) ? ($type['columnsOverrides'] ?? []) : [];

            foreach (is_array($overrides) ? $overrides : [] as $name => $override) {
                $config = is_array($override) ? ($override['config'] ?? []) : [];
                $column = $columns[$name] ?? [];
                $base   = is_array($column) ? ($column['config'] ?? []) : [];

                if (
                    is_array($config)
                    && is_array($base)
                ) {
                    $configurations[] = array_replace_recursive($base, $config);
                }
            }
        }

        return $configurations;
    }

    /**
     * Returns the frontend group column of a table from its TCA.
     *
     * @param string $tableName The table
     *
     * @return string|null The column, none for a table without one
     */
    private function findGroupField(string $tableName): ?string
    {
        $groupField = $GLOBALS['TCA'][$tableName]['ctrl']['enablecolumns']['fe_group'] ?? null;

        return is_string($groupField) ? $groupField : null;
    }

    /**
     * Returns those of the given content elements whose parent record is restricted.
     *
     * The parent is judged by the restriction rules alone, no listener is asked about it. A
     * container inside a restricted container is restricted as well. A chain of parents
     * longer than the depth limit cannot be judged, so the elements below it are closed,
     * which also ends a ring of parents.
     *
     * @param list<array{string, string, string, string}>      $relations      The parent relations of the content table
     * @param array<int, array<string, int|float|string|null>> $rows           The content elements with the fields of the relations
     * @param array<int, true>                                 $closedPageUids The closed pages
     * @param int                                              $depth          The number of parents that were followed to reach these rows
     *
     * @return array<int, true> The closed content elements as keys
     */
    private function findRowsOfClosedParents(
        array $relations,
        array $rows,
        array $closedPageUids,
        int $depth,
    ): array {
        if ($relations === []) {
            return [];
        }

        $closed = [];

        foreach ($relations as [$parentTable, $field, $parentGroupField, $tableField]) {
            // The UID of the parent by the UID of the content element
            $parentUids = [];

            foreach ($rows as $row) {
                $parentUid = (int) ($row[$field] ?? 0);

                if (
                    ($parentUid > 0)
                    && (($tableField === '') || ($row[$tableField] === $parentTable))
                ) {
                    $parentUids[(int) $row['uid']] = $parentUid;
                }
            }

            if ($parentUids === []) {
                continue;
            }

            // Nothing may become public while the access cannot be judged
            if ($depth >= self::MAX_PARENT_DEPTH) {
                foreach (array_keys($parentUids) as $uid) {
                    $closed[$uid] = true;
                }

                continue;
            }

            $closedParents = array_flip(
                $this->findClosedRows(
                    $parentTable,
                    $parentGroupField,
                    array_values(array_unique($parentUids)),
                    $closedPageUids,
                    $depth + 1,
                ),
            );

            foreach ($parentUids as $uid => $parentUid) {
                if (isset($closedParents[$parentUid])) {
                    $closed[$uid] = true;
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
     * @return array<int, array<string, int|float|string|null>> The rows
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

        /** @var array<int, array<string, int|float|string|null>> $rows */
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
