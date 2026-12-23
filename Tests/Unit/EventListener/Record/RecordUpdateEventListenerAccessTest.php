<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\EventListener\Record;

use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\PageAccessCascadeInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandlerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordUpdateEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\Record\RecordUpdateEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepositoryInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\RecordRepositoryInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Utility\PublicationWindow;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_values;

/**
 * Unit tests for the access decisions of RecordUpdateEventListener.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(RecordUpdateEventListener::class)]
#[UsesClass(AccessRestrictionException::class)]
#[UsesClass(DataHandlerRecordUpdateEvent::class)]
#[UsesClass(PublicationWindow::class)]
final class RecordUpdateEventListenerAccessTest extends TestCase
{
    /**
     * The record handler that no test expects calls on, unless a test passes its own.
     */
    private Stub&RecordHandlerInterface $recordHandlerStub;

    /**
     * The record repository that no test expects calls on, unless a test passes its own.
     */
    private Stub&RecordRepositoryInterface $recordRepositoryStub;

    /**
     * The page repository that answers with the page record of the test.
     */
    private Stub&PageRepositoryInterface $pageRepositoryStub;

    /**
     * The cascade that no test expects calls on, unless a test passes its own.
     */
    private Stub&PageAccessCascadeInterface $cascadeStub;

    /**
     * The policy that is enabled.
     */
    private Stub&AccessRestrictionPolicyInterface $policyStub;

    /**
     * Creates the collaborators and the table configuration the listener reads.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->recordHandlerStub    = self::createStub(RecordHandlerInterface::class);
        $this->recordRepositoryStub = self::createStub(RecordRepositoryInterface::class);
        $this->pageRepositoryStub   = self::createStub(PageRepositoryInterface::class);
        $this->cascadeStub          = self::createStub(PageAccessCascadeInterface::class);
        $this->policyStub           = self::createStub(AccessRestrictionPolicyInterface::class);

        $this->policyStub->method('isEnabled')
            ->willReturn(true);
        $this->recordHandlerStub->method('getRecordRootPageId')
            ->willReturn(1);

        $GLOBALS['TCA']['pages']['ctrl']['enablecolumns']['disabled']      = 'hidden';
        $GLOBALS['TCA']['pages']['ctrl']['delete']                         = 'deleted';
        $GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['disabled'] = 'hidden';
        $GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group'] = 'fe_group';
        $GLOBALS['TCA']['tt_content']['ctrl']['delete']                    = 'deleted';
    }

    /**
     * Removes the table configuration and the instances that the test registered.
     */
    #[Override]
    protected function tearDown(): void
    {
        unset($GLOBALS['TCA']);

        GeneralUtility::purgeInstances();

        parent::tearDown();
    }

    /**
     * Tests that a page save that names a field of the access decides the tree of the page.
     */
    #[Test]
    public function aPageSaveNamingTheAccessDecidesTheTree(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $cascade = $this->createMock(PageAccessCascadeInterface::class);
        $cascade->expects(self::once())
            ->method('apply')
            ->with(42, 1);

        $this->createListener(cascade: $cascade)(new DataHandlerRecordUpdateEvent('pages', 42, ['fe_group' => '3']));
    }

    /**
     * Tests that a page save that names the extension of its state to the subpages or its
     * page type decides the tree of the page.
     *
     * @param array<string, int|string> $fields The fields of the save
     */
    #[Test]
    #[DataProvider('fieldsOfThePageAccessProvider')]
    public function aPageSaveNamingAFieldOfTheAccessDecidesTheTree(array $fields): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $cascade = $this->createMock(PageAccessCascadeInterface::class);
        $cascade->expects(self::once())
            ->method('apply')
            ->with(42, 1);

        $this->createListener(cascade: $cascade)(new DataHandlerRecordUpdateEvent('pages', 42, $fields));
    }

    /**
     * Provides the fields that change the access to a page besides the frontend group.
     *
     * @return array<string, array{array<string, int|string>}>
     */
    public static function fieldsOfThePageAccessProvider(): array
    {
        return [
            'extension to the subpages' => [['extendToSubpages' => 1]],
            'page type'                 => [['doktype' => 6]],
        ];
    }

    /**
     * Tests that a page save that names only unrelated fields leaves the tree alone.
     */
    #[Test]
    public function aPageSaveNamingOnlyOtherFieldsDecidesNoTree(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $cascade = $this->createMock(PageAccessCascadeInterface::class);
        $cascade->expects(self::never())
            ->method('apply');

        $this->createListener(cascade: $cascade)(new DataHandlerRecordUpdateEvent('pages', 42, ['title' => 'New']));
    }

    /**
     * Tests that a page save that names no field, the publish of a workspace change,
     * decides the tree.
     */
    #[Test]
    public function aPageSaveNamingNoFieldDecidesTheTree(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $cascade = $this->createMock(PageAccessCascadeInterface::class);
        $cascade->expects(self::once())
            ->method('apply')
            ->with(42, 1);

        $this->createListener(cascade: $cascade)(new DataHandlerRecordUpdateEvent('pages', 42));
    }

    /**
     * Tests that the translations of a saved content element are decided with it.
     */
    #[Test]
    public function aContentElementSaveDecidesItsTranslations(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryStub->method('findTranslationUids')
            ->willReturn([8, 9]);

        $calls = [];

        $this->recordHandlerStub->method('updateRecordsInQueue')
            ->willReturnCallback(
                static function (int $root, string $table, array $uids, bool $remove) use (&$calls): void {
                    $calls[] = [$table, $uids, $remove];
                },
            );

        $this->createListener()(new DataHandlerRecordUpdateEvent('tt_content', 7));

        self::assertContains(['tt_content', [8, 9], false], $calls);
    }

    /**
     * Tests that the translations are decided although the saved default record is
     * hidden, because they may be closed or open because of it.
     */
    #[Test]
    public function aHiddenContentElementStillDecidesItsTranslations(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 1, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryStub->method('findTranslationUids')
            ->willReturn([8]);

        $recordHandler = $this->createMock(RecordHandlerInterface::class);
        $recordHandler->method('getRecordRootPageId')
            ->willReturn(1);
        $recordHandler->expects(self::once())
            ->method('updateRecordsInQueue')
            ->with(1, 'tt_content', [8], false);

        $this->createListener(recordHandler: $recordHandler)(new DataHandlerRecordUpdateEvent('tt_content', 7));
    }

    /**
     * Tests that the translations of a content element on a page that a hidden page above
     * it hides are removed and not queued.
     */
    #[Test]
    public function theTranslationsOfAContentElementBelowAHiddenPageAreRemoved(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0, 'pid' => 5]);
        $this->pageRepositoryStub->method('hasHidingAncestor')
            ->willReturn(true);
        $this->recordRepositoryStub->method('findTranslationUids')
            ->willReturn([8, 9]);

        $recordHandler = $this->createMock(RecordHandlerInterface::class);
        $recordHandler->method('getRecordRootPageId')
            ->willReturn(1);
        $recordHandler->expects(self::never())
            ->method('updateRecordsInQueue');

        $removed = [];

        $recordHandler->method('removeRecords')
            ->willReturnCallback(
                static function (int $root, string $table, array $uids) use (&$removed): void {
                    $removed[] = [$table, $uids];
                },
            );

        $this->createListener(recordHandler: $recordHandler)(new DataHandlerRecordUpdateEvent('tt_content', 7));

        self::assertContains(['tt_content', [8, 9]], $removed);
    }

    /**
     * Tests that a save that names the frontend groups of a record decides the content
     * elements inside it, those of its translations included, because the restriction
     * of the record applies to them too.
     */
    #[Test]
    public function aSaveNamingTheFrontendGroupsDecidesTheContentInsideTheRecord(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryStub->method('findTranslationUids')
            ->willReturn([8]);

        $policy = $this->createMock(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->expects(self::once())
            ->method('findContainedContentUids')
            ->with('tt_content', [7, 8])
            ->willReturn([11, 12]);

        $calls = [];

        $this->recordHandlerStub->method('updateRecordsInQueue')
            ->willReturnCallback(
                static function (int $root, string $table, array $uids, bool $remove) use (&$calls): void {
                    $calls[] = [$table, $uids, $remove];
                },
            );

        $this->createListener(policy: $policy)(
            new DataHandlerRecordUpdateEvent('tt_content', 7, ['fe_group' => '3']),
        );

        self::assertContains(['tt_content', [11, 12], false], $calls);
    }

    /**
     * Tests that a save that names no field, as the publish of a workspace change does,
     * decides the content inside the record as well.
     */
    #[Test]
    public function aSaveNamingNoFieldDecidesTheContentInsideTheRecord(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $policy = $this->createMock(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->expects(self::once())
            ->method('findContainedContentUids')
            ->with('tt_content', [7])
            ->willReturn([11]);

        $calls = [];

        $this->recordHandlerStub->method('updateRecordsInQueue')
            ->willReturnCallback(
                static function (int $root, string $table, array $uids, bool $remove) use (&$calls): void {
                    $calls[] = [$table, $uids, $remove];
                },
            );

        $this->createListener(policy: $policy)(
            new DataHandlerRecordUpdateEvent('tt_content', 7),
        );

        self::assertContains(['tt_content', [11], false], $calls);
    }

    /**
     * Tests that a table whose frontend group column has another name decides the content
     * inside the record when the save names that column, and not when it names a column
     * called fe_group.
     */
    #[Test]
    public function aSaveNamingTheGroupColumnOfTheTableDecidesTheContentInsideTheRecord(): void
    {
        $GLOBALS['TCA']['tx_demo_item']['ctrl']['enablecolumns']['fe_group'] = 'access_groups';
        $GLOBALS['TCA']['tx_demo_item']['ctrl']['delete']                    = 'deleted';

        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $asked = [];

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->method('findContainedContentUids')
            ->willReturnCallback(
                static function (string $table, array $uids) use (&$asked): array {
                    $asked[] = [$table, $uids];

                    return [];
                },
            );

        $listener = $this->createListener(policy: $policy);

        $listener(new DataHandlerRecordUpdateEvent('tx_demo_item', 7, ['access_groups' => '3']));
        $listener(new DataHandlerRecordUpdateEvent('tx_demo_item', 8, ['fe_group' => '3']));

        self::assertSame([['tx_demo_item', [7]]], $asked);
    }

    /**
     * Tests that a save that names only other fields decides no content inside the record.
     */
    #[Test]
    public function aSaveNamingOnlyOtherFieldsDecidesNoContentInsideTheRecord(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $policy = $this->createMock(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->expects(self::never())
            ->method('findContainedContentUids');

        $this->createListener(policy: $policy)(
            new DataHandlerRecordUpdateEvent('tt_content', 7, ['header' => 'Other']),
        );
    }

    /**
     * Tests that the content inside a record on a page that a hidden page above it hides
     * is removed and not queued.
     */
    #[Test]
    public function theContentInsideARecordBelowAHiddenPageIsRemoved(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0, 'pid' => 5]);
        $this->pageRepositoryStub->method('hasHidingAncestor')
            ->willReturn(true);

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->method('findContainedContentUids')
            ->willReturn([11, 12]);

        $recordHandler = $this->createMock(RecordHandlerInterface::class);
        $recordHandler->method('getRecordRootPageId')
            ->willReturn(1);
        $recordHandler->expects(self::never())
            ->method('updateRecordsInQueue');

        $removed = [];

        $recordHandler->method('removeRecords')
            ->willReturnCallback(
                static function (int $root, string $table, array $uids) use (&$removed): void {
                    $removed[] = [$table, $uids];
                },
            );

        $this->createListener(recordHandler: $recordHandler, policy: $policy)(
            new DataHandlerRecordUpdateEvent('tt_content', 7, ['fe_group' => '3']),
        );

        self::assertContains(['tt_content', [11, 12]], $removed);
    }

    /**
     * Tests that a lookup of the content inside a record that fails does not abort the
     * save, so the page of the element is still decided, and that the failure is logged.
     */
    #[Test]
    public function aFailingLookupOfTheContentInsideARecordDoesNotAbortTheSave(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryStub->method('findPid')
            ->willReturn(5);

        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->method('findContainedContentUids')
            ->willThrowException(new AccessRestrictionException('The content could not be read.'));

        $recordHandler = $this->createMock(RecordHandlerInterface::class);
        $recordHandler->method('getRecordRootPageId')
            ->willReturn(1);
        $recordHandler->expects(self::once())
            ->method('processPageOfContentElement')
            ->with(1, 5);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error');

        $this->createListener(recordHandler: $recordHandler, policy: $policy, logger: $logger)(
            new DataHandlerRecordUpdateEvent('tt_content', 7, ['fe_group' => '3']),
        );
    }

    /**
     * Tests that nothing about access is decided while the policy is disabled.
     */
    #[Test]
    public function nothingIsDecidedWhileThePolicyIsDisabled(): void
    {
        $policy = $this->createMock(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(false);
        $policy->expects(self::never())
            ->method('findContainedContentUids');

        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $recordRepository = $this->createMock(RecordRepositoryInterface::class);
        $recordRepository->expects(self::never())
            ->method('findTranslationUids');

        $cascade = $this->createMock(PageAccessCascadeInterface::class);
        $cascade->expects(self::never())
            ->method('apply');

        $listener = $this->createListener(
            cascade: $cascade,
            recordRepository: $recordRepository,
            policy: $policy,
        );

        $listener(new DataHandlerRecordUpdateEvent('tt_content', 7));
        $listener(new DataHandlerRecordUpdateEvent('pages', 42));
    }

    /**
     * Tests that a table without a frontend group column has no translations and no content decided.
     */
    #[Test]
    public function aTableWithoutAFrontendGroupColumnDecidesNoTranslations(): void
    {
        unset($GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group']);

        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $recordRepository = $this->createMock(RecordRepositoryInterface::class);
        $recordRepository->expects(self::never())
            ->method('findTranslationUids');

        $policy = $this->createMock(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->expects(self::never())
            ->method('findContainedContentUids');

        $this->createListener(recordRepository: $recordRepository, policy: $policy)(
            new DataHandlerRecordUpdateEvent('tt_content', 7),
        );
    }

    /**
     * Tests that the save of a content element on a page that a hidden page above it hides
     * does not decide the other elements of the page.
     */
    #[Test]
    public function theOtherElementsOfAPageBelowAHiddenPageAreNotDecided(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0, 'pid' => 5]);
        $this->pageRepositoryStub->method('hasHidingAncestor')
            ->willReturn(true);
        $this->policyStub->method('hasContentElementListener')
            ->willReturn(true);

        $recordRepository = $this->createMock(RecordRepositoryInterface::class);
        $recordRepository->method('findPid')
            ->willReturn(5);
        $recordRepository->expects(self::never())
            ->method('findUidsByPids');

        $this->createListener(recordRepository: $recordRepository)(
            new DataHandlerRecordUpdateEvent('tt_content', 7, ['header' => 'New']),
        );
    }

    /**
     * Tests that the other elements of a page are decided without the saved one, and without
     * a removal of those the indexer rejects.
     */
    #[Test]
    public function theOtherElementsOfAPageAreDecidedWithoutTheSavedOne(): void
    {
        $this->pageRepositoryStub->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0, 'pid' => 5]);
        $this->policyStub->method('hasContentElementListener')
            ->willReturn(true);
        $this->recordRepositoryStub->method('findPid')
            ->willReturn(5);
        $this->recordRepositoryStub->method('findUidsByPids')
            ->willReturn([6, 7, 8]);

        $calls = [];

        $this->recordHandlerStub->method('updateRecordsInQueue')
            ->willReturnCallback(
                static function (int $root, string $table, array $uids, bool $remove) use (&$calls): void {
                    $calls[] = [$table, array_values($uids), $remove];
                },
            );

        $this->createListener()(new DataHandlerRecordUpdateEvent('tt_content', 7, ['header' => 'New']));

        self::assertContains(['tt_content', [6, 8], false], $calls);
    }

    /**
     * Creates the listener, with the stubs of the test for every collaborator that is not given.
     *
     * @param PageAccessCascadeInterface|null       $cascade          The cascade
     * @param RecordHandlerInterface|null           $recordHandler    The record handler
     * @param RecordRepositoryInterface|null        $recordRepository The record repository
     * @param AccessRestrictionPolicyInterface|null $policy           The policy
     * @param LoggerInterface|null                  $logger           The logger
     */
    private function createListener(
        ?PageAccessCascadeInterface $cascade = null,
        ?RecordHandlerInterface $recordHandler = null,
        ?RecordRepositoryInterface $recordRepository = null,
        ?AccessRestrictionPolicyInterface $policy = null,
        ?LoggerInterface $logger = null,
    ): RecordUpdateEventListener {
        return new RecordUpdateEventListener(
            $recordHandler ?? $this->recordHandlerStub,
            $recordRepository ?? $this->recordRepositoryStub,
            $this->pageRepositoryStub,
            $cascade ?? $this->cascadeStub,
            $policy ?? $this->policyStub,
            $logger,
        );
    }
}
