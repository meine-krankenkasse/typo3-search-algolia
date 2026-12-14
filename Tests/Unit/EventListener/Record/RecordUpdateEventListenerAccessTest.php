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
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Utility\PublicationWindow;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Unit tests for the access decisions of RecordUpdateEventListener.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(RecordUpdateEventListener::class)]
#[UsesClass(DataHandlerRecordUpdateEvent::class)]
#[UsesClass(PublicationWindow::class)]
final class RecordUpdateEventListenerAccessTest extends TestCase
{
    private MockObject&RecordHandlerInterface $recordHandlerMock;

    private MockObject&RecordRepositoryInterface $recordRepositoryMock;

    private MockObject&PageRepositoryInterface $pageRepositoryMock;

    private MockObject&PageAccessCascadeInterface $cascadeMock;

    private MockObject&AccessRestrictionPolicyInterface $policyMock;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->recordHandlerMock    = $this->createMock(RecordHandlerInterface::class);
        $this->recordRepositoryMock = $this->createMock(RecordRepositoryInterface::class);
        $this->pageRepositoryMock   = $this->createMock(PageRepositoryInterface::class);
        $this->cascadeMock          = $this->createMock(PageAccessCascadeInterface::class);
        $this->policyMock           = $this->createMock(AccessRestrictionPolicyInterface::class);

        $this->policyMock->method('isEnabled')
            ->willReturn(true);
        $this->recordHandlerMock->method('getRecordRootPageId')
            ->willReturn(1);

        $GLOBALS['TCA']['pages']['ctrl']['enablecolumns']['disabled']      = 'hidden';
        $GLOBALS['TCA']['pages']['ctrl']['delete']                         = 'deleted';
        $GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['disabled'] = 'hidden';
        $GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group'] = 'fe_group';
        $GLOBALS['TCA']['tt_content']['ctrl']['delete']                    = 'deleted';
    }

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
        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $this->cascadeMock->expects(self::once())
            ->method('apply')
            ->with(42, 1);

        $this->createListener()(new DataHandlerRecordUpdateEvent('pages', 42, ['fe_group' => '3']));
    }

    /**
     * Tests that a page save that names only unrelated fields leaves the tree alone.
     */
    #[Test]
    public function aPageSaveNamingOnlyOtherFieldsDecidesNoTree(): void
    {
        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $this->cascadeMock->expects(self::never())
            ->method('apply');

        $this->createListener()(new DataHandlerRecordUpdateEvent('pages', 42, ['title' => 'New']));
    }

    /**
     * Tests that a page save that names no field, the publish of a workspace change,
     * decides the tree.
     */
    #[Test]
    public function aPageSaveNamingNoFieldDecidesTheTree(): void
    {
        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);

        $this->cascadeMock->expects(self::once())
            ->method('apply')
            ->with(42, 1);

        $this->createListener()(new DataHandlerRecordUpdateEvent('pages', 42));
    }

    /**
     * Tests that the translations of a saved content element are decided with it.
     */
    #[Test]
    public function aContentElementSaveDecidesItsTranslations(): void
    {
        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryMock->method('findTranslationUids')
            ->with('tt_content', [7])
            ->willReturn([8, 9]);

        $calls = [];

        $this->recordHandlerMock->method('updateRecordsInQueue')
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
        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 1, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryMock->method('findTranslationUids')
            ->willReturn([8]);

        $this->recordHandlerMock->expects(self::once())
            ->method('updateRecordsInQueue')
            ->with(1, 'tt_content', [8], false);

        $this->createListener()(new DataHandlerRecordUpdateEvent('tt_content', 7));
    }

    /**
     * Tests that nothing about access is decided while the policy is disabled.
     */
    #[Test]
    public function nothingIsDecidedWhileThePolicyIsDisabled(): void
    {
        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(false);

        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryMock->expects(self::never())
            ->method('findTranslationUids');
        $this->cascadeMock->expects(self::never())
            ->method('apply');

        $listener = new RecordUpdateEventListener(
            $this->recordHandlerMock,
            $this->recordRepositoryMock,
            $this->pageRepositoryMock,
            $this->cascadeMock,
            $policy,
        );

        $listener(new DataHandlerRecordUpdateEvent('tt_content', 7));
        $listener(new DataHandlerRecordUpdateEvent('pages', 42));
    }

    /**
     * Tests that a table without a frontend group column has no translations decided.
     */
    #[Test]
    public function aTableWithoutAFrontendGroupColumnDecidesNoTranslations(): void
    {
        unset($GLOBALS['TCA']['tt_content']['ctrl']['enablecolumns']['fe_group']);

        $this->pageRepositoryMock->method('getPageRecord')
            ->willReturn(['hidden' => 0, 'deleted' => 0, 'no_search' => 0]);
        $this->recordRepositoryMock->expects(self::never())
            ->method('findTranslationUids');

        $this->createListener()(new DataHandlerRecordUpdateEvent('tt_content', 7));
    }

    /**
     * Creates the listener with the cascade and the policy.
     */
    private function createListener(): RecordUpdateEventListener
    {
        return new RecordUpdateEventListener(
            $this->recordHandlerMock,
            $this->recordRepositoryMock,
            $this->pageRepositoryMock,
            $this->cascadeMock,
            $this->policyMock,
        );
    }
}
