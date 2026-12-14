<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Service\Indexer;

use MeineKrankenkasse\Typo3SearchAlgolia\Builder\DocumentBuilder;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\AbstractIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\ContentIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\PageIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;

use function array_filter;
use function array_map;
use function count;
use function sort;

/**
 * Functional tests that no indexer queues a record closed to anonymous visitors.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(AbstractIndexer::class)]
final class ClosedRecordEnqueueTest extends AbstractFunctionalTestCase
{
    /**
     * Imports the access fixtures and the indexing services.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_content.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/tx_typo3searchalgolia_domain_model_searchengine.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/tx_typo3searchalgolia_domain_model_indexingservice.csv');
    }

    /**
     * Tests that queueing a whole page service leaves the closed pages out.
     */
    #[Test]
    public function enqueueAllQueuesOnlyOpenPages(): void
    {
        $this->pageIndexer()->enqueueAll();

        self::assertSame([1, 3, 9, 10, 11], $this->queuedRecordUids('pages'));
    }

    /**
     * Tests that queueing a whole content service leaves the closed elements out.
     */
    #[Test]
    public function enqueueAllQueuesOnlyOpenContentElements(): void
    {
        $this->contentIndexer()->enqueueAll();

        self::assertSame([1, 7], $this->queuedRecordUids('tt_content'));
    }

    /**
     * Tests that a list of records is accepted without the closed ones.
     */
    #[Test]
    public function enqueueEligibleAcceptsNoClosedRecord(): void
    {
        self::assertSame([3], $this->pageIndexer()->enqueueEligible([2, 3, 5]));
        self::assertSame([3], $this->queuedRecordUids('pages'));
    }

    /**
     * Tests that a single closed record is not queued.
     */
    #[Test]
    public function enqueueOneQueuesNoClosedRecord(): void
    {
        self::assertSame(0, $this->pageIndexer()->enqueueOne(2));
        self::assertSame(1, $this->pageIndexer()->enqueueOne(3));
        self::assertSame([3], $this->queuedRecordUids('pages'));
    }

    /**
     * Tests that the limit of a scope lookup counts open records only. The page with
     * the highest UID is closed and comes first in the order of the lookup.
     */
    #[Test]
    public function findRecordUidsInScopeAppliesTheLimitToOpenRecords(): void
    {
        self::assertSame([11], $this->pageIndexer()->findRecordUidsInScope(1));
    }

    /**
     * Tests that a bounded lookup reads the ordered records in blocks of the limit, so a
     * table of closed records is never handed to the policy as a whole.
     */
    #[Test]
    public function findRecordUidsInScopeDecidesBlocksOfTheLimit(): void
    {
        $policy = new class($this->get(AccessRestrictionPolicyInterface::class)) implements AccessRestrictionPolicyInterface {
            /**
             * The number of records of every decision.
             *
             * @var int[]
             */
            public array $blockSizes = [];

            public function __construct(private readonly AccessRestrictionPolicyInterface $inner)
            {
            }

            public function isEnabled(): bool
            {
                return $this->inner->isEnabled();
            }

            public function findClosedPageUids(): array
            {
                return $this->inner->findClosedPageUids();
            }

            public function findClosedRecordUids(string $tableName, array $recordUids, array $closedPageUids): array
            {
                $this->blockSizes[] = count($recordUids);

                return $this->inner->findClosedRecordUids($tableName, $recordUids, $closedPageUids);
            }
        };

        $connectionPool = $this->getConnectionPool();

        $indexer = new class($connectionPool, self::createStub(SiteFinder::class), new PageRepository($connectionPool), self::createStub(SearchEngineFactory::class), $this->get(QueueItemRepository::class), self::createStub(DocumentBuilder::class), $policy) extends PageIndexer {
        };

        self::assertSame([11], $indexer->withIndexingService($this->indexingService(1))->findRecordUidsInScope(1));
        self::assertGreaterThan(1, count($policy->blockSizes));
        self::assertSame(
            [],
            array_filter($policy->blockSizes, static fn (int $size): bool => $size > 1),
        );
    }

    /**
     * Tests that a disabled option queues closed records as before.
     */
    #[Test]
    public function aDisabledOptionQueuesClosedRecords(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = '0';

        self::assertSame([2, 5, 12, 21], $this->sorted($this->pageIndexer()->enqueueEligible([2, 5, 12, 21])));
    }

    /**
     * Tests that an indexer built without the policy, as a subclass of another package
     * may be, asks the container for it.
     */
    #[Test]
    public function anIndexerBuiltWithoutThePolicyStillLeavesClosedRecordsOut(): void
    {
        $connectionPool = $this->getConnectionPool();

        $indexer = new class($connectionPool, self::createStub(SiteFinder::class), new PageRepository($connectionPool), self::createStub(SearchEngineFactory::class), $this->get(QueueItemRepository::class), self::createStub(DocumentBuilder::class)) extends PageIndexer {
        };

        self::assertSame(0, $indexer->withIndexingService($this->indexingService(1))->enqueueOne(2));
    }

    /**
     * Returns the page indexer of the page service.
     */
    private function pageIndexer(): PageIndexer
    {
        $indexer = $this->get(PageIndexer::class)->withIndexingService($this->indexingService(1));

        self::assertInstanceOf(PageIndexer::class, $indexer);

        return $indexer;
    }

    /**
     * Returns the content indexer of the content service.
     */
    private function contentIndexer(): ContentIndexer
    {
        $indexer = $this->get(ContentIndexer::class)->withIndexingService($this->indexingService(2));

        self::assertInstanceOf(ContentIndexer::class, $indexer);

        return $indexer;
    }

    /**
     * Returns an indexing service of the fixture.
     *
     * @param int $uid The UID of the service
     */
    private function indexingService(int $uid): IndexingService
    {
        $indexingService = $this->get(IndexingServiceRepository::class)->findByUid($uid);

        self::assertInstanceOf(IndexingService::class, $indexingService);

        return $indexingService;
    }

    /**
     * Returns the queued record UIDs of a table in ascending order.
     *
     * @param string $tableName The table of the records
     *
     * @return int[]
     */
    private function queuedRecordUids(string $tableName): array
    {
        $uids = $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_queueitem')
            ->select(
                ['record_uid'],
                'tx_typo3searchalgolia_domain_model_queueitem',
                ['table_name' => $tableName],
            )
            ->fetchFirstColumn();

        return $this->sorted(
            array_map(static fn (int|string $uid): int => (int) $uid, $uids),
        );
    }

    /**
     * Returns the values in ascending order.
     *
     * @param int[] $uids The values
     *
     * @return int[]
     */
    private function sorted(array $uids): array
    {
        sort($uids);

        return $uids;
    }
}
