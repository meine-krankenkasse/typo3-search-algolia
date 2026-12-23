<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\DataHandling;

use DateTimeImmutable;
use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\StartedRecordRequeuer;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordUpdateEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerRegistry;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\RecordRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersEventListenerTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Registry;

use function intdiv;
use function time;

/**
 * Functional tests for queueing the records whose start time was reached.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(StartedRecordRequeuer::class)]
#[CoversClass(RecordRepository::class)]
#[UsesClass(IndexerRegistry::class)]
final class StartedRecordRequeuerTest extends AbstractFunctionalTestCase
{
    use RegistersEventListenerTrait;

    /**
     * The seconds since the previous call that the tests assume.
     */
    private const int SINCE_PREVIOUS_CALL = 7200;

    /**
     * Imports the page tree, its content elements and the indexing services.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (
            [
                'pages',
                'tt_content',
                'tx_typo3searchalgolia_domain_model_searchengine',
                'tx_typo3searchalgolia_domain_model_indexingservice',
            ] as $table
        ) {
            $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/' . $table . '.csv');
        }
    }

    /**
     * Tests that a content element that started since the previous call is queued together
     * with its page, whose document holds its text, and that the next call queues it no more.
     */
    #[Test]
    public function aStartedContentElementIsQueuedOnceWithItsPage(): void
    {
        $this->change('tx_typo3searchalgolia_domain_model_indexingservice', 1, ['include_content_elements' => 1]);
        $this->change('tt_content', 1, ['starttime' => time() - 3600]);
        $this->rememberPreviousCall();

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
        self::assertSame([2], $this->fetchQueuedRecordUids('pages'));

        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_queueitem')
            ->truncate('tx_typo3searchalgolia_domain_model_queueitem');

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a started page that extends its state to the subpages queues them too.
     */
    #[Test]
    public function aStartedPageThatExtendsItsStateIsQueuedWithItsSubpages(): void
    {
        $this->change('pages', 2, ['starttime' => time() - 3600, 'extendToSubpages' => 1]);
        $this->rememberPreviousCall();

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([2, 3], $this->fetchQueuedRecordUids('pages'));
    }

    /**
     * Tests that a page below a subpage that starts later, and extends that state itself, is
     * not queued when the page above them starts, and neither is its content.
     */
    #[Test]
    public function aPageBelowASubpageThatStartsLaterIsNotQueued(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('pages')
            ->insert('pages', ['uid' => 40, 'pid' => 3, 'title' => 'Below', 'doktype' => 1]);
        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->insert('tt_content', ['uid' => 40, 'pid' => 40, 'CType' => 'text']);

        $this->change('pages', 2, ['starttime' => time() - 3600, 'extendToSubpages' => 1]);
        $this->change('pages', 3, ['starttime' => time() + 3600, 'extendToSubpages' => 1]);
        $this->rememberPreviousCall();

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([2], $this->fetchQueuedRecordUids('pages'));
        self::assertNotContains(40, $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a record that did not become visible since the previous call is not queued.
     *
     * @param array<string, int> $fields The fields of the content element, times relative to now
     */
    #[Test]
    #[DataProvider('recordsThatDidNotStartProvider')]
    public function aRecordThatDidNotBecomeVisibleIsNotQueued(array $fields): void
    {
        foreach (['starttime', 'endtime'] as $timeField) {
            if (isset($fields[$timeField])) {
                $fields[$timeField] += time();
            }
        }

        $this->change('tt_content', 1, $fields);
        $this->rememberPreviousCall();

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Provides content elements that did not become visible since the previous call.
     *
     * @return array<string, array{array<string, int>}>
     */
    public static function recordsThatDidNotStartProvider(): array
    {
        return [
            'started before the previous call' => [['starttime' => -10800]],
            'starts later'                     => [['starttime' => 3600]],
            'hidden'                           => [['starttime' => -3600, 'hidden' => 1]],
            'ended in the meantime'            => [['starttime' => -3600, 'endtime' => -1800]],
            'draft of a workspace'             => [['starttime' => -3600, 't3ver_wsid' => 1]],
        ];
    }

    /**
     * Tests that the first call queues nothing, so that an installation does not queue every
     * visible record whose start time has passed.
     */
    #[Test]
    public function theFirstCallOnlyRemembersTheTime(): void
    {
        $this->change('tt_content', 1, ['starttime' => time() - 3600]);

        // A time off the full minute tells the access time from the exact one
        $fullMinute = intdiv(time(), 60) * 60;
        $this->get(Context::class)
            ->setAspect('date', new DateTimeAspect(new DateTimeImmutable('@' . ($fullMinute + 30))));

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([], $this->fetchQueuedRecordUids('tt_content'));
        self::assertSame(
            $fullMinute,
            $this->get(Registry::class)->get(Constants::EXTENSION_NAME, 'started-records-handled-until'),
        );
    }

    /**
     * Tests that a call that ends with an exception is repeated by the next one, so that no
     * started record is lost.
     */
    #[Test]
    public function aFailedCallIsRepeated(): void
    {
        $this->change('tt_content', 1, ['starttime' => time() - 3600]);
        $this->change('tt_content', 2, ['starttime' => time() - 3600]);
        $this->rememberPreviousCall();

        $this->registerEventListener(
            DataHandlerRecordUpdateEvent::class,
            static function (): void {
                static $calls = 0;

                if (++$calls === 1) {
                    throw new RuntimeException('The listener fails');
                }
            },
        );

        try {
            $this->get(StartedRecordRequeuer::class)->requeue();
            self::fail('The exception of the listener ends the call');
        } catch (RuntimeException $exception) {
            self::assertSame('The listener fails', $exception->getMessage());
        }

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([1, 2], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that a record whose page is missing does not keep the others from being queued.
     */
    #[Test]
    public function aRecordWithoutItsPageIsSkipped(): void
    {
        $this->change('tt_content', 1, ['starttime' => time() - 3600, 'pid' => 999]);
        $this->change('tt_content', 2, ['starttime' => time() - 3600]);
        $this->rememberPreviousCall();

        $this->get(StartedRecordRequeuer::class)->requeue();

        self::assertSame([2], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Stores the time of a previous call.
     */
    private function rememberPreviousCall(): void
    {
        $this->get(Registry::class)->set(
            Constants::EXTENSION_NAME,
            'started-records-handled-until',
            time() - self::SINCE_PREVIOUS_CALL,
        );
    }

    /**
     * Changes fields of a record without a save of the DataHandler.
     *
     * @param string             $tableName The table of the record
     * @param int                $recordUid The record
     * @param array<string, int> $fields    The new values
     */
    private function change(
        string $tableName,
        int $recordUid,
        array $fields,
    ): void {
        $this->getConnectionPool()
            ->getConnectionForTable($tableName)
            ->update($tableName, $fields, ['uid' => $recordUid]);
    }
}
