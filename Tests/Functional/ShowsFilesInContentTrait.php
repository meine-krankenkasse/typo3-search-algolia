<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional;

use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use TYPO3\CMS\Core\Database\ReferenceIndex;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function dirname;
use function file_put_contents;

/**
 * Creates files in a real storage and shows them in content elements.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
trait ShowsFilesInContentTrait
{
    /**
     * Imports the pages, the content elements and the indexing services, and lets the file
     * indexing service index the files shown in the content.
     */
    private function importContentAndIncludeShownFiles(): void
    {
        foreach (
            [
                'pages',
                'tt_content',
                'tx_typo3searchalgolia_domain_model_searchengine',
                'tx_typo3searchalgolia_domain_model_indexingservice',
            ] as $table
        ) {
            $this->importCSVDataSet(__DIR__ . '/Fixtures/Database/' . $table . '.csv');
        }

        $this->includeShownFiles();
    }

    /**
     * Lets the file indexing service index the files shown in the content of the page tree, and
     * creates the storage of the files.
     */
    private function includeShownFiles(): void
    {
        $this->changeRecord(
            'tx_typo3searchalgolia_domain_model_indexingservice',
            4,
            [
                'include_shown_files' => 1,
                // The backend stores a selection of types although the field is not offered for files
                'content_element_types' => 'header,text',
            ],
        );

        // The tests of a class share the file system, and a folder collection takes every file
        GeneralUtility::rmdir($this->instancePath . '/fileadmin/docs', true);

        $this->get(StorageRepository::class)
            ->createLocalStorage('fileadmin', 'fileadmin', 'relative', '', true);
    }

    /**
     * Returns the file indexing service as it is stored.
     *
     * @return IndexingService The file indexing service
     */
    private function getFileIndexingService(): IndexingService
    {
        $indexingService = $this->get(IndexingServiceRepository::class)
            ->findAllByTableName('sys_file_metadata')
            ->getFirst();

        self::assertInstanceOf(IndexingService::class, $indexingService);

        return $indexingService;
    }

    /**
     * Creates a file in the storage.
     *
     * @param string $name The name of the file, with its folder if it is not in the root folder
     *
     * @return File The indexed file
     */
    private function createFile(string $name): File
    {
        GeneralUtility::mkdir_deep(dirname($this->instancePath . '/fileadmin/' . $name));
        file_put_contents($this->instancePath . '/fileadmin/' . $name, 'content');

        $file = $this->get(StorageRepository::class)
            ->getDefaultStorage()
            ?->getFile('/' . $name);

        self::assertInstanceOf(File::class, $file);

        return $file;
    }

    /**
     * Returns the UID of the metadata of a file.
     *
     * @param File $file The file
     *
     * @return int The UID of the metadata record
     */
    private function getMetadataUid(File $file): int
    {
        return (int) $file->getMetaData()->offsetGet('uid');
    }

    /**
     * Embeds a file in a record.
     *
     * @param File $file       The file
     * @param int  $foreignUid The record that shows the file
     */
    private function embedFile(
        File $file,
        int $foreignUid,
    ): void {
        $this->getConnectionPool()
            ->getConnectionForTable('sys_file_reference')
            ->insert(
                'sys_file_reference',
                [
                    'uid_local'   => $file->getUid(),
                    'uid_foreign' => $foreignUid,
                    'tablenames'  => 'tt_content',
                    'fieldname'   => 'media',
                ],
            );
    }

    /**
     * Links a file in the text of a content element.
     *
     * @param File $file       The file
     * @param int  $contentUid The content element
     */
    private function linkFile(
        File $file,
        int $contentUid,
    ): void {
        $this->changeRecord(
            'tt_content',
            $contentUid,
            ['bodytext' => '<p><a href="t3://file?uid=' . $file->getUid() . '">Download</a></p>'],
        );

        $this->get(ReferenceIndex::class)
            ->updateRefIndexTable('tt_content', $contentUid);
    }

    /**
     * Changes fields of a record without a save of the DataHandler.
     *
     * @param string                    $tableName The table of the record
     * @param int                       $recordUid The record
     * @param array<string, int|string> $fields    The new values
     */
    private function changeRecord(
        string $tableName,
        int $recordUid,
        array $fields,
    ): void {
        $this->getConnectionPool()
            ->getConnectionForTable($tableName)
            ->update($tableName, $fields, ['uid' => $recordUid]);
    }
}
