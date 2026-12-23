<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\DataHandling;

use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\PageAccessCascade;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandlerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\RecordRepositoryInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersEventListenerTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;

use function sort;

/**
 * Functional tests for PageAccessCascade. The record handler is a mock, so the tests
 * show which records the cascade removes and queues.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(PageAccessCascade::class)]
final class PageAccessCascadeTest extends AbstractFunctionalTestCase
{
    use RegistersEventListenerTrait;

    /**
     * The removed records by table.
     *
     * @var array<string, int[]>
     */
    private array $removed = [];

    /**
     * The queued records by table and root page.
     *
     * @var array<string, array<int, int[]>>
     */
    private array $queued = [];

    /**
     * Imports the access fixtures.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/access_pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/access_content.csv');
    }

    /**
     * Tests that a page restricted without extension loses its document and the ones of
     * its content elements, while the pages below it are queued.
     */
    #[Test]
    public function applyRemovesARestrictedPageAndItsContentOnly(): void
    {
        $this->subject()->apply(2, 1);

        self::assertSame([2, 15], $this->removed['pages']);
        self::assertSame([3], $this->removed['tt_content']);
        self::assertSame([1 => [3]], $this->queued['pages']);
    }

    /**
     * Tests that a restricted page that extends to its subpages removes the whole tree,
     * across site roots and with translations and expired elements.
     */
    #[Test]
    public function applyRemovesTheWholeTreeOfARestrictedExtendingPage(): void
    {
        $this->addPage(30, 6);
        $this->addElement(40, 30, 1);

        $this->subject()->apply(4, 1);

        self::assertSame([4, 5, 6, 16, 30], $this->removed['pages']);
        self::assertSame([40], $this->removed['tt_content']);
        self::assertArrayNotHasKey('pages', $this->queued);
    }

    /**
     * Tests that open pages are queued with the root page of their own site.
     */
    #[Test]
    public function applyQueuesOpenPagesWithTheRootOfTheirSite(): void
    {
        $this->addPage(30, 9);
        $this->addPage(31, 30, ['is_siteroot' => 1]);
        $this->addPage(32, 31);
        $this->addElement(40, 32);

        $this->subject()->apply(30, 1);

        self::assertSame([1 => [30], 31 => [31, 32]], $this->queued['pages']);
        self::assertSame([31 => [40]], $this->queued['tt_content']);
    }

    /**
     * Tests that nothing below a hidden page that extends to its subpages is queued,
     * whether the walk starts at that page or below it.
     */
    #[Test]
    public function applyQueuesNothingBelowAHiddenExtendingPage(): void
    {
        $this->addPage(30, 1, ['hidden' => 1, 'extendToSubpages' => 1]);
        $this->addPage(31, 30);
        $this->addPage(32, 31);

        $this->subject()->apply(30, 1);

        self::assertSame([1 => [30]], $this->queued['pages']);

        $this->queued = [];

        $this->subject()->apply(31, 1);

        self::assertArrayNotHasKey('pages', $this->queued);
    }

    /**
     * Tests that nothing below a page outside of its publication window that extends its
     * state is queued, whether the window has ended or not started.
     *
     * @param array<string, int> $window The publication window of the page
     */
    #[Test]
    #[DataProvider('publicationWindowOutsideProvider')]
    public function applyQueuesNothingBelowAPageOutsideOfItsPublicationWindow(array $window): void
    {
        $this->addPage(30, 9, ['extendToSubpages' => 1, ...$window]);
        $this->addPage(31, 30);

        $this->subject()->apply(30, 1);

        self::assertSame([1 => [30]], $this->queued['pages']);
    }

    /**
     * Provides publication windows that do not contain the present.
     *
     * @return array<string, array{array<string, int>}>
     */
    public static function publicationWindowOutsideProvider(): array
    {
        return [
            'ended'       => [['endtime' => 1]],
            'not started' => [['starttime' => 4102444800]],
        ];
    }

    /**
     * Tests that a hidden page below the start page, which extends its state, keeps the
     * pages below it out of the queue.
     */
    #[Test]
    public function applyQueuesNothingBelowAHiddenExtendingPageInsideTheTree(): void
    {
        $this->addPage(30, 9);
        $this->addPage(31, 30, ['hidden' => 1, 'extendToSubpages' => 1]);
        $this->addPage(32, 31);

        $this->subject()->apply(30, 1);

        self::assertSame([1 => [30, 31]], $this->queued['pages']);
    }

    /**
     * Tests that a hidden page that does not extend its state leaves the pages below it
     * in the queue.
     */
    #[Test]
    public function applyQueuesThePagesBelowAHiddenPageThatDoesNotExtend(): void
    {
        $this->addPage(30, 9);
        $this->addPage(31, 30, ['hidden' => 1]);
        $this->addPage(32, 31);

        $this->subject()->apply(30, 1);

        self::assertSame([1 => [30, 31, 32]], $this->queued['pages']);
    }

    /**
     * Tests that a ring in the page tree ends the walk.
     */
    #[Test]
    public function applyEndsAtARingInThePageTree(): void
    {
        $this->subject()->apply(18, 1);

        self::assertSame([18, 19], $this->removed['pages']);
    }

    /**
     * Tests that a tree moved below a closed page is decided, with the root of the
     * target given by the caller.
     */
    #[Test]
    public function applyAfterMoveDecidesATreeThatIsClosedNow(): void
    {
        $this->addPage(30, 4);
        $this->addElement(40, 30);

        $this->subject()->applyAfterMove(30, 1, 9);

        self::assertSame([30], $this->removed['pages']);
        self::assertSame([40], $this->removed['tt_content']);
    }

    /**
     * Tests that a tree moved out of a closed page is decided and queued again.
     */
    #[Test]
    public function applyAfterMoveDecidesATreeThatIsOpenNow(): void
    {
        $this->addPage(30, 9);

        $this->subject()->applyAfterMove(30, 1, 2);

        self::assertSame([1 => [30]], $this->queued['pages']);
    }

    /**
     * Tests that a move between open places decides nothing.
     */
    #[Test]
    public function applyAfterMoveLeavesAnOpenMoveAlone(): void
    {
        $this->addPage(30, 9);

        $this->subject()->applyAfterMove(30, 1, 11);

        self::assertSame([], $this->removed);
        self::assertSame([], $this->queued);
    }

    /**
     * Tests that a disabled policy decides nothing.
     */
    #[Test]
    public function applyDoesNothingWhileTheOptionIsDisabled(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = '0';

        $this->subject()->apply(4, 1);

        self::assertSame([], $this->removed);
        self::assertSame([], $this->queued);
    }

    /**
     * Tests that nothing is removed or queued when the access cannot be decided.
     */
    #[Test]
    public function applyDoesNothingWhenTheAccessCannotBeDecided(): void
    {
        $policy = self::createStub(AccessRestrictionPolicyInterface::class);
        $policy->method('isEnabled')
            ->willReturn(true);
        $policy->method('findClosedPageUids')
            ->willThrowException(new AccessRestrictionException('failed'));

        $this->subject($policy)->apply(4, 1);

        self::assertSame([], $this->removed);
        self::assertSame([], $this->queued);
    }

    /**
     * Tests that a listener that fails for an open element does not keep the restricted
     * records in the index, on the closed page or beside the open element, and that the
     * failure is logged.
     */
    #[Test]
    public function applyRemovesTheRestrictedRecordsWhenAListenerFails(): void
    {
        $this->addElement(40, 3);
        $this->addElement(41, 3, 0, '3');
        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (): never {
                throw new RuntimeException('The rule cannot be read');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::anything(),
                self::callback(
                    static fn (array $context): bool => ($context['pageUid'] === 2)
                        && ($context['exception'] instanceof AccessRestrictionException),
                ),
            );

        $this->subject(null, $logger)->apply(2, 1);

        self::assertSame([2, 15], $this->removed['pages']);
        self::assertSame([3, 41], $this->removed['tt_content']);
        self::assertSame([], $this->queued);
    }

    /**
     * Creates the cascade with a recording record handler.
     *
     * @param AccessRestrictionPolicyInterface|null $policy The policy, the one of the container if omitted
     * @param LoggerInterface|null                  $logger The logger, none if omitted
     */
    private function subject(
        ?AccessRestrictionPolicyInterface $policy = null,
        ?LoggerInterface $logger = null,
    ): PageAccessCascade {
        $recordHandler = self::createStub(RecordHandlerInterface::class);
        $recordHandler->method('removeClosedRecords')
            ->willReturnCallback(
                function (string $tableName, array $recordUids): bool {
                    if ($recordUids !== []) {
                        sort($recordUids);
                        $this->removed[$tableName] = $recordUids;
                    }

                    return true;
                },
            );
        $recordHandler->method('updateRecordsInQueue')
            ->willReturnCallback(
                function (int $rootPageId, string $tableName, array $recordUids, bool $removeRejected): void {
                    self::assertFalse($removeRejected);

                    if ($recordUids !== []) {
                        sort($recordUids);
                        $this->queued[$tableName][$rootPageId] = $recordUids;
                    }
                },
            );

        return new PageAccessCascade(
            $policy ?? $this->get(AccessRestrictionPolicyInterface::class),
            $recordHandler,
            $this->get(RecordRepositoryInterface::class),
            $this->getConnectionPool(),
            $logger,
        );
    }

    /**
     * Adds a page.
     *
     * @param int                $uid    The UID
     * @param int                $pid    The parent page
     * @param array<string, int> $fields Further fields
     */
    private function addPage(int $uid, int $pid, array $fields = []): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('pages')
            ->insert('pages', ['uid' => $uid, 'pid' => $pid, 'doktype' => 1, ...$fields]);
    }

    /**
     * Adds a content element.
     *
     * @param int    $uid           The UID
     * @param int    $pid           The page
     * @param int    $endtime       The end of the publication window
     * @param string $frontendGroup The frontend groups
     */
    private function addElement(
        int $uid,
        int $pid,
        int $endtime = 0,
        string $frontendGroup = '',
    ): void {
        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->insert(
                'tt_content',
                [
                    'uid'      => $uid,
                    'pid'      => $pid,
                    'endtime'  => $endtime,
                    'fe_group' => $frontendGroup,
                ],
            );
    }
}
