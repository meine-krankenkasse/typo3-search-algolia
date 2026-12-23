<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Service;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\FileRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\ShownFileFinder;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\ShowsFilesInContentTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

use function array_keys;
use function sort;
use function time;

/**
 * Functional tests for ShownFileFinder.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(ShownFileFinder::class)]
#[CoversClass(FileRepository::class)]
final class ShownFileFinderTest extends AbstractFunctionalTestCase
{
    use ShowsFilesInContentTrait;

    /**
     * Imports the content elements and the file indexing service.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importContentAndIncludeShownFiles();
    }

    /**
     * Tests that embedded and linked files are found, each file once, and files with an
     * extension that is not allowed are not.
     */
    #[Test]
    public function embeddedAndLinkedFilesAreFound(): void
    {
        $embedded = $this->createFile('embedded.pdf');
        $linked   = $this->createFile('linked.PDF');
        $image    = $this->createFile('image.png');
        $this->createFile('unused.pdf');

        $this->embedFile($embedded, 1);
        $this->embedFile($embedded, 2);
        $this->embedFile($image, 2);
        $this->linkFile($linked, 3);

        $metadataUids = $this->findMetadataUids();
        sort($metadataUids);

        self::assertSame(
            [$this->getMetadataUid($embedded), $this->getMetadataUid($linked)],
            $metadataUids,
        );
    }

    /**
     * Tests that a file that only a closed content element links is not found.
     *
     * @param string     $field The field that closes the content element
     * @param int|string $value Its new value
     */
    #[Test]
    #[TestWith(['hidden', 1], 'hidden element')]
    #[TestWith(['fe_group', '1'], 'restricted element')]
    public function aFileLinkedInAClosedElementIsNotFound(string $field, int|string $value): void
    {
        $file = $this->createFile('linked.pdf');
        $this->linkFile($file, 3);

        self::assertSame([$this->getMetadataUid($file)], $this->findMetadataUids());

        $this->changeRecord('tt_content', 3, [$field => $value]);

        self::assertSame([], $this->findMetadataUids());
    }

    /**
     * Tests that a link to another record with the UID of a file does not count, and neither
     * does a file that a record of another table links.
     */
    #[Test]
    public function linksOfOtherRecordsAndToOtherRecordsDoNotCount(): void
    {
        $file       = $this->createFile('unused.pdf');
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_refindex');

        foreach ([['tt_content', 'pages'], ['pages', 'sys_file']] as $index => [$tableName, $referencedTable]) {
            $connection->insert(
                'sys_refindex',
                [
                    'hash'      => (string) $index,
                    'tablename' => $tableName,
                    'recuid'    => 1,
                    'ref_table' => $referencedTable,
                    'ref_uid'   => $file->getUid(),
                ],
            );
        }

        self::assertSame([], $this->findMetadataUids());
    }

    /**
     * Tests that a file is found by its live metadata in the default language only.
     */
    #[Test]
    public function onlyTheLiveMetadataOfTheDefaultLanguageIsFound(): void
    {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 1);

        $connection = $this->getConnectionPool()->getConnectionForTable('sys_file_metadata');
        $connection->insert('sys_file_metadata', ['file' => $file->getUid(), 'sys_language_uid' => 1]);
        $connection->insert('sys_file_metadata', ['file' => $file->getUid(), 't3ver_wsid' => 1]);

        self::assertSame([$this->getMetadataUid($file)], $this->findMetadataUids());
    }

    /**
     * Tests that nothing is found while the option of the indexing service is off.
     */
    #[Test]
    public function nothingIsFoundWhileTheOptionIsOff(): void
    {
        $this->embedFile($this->createFile('embedded.pdf'), 1);
        $this->changeRecord('tx_typo3searchalgolia_domain_model_indexingservice', 4, ['include_shown_files' => 0]);

        self::assertSame([], $this->findMetadataUids());
    }

    /**
     * Tests that only the content of the selected pages counts.
     */
    #[Test]
    public function onlyTheSelectedPagesCount(): void
    {
        $file = $this->createFile('embedded.pdf');

        $this->embedFile($file, 1);
        $this->embedFile($this->createFile('other.pdf'), 3);
        $this->changeRecord(
            'tx_typo3searchalgolia_domain_model_indexingservice',
            4,
            ['pages_recursive' => '', 'pages_single' => '2'],
        );

        self::assertSame([$this->getMetadataUid($file)], $this->findMetadataUids());
    }

    /**
     * Tests that a file on a page that cannot be reached is not found, whichever pages the
     * indexing service selects.
     *
     * @param string $pagesRecursive The pages that are selected with their subpages
     * @param string $pagesSingle    The pages that are selected on their own
     */
    #[Test]
    #[TestWith(['1', ''], 'page tree')]
    #[TestWith(['', ''], 'no selection')]
    #[TestWith(['', '3'], 'the page itself')]
    #[TestWith(['2', ''], 'the page that hides its subpages')]
    public function contentBelowAPageThatHidesItsSubpagesDoesNotCount(
        string $pagesRecursive,
        string $pagesSingle,
    ): void {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 3);
        $this->changeRecord(
            'tx_typo3searchalgolia_domain_model_indexingservice',
            4,
            ['pages_recursive' => $pagesRecursive, 'pages_single' => $pagesSingle],
        );

        self::assertSame([$this->getMetadataUid($file)], $this->findMetadataUids());

        $this->changeRecord('pages', 2, ['hidden' => 1, 'extendToSubpages' => 1]);

        self::assertSame([], $this->findMetadataUids());
    }

    /**
     * Tests that a file below a hidden page is found while that page does not extend its state
     * to the subpages, because visitors can still reach them.
     */
    #[Test]
    public function contentBelowAHiddenPageThatKeepsItsSubpagesCounts(): void
    {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 3);
        $this->changeRecord('pages', 2, ['hidden' => 1]);

        self::assertSame([$this->getMetadataUid($file)], $this->findMetadataUids());
    }

    /**
     * Tests that a file is not found when no visitor can see the place that shows it.
     *
     * @param string                    $tableName The table of the changed record
     * @param int                       $recordUid The changed record
     * @param array<string, int|string> $fields    The new values, times relative to now
     */
    #[Test]
    #[DataProvider('invisiblePlacesProvider')]
    public function aFileInAnInvisiblePlaceIsNotFound(
        string $tableName,
        int $recordUid,
        array $fields,
    ): void {
        $file = $this->createFile('embedded.pdf');
        $this->embedFile($file, 3);

        self::assertSame([$this->getMetadataUid($file)], $this->findMetadataUids());

        foreach (['starttime', 'endtime'] as $timeField) {
            if (isset($fields[$timeField])) {
                $fields[$timeField] = time() + (int) $fields[$timeField];
            }
        }

        $this->changeRecord($tableName, $recordUid, $fields);

        self::assertSame([], $this->findMetadataUids());
    }

    /**
     * Provides changes that take the content element, the file reference or the file out of sight.
     *
     * @return array<string, array{string, int, array<string, int|string>}>
     */
    public static function invisiblePlacesProvider(): array
    {
        return [
            'hidden element'                  => ['tt_content', 3, ['hidden' => 1]],
            'deleted element'                 => ['tt_content', 3, ['deleted' => 1]],
            'element that starts later'       => ['tt_content', 3, ['starttime' => 3600]],
            'element that has ended'          => ['tt_content', 3, ['endtime' => -3600]],
            'restricted element'              => ['tt_content', 3, ['fe_group' => '1']],
            'hidden page'                     => ['pages', 3, ['hidden' => 1]],
            'page excluded from the search'   => ['pages', 3, ['no_search' => 1]],
            'hidden file reference'           => ['sys_file_reference', 1, ['hidden' => 1]],
            'deleted file reference'          => ['sys_file_reference', 1, ['deleted' => 1]],
            'file reference in a workspace'   => ['sys_file_reference', 1, ['t3ver_wsid' => 1]],
            'file reference of another table' => ['sys_file_reference', 1, ['tablenames' => 'pages']],
            'file missing on the disk'        => ['sys_file', 1, ['missing' => 1]],
        ];
    }

    /**
     * Tests that the files of all content elements are found when there are more content
     * elements and files than one query takes.
     */
    #[Test]
    public function theFilesOfMoreContentThanOneQueryTakesAreFound(): void
    {
        $count = Constants::IN_LIST_BLOCK_SIZE + 1;
        $rows  = [];

        for ($uid = 1001; $uid < 1001 + $count; ++$uid) {
            $rows['tt_content'][]         = ['uid' => $uid, 'pid' => 2, 'CType' => 'text'];
            $rows['sys_file'][]           = ['uid' => $uid, 'storage' => 1, 'extension' => 'pdf'];
            $rows['sys_file_metadata'][]  = ['uid' => $uid, 'file' => $uid];
            $rows['sys_file_reference'][] = [
                'uid_local'   => $uid,
                'uid_foreign' => $uid,
                'tablenames'  => 'tt_content',
                'fieldname'   => 'media',
            ];
        }

        foreach ($rows as $tableName => $tableRows) {
            $this->getConnectionPool()
                ->getConnectionForTable($tableName)
                ->bulkInsert($tableName, $tableRows, array_keys($tableRows[0]));
        }

        self::assertCount($count, $this->findMetadataUids());
    }

    /**
     * Returns the files that the finder reports for the file indexing service.
     *
     * @return int[] The UIDs of the metadata records
     */
    private function findMetadataUids(): array
    {
        return $this->get(ShownFileFinder::class)
            ->findMetadataUids($this->getFileIndexingService());
    }
}
