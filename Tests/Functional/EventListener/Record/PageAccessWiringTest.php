<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\EventListener\Record;

use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordUpdateEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\Record\RecordUpdateEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;

use function array_map;
use function sort;

/**
 * Functional test that the update listener built by the container decides the page tree,
 * which a listener built by hand without the cascade would not.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(RecordUpdateEventListener::class)]
final class PageAccessWiringTest extends AbstractFunctionalTestCase
{
    /**
     * Imports the access fixtures and the indexing services, whose search engine is one
     * no request is sent to.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/access_content.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/tx_typo3searchalgolia_domain_model_searchengine.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/tx_typo3searchalgolia_domain_model_indexingservice.csv');

        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_searchengine')
            ->update('tx_typo3searchalgolia_domain_model_searchengine', ['engine' => 'none'], ['uid' => 1]);
    }

    /**
     * Tests that saving a restricted page queues the open pages below it, which only the
     * cascade does.
     */
    #[Test]
    public function theSaveOfAPageDecidesItsTree(): void
    {
        self::assertSame([], $this->queuedPageUids());

        $this->get(EventDispatcherInterface::class)
            ->dispatch(new DataHandlerRecordUpdateEvent('pages', 2, ['fe_group' => '3']));

        self::assertContains(3, $this->queuedPageUids());
    }

    /**
     * Returns the queued pages in ascending order.
     *
     * @return int[]
     */
    private function queuedPageUids(): array
    {
        $uids = array_map(
            static fn (int|string $uid): int => (int) $uid,
            $this->get(ConnectionPool::class)
                ->getConnectionForTable('tx_typo3searchalgolia_domain_model_queueitem')
                ->select(['record_uid'], 'tx_typo3searchalgolia_domain_model_queueitem', ['table_name' => 'pages'])
                ->fetchFirstColumn(),
        );

        sort($uids);

        return $uids;
    }
}
