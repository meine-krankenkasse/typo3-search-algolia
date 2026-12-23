<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Repository;

use Doctrine\DBAL\ArrayParameterType;
use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

use function array_chunk;
use function array_map;
use function in_array;
use function intval;
use function is_array;
use function strtolower;

/**
 * Repository for accessing file information and usages in the TYPO3 database.
 *
 * This repository provides methods for retrieving file-related data from the
 * TYPO3 database. It offers specialized methods for:
 * - Retrieving metadata like filename, path, and MIME type/extension
 * - Finding where files are used within content elements (tt_content)
 *
 * The repository uses direct database queries via TYPO3's ConnectionPool for
 * optimal performance when retrieving file and reference data.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
readonly class FileRepository
{
    /**
     * Initializes the repository with the database connection pool.
     *
     * This constructor injects the TYPO3 connection pool that is used
     * throughout the repository for database operations. The connection
     * pool provides access to the database connections for different tables.
     *
     * @param ConnectionPool $connectionPool The TYPO3 database connection pool
     */
    public function __construct(
        private ConnectionPool $connectionPool,
    ) {
    }

    /**
     * Retrieves file information (name, path, type) for a given metadata UID.
     *
     * This method fetches file metadata (sys_file record) based on a given
     * sys_file_metadata UID. It returns the filename, the directory path,
     * and the file type (MIME type or extension).
     *
     * This information is primarily used for displaying file details in the
     * backend module's indexing queue statistics.
     *
     * @param int $metadataUid The unique identifier of the sys_file_metadata record
     *
     * @return array<string, string> An associative array containing 'name', 'path', and 'type'
     */
    public function findInfo(int $metadataUid): array
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('sys_file');

        $file = $queryBuilder
            ->select(
                'f.name',
                'f.identifier',
                'f.extension',
                'f.mime_type',
            )
            ->from(
                'sys_file',
                'f',
            )
            ->join(
                'f',
                'sys_file_metadata',
                'm',
                'm.file = f.uid',
            )
            ->where(
                $queryBuilder->expr()->eq(
                    'm.uid',
                    $queryBuilder->createNamedParameter(
                        $metadataUid,
                        Connection::PARAM_INT,
                    ),
                ),
            )
            ->executeQuery()
            ->fetchAssociative();

        if (!is_array($file)) {
            return [];
        }

        return [
            'name' => (string) $file['name'],
            'path' => PathUtility::dirname((string) $file['identifier']),
            'type' => (string) ($file['mime_type'] ?? $file['extension']),
        ];
    }

    /**
     * Retrieves usages of a file in content elements (tt_content).
     *
     * This method finds all content elements (tt_content records) that reference
     * the file associated with the given sys_file_metadata UID. It searches
     * the sys_file_reference table for matching references.
     *
     * This information is used for displaying file usage details in the
     * backend module's indexing queue statistics.
     *
     * @param int $metadataUid The unique identifier of the sys_file_metadata record
     *
     * @return array<int, array<string, int|string>> A list of associative arrays, each containing the 'uid' of a content element
     */
    public function findUsages(int $metadataUid): array
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('sys_file_reference');

        return $queryBuilder
            ->distinct()
            ->select(
                'c.uid',
            )
            ->from(
                'sys_file_reference',
                'r',
            )
            ->join(
                'r',
                'sys_file_metadata',
                'm',
                'r.uid_local = m.file',
            )
            ->join(
                'r',
                'tt_content',
                'c',
                'r.uid_foreign = c.uid',
            )
            ->where(
                $queryBuilder->expr()->eq(
                    'm.uid',
                    $queryBuilder->createNamedParameter(
                        $metadataUid,
                        Connection::PARAM_INT,
                    ),
                ),
                $queryBuilder->expr()->eq(
                    'r.tablenames',
                    $queryBuilder->createNamedParameter('tt_content'),
                ),
                $queryBuilder->expr()->eq(
                    'r.deleted',
                    $queryBuilder->createNamedParameter(
                        0,
                        Connection::PARAM_INT,
                    ),
                ),
                $queryBuilder->expr()->eq(
                    'c.deleted',
                    $queryBuilder->createNamedParameter(
                        0,
                        Connection::PARAM_INT,
                    ),
                ),
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Retrieves the file UID associated with the given metadata UID.
     *
     * This method performs a database query to find the file UID from the table
     * 'sys_file_metadata' where the UID matches the provided metadata UID. If a
     * match is found, the corresponding file UID is returned; otherwise, false
     * is returned.
     *
     * @param int $metadataUid The UID of the metadata record to query
     *
     * @return int|false The UID of the associated file or false if no match is found
     */
    public function getFileUidByMetadataUid(int $metadataUid): int|false
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('sys_file_metadata');

        $result = $queryBuilder
            ->select('file')
            ->from('sys_file_metadata')
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter(
                        $metadataUid,
                        Connection::PARAM_INT,
                    ),
                ),
            )
            ->executeQuery()
            ->fetchOne();

        return $result !== false ? ((int) $result) : false;
    }

    /**
     * Checks if a specific file has a reference in the given table and foreign UIDs.
     *
     * This method queries the `sys_file_reference` table to determine if a file,
     * identified by its UID, is referenced in the specified table using the array
     * of foreign UIDs provided.
     *
     * @param int    $fileUid     The UID of the file to check
     * @param string $tableName   The name of the table where the reference is searched
     * @param int[]  $foreignUids An array of foreign UIDs to check against
     *
     * @return bool Returns true if a file reference exists, false otherwise
     */
    public function hasFileReference(int $fileUid, string $tableName, array $foreignUids): bool
    {
        if ($foreignUids === []) {
            return false;
        }

        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('sys_file_reference');

        $matchingRecord = $queryBuilder
            ->select('uid_foreign')
            ->from('sys_file_reference')
            ->where(
                $queryBuilder->expr()->eq(
                    'tablenames',
                    $queryBuilder->createNamedParameter($tableName),
                ),
                $queryBuilder->expr()->eq(
                    'fieldname',
                    $queryBuilder->createNamedParameter('files'),
                ),
                $queryBuilder->expr()->eq(
                    'uid_local',
                    $queryBuilder->createNamedParameter(
                        $fileUid,
                        Connection::PARAM_INT,
                    ),
                ),
                $queryBuilder->expr()->in(
                    'uid_foreign',
                    $queryBuilder->createNamedParameter(
                        $foreignUids,
                        ArrayParameterType::INTEGER,
                    ),
                ),
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return $matchingRecord !== false;
    }

    /**
     * Returns the files that the given content elements show, embedded or linked.
     *
     * Links are taken from the reference index of TYPO3. Files marked as missing are left out.
     *
     * @param int[]    $contentUids       The content elements
     * @param string[] $allowedExtensions The file extensions to return, in lower case
     *
     * @return int[] The UIDs of the metadata in the default language, each file once
     */
    public function findMetadataUidsShownByContent(
        array $contentUids,
        array $allowedExtensions,
    ): array {
        $fileUids = [];

        foreach (array_chunk($contentUids, Constants::IN_LIST_BLOCK_SIZE) as $block) {
            foreach ([...$this->findEmbeddedFileUids($block), ...$this->findLinkedFileUids($block)] as $fileUid) {
                $fileUids[$fileUid] = $fileUid;
            }
        }

        $metadataUids = [];

        foreach (array_chunk($fileUids, Constants::IN_LIST_BLOCK_SIZE) as $block) {
            $queryBuilder = $this->connectionPool
                ->getQueryBuilderForTable('sys_file_metadata');

            $rows = $queryBuilder
                ->select('m.uid', 'f.extension')
                ->from('sys_file_metadata', 'm')
                ->join('m', 'sys_file', 'f', 'm.file = f.uid')
                ->where(
                    $queryBuilder->expr()->in(
                        'f.uid',
                        $queryBuilder->createNamedParameter($block, ArrayParameterType::INTEGER),
                    ),
                    $queryBuilder->expr()->eq('f.missing', 0),
                    $queryBuilder->expr()->eq('m.sys_language_uid', 0),
                    $queryBuilder->expr()->eq('m.t3ver_wsid', 0),
                )
                ->executeQuery()
                ->fetchAllAssociative();

            foreach ($rows as $row) {
                // The file index keeps the case of the file name
                if (in_array(strtolower((string) $row['extension']), $allowedExtensions, true)) {
                    $metadataUids[] = (int) $row['uid'];
                }
            }
        }

        return $metadataUids;
    }

    /**
     * Returns the files that the given content elements embed by a visible file reference.
     *
     * @param int[] $contentUids The content elements
     *
     * @return int[] The UIDs of the files
     */
    private function findEmbeddedFileUids(array $contentUids): array
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('sys_file_reference');

        $queryBuilder->getRestrictions()
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, 0));

        return array_map(
            intval(...),
            $queryBuilder
                ->select('uid_local')
                ->from('sys_file_reference')
                ->where(
                    $queryBuilder->expr()->eq(
                        'tablenames',
                        $queryBuilder->createNamedParameter('tt_content'),
                    ),
                    $queryBuilder->expr()->in(
                        'uid_foreign',
                        $queryBuilder->createNamedParameter($contentUids, ArrayParameterType::INTEGER),
                    ),
                )
                ->executeQuery()
                ->fetchFirstColumn(),
        );
    }

    /**
     * Returns the files that the given content elements link in a text or a link field.
     *
     * @param int[] $contentUids The content elements
     *
     * @return int[] The UIDs of the files
     */
    private function findLinkedFileUids(array $contentUids): array
    {
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('sys_refindex');

        return array_map(
            intval(...),
            $queryBuilder
                ->select('ref_uid')
                ->from('sys_refindex')
                ->where(
                    $queryBuilder->expr()->eq(
                        'tablename',
                        $queryBuilder->createNamedParameter('tt_content'),
                    ),
                    $queryBuilder->expr()->in(
                        'recuid',
                        $queryBuilder->createNamedParameter($contentUids, ArrayParameterType::INTEGER),
                    ),
                    $queryBuilder->expr()->eq(
                        'ref_table',
                        $queryBuilder->createNamedParameter('sys_file'),
                    ),
                )
                ->executeQuery()
                ->fetchFirstColumn(),
        );
    }
}
