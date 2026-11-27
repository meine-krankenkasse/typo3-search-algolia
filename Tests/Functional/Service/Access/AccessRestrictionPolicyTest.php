<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Service\Access;

use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicy;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

use function array_keys;
use function sort;

/**
 * Functional tests for AccessRestrictionPolicy.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(AccessRestrictionPolicy::class)]
#[CoversClass(AccessRestrictionException::class)]
final class AccessRestrictionPolicyTest extends AbstractFunctionalTestCase
{
    /**
     * The policy as the container builds it.
     */
    private AccessRestrictionPolicyInterface $subject;

    /**
     * Imports the page and content fixtures.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_content.csv');

        $this->subject = $this->get(AccessRestrictionPolicyInterface::class);
    }

    /**
     * Tests that the policy is enabled while the option is not configured.
     */
    #[Test]
    public function isEnabledWithoutAConfiguredOption(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']);

        self::assertTrue($this->subject->isEnabled());
    }

    /**
     * Provides the option values and whether the policy is enabled with them.
     *
     * @return array<string, array{bool|int|string, bool}>
     */
    public static function optionValues(): array
    {
        return [
            'boolean false' => [false, false],
            'integer zero'  => [0, false],
            'string zero'   => ['0', false],
            'string one'    => ['1', true],
            'boolean true'  => [true, true],
            'empty string'  => ['', true],
            'other text'    => ['off', true],
        ];
    }

    /**
     * Tests that only an explicit zero or false disables the policy.
     */
    #[Test]
    #[DataProvider('optionValues')]
    public function isEnabledUnlessTheOptionIsZeroOrFalse(bool|int|string $value, bool $expected): void
    {
        $this->setOption($value);

        self::assertSame($expected, $this->subject->isEnabled());
    }

    /**
     * Tests which pages are closed: restricted ones, everything below a restricted page
     * that extends to its subpages or below a backend user section, across site roots,
     * and the translations of closed pages. Deleted pages and workspace versions close
     * nothing, and a ring in the page tree ends the walk.
     */
    #[Test]
    public function findClosedPageUidsReturnsThePagesAnAnonymousVisitorCannotOpen(): void
    {
        $closed = array_keys($this->subject->findClosedPageUids());
        sort($closed);

        self::assertSame([2, 4, 5, 6, 7, 8, 12, 15, 16, 18, 19, 21], $closed);
    }

    /**
     * Tests that content elements are closed by their own restriction, by the one of
     * their default language record, hidden or not, and by a closed page.
     */
    #[Test]
    public function findClosedRecordUidsJudgesContentElements(): void
    {
        $closed = $this->subject->findClosedRecordUids(
            'tt_content',
            [1, 2, 3, 4, 5, 6, 7],
            $this->subject->findClosedPageUids(),
        );
        sort($closed);

        self::assertSame([2, 3, 4, 5, 6], $closed);
    }

    /**
     * Tests that pages are closed when they are part of the closed page set.
     */
    #[Test]
    public function findClosedRecordUidsJudgesPagesByTheClosedPageSet(): void
    {
        self::assertSame(
            [2, 15],
            $this->subject->findClosedRecordUids('pages', [1, 2, 3, 15], [2 => true, 15 => true]),
        );
    }

    /**
     * Tests that a record of any table with a frontend group column is judged by its
     * own value and the one of its default language record, not by its page.
     */
    #[Test]
    public function findClosedRecordUidsJudgesAnyTableWithAFrontendGroupColumn(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_demo_item');
        $connection->executeStatement(
            'CREATE TABLE tx_demo_item (uid INTEGER PRIMARY KEY, pid INTEGER, fe_group VARCHAR(255), l10n_parent INTEGER, deleted INTEGER DEFAULT 0)',
        );

        foreach ([[1, 1, '', 0], [2, 1, '4', 0], [3, 1, '', 2], [4, 2, '', 0]] as [$uid, $pid, $group, $parent]) {
            $connection->insert(
                'tx_demo_item',
                ['uid' => $uid, 'pid' => $pid, 'fe_group' => $group, 'l10n_parent' => $parent],
            );
        }

        $GLOBALS['TCA']['tx_demo_item']['ctrl'] = [
            'delete'                => 'deleted',
            'transOrigPointerField' => 'l10n_parent',
            'enablecolumns'         => ['fe_group' => 'fe_group'],
        ];

        $closed = $this->subject->findClosedRecordUids('tx_demo_item', [1, 2, 3, 4], [2 => true]);
        sort($closed);

        self::assertSame([2, 3], $closed);
    }

    /**
     * Tests that files and tables without a frontend group column are never closed.
     */
    #[Test]
    public function findClosedRecordUidsNeverClosesFilesOrTablesWithoutTheColumn(): void
    {
        $GLOBALS['TCA']['sys_file_metadata']['ctrl']['enablecolumns']['fe_group'] = 'fe_groups';

        self::assertSame([], $this->subject->findClosedRecordUids('sys_file_metadata', [1], [1 => true]));
        self::assertSame([], $this->subject->findClosedRecordUids('sys_category', [1], [1 => true]));
    }

    /**
     * Tests that a disabled policy closes nothing.
     */
    #[Test]
    public function aDisabledPolicyClosesNothing(): void
    {
        $this->setOption('0');

        self::assertSame([], $this->subject->findClosedPageUids());
        self::assertSame([], $this->subject->findClosedRecordUids('tt_content', [2], [1 => true]));
    }

    /**
     * Tests that a failing database query is reported with the exception of the policy
     * and never as an open or closed record.
     */
    #[Test]
    public function aFailingQueryThrowsTheExceptionOfThePolicy(): void
    {
        $GLOBALS['TCA']['tx_missing_table']['ctrl'] = [
            'enablecolumns' => ['fe_group' => 'fe_group'],
        ];

        $this->expectException(AccessRestrictionException::class);

        $this->subject->findClosedRecordUids('tx_missing_table', [1], []);
    }

    /**
     * Sets the option of the extension configuration.
     *
     * @param bool|int|string $value The configured value
     */
    private function setOption(bool|int|string $value): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = $value;
    }
}
