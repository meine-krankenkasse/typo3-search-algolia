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
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersContentElementListenerTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Functional tests for the content elements that the save of a content element decides, with
 * the listener built by the container.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(RecordUpdateEventListener::class)]
final class RecordUpdateEventListenerTest extends AbstractFunctionalTestCase
{
    use RegistersContentElementListenerTrait;

    /**
     * Imports content elements and the indexing services. Their search engine is set to one
     * that receives no request.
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
            $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/' . $table . '.csv');
        }

        $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_searchengine')
            ->update('tx_typo3searchalgolia_domain_model_searchengine', ['engine' => 'none'], ['uid' => 1]);
    }

    /**
     * Tests that hiding a content element queues the other elements of its page again while
     * a listener decides about content elements, except for those it excludes.
     */
    #[Test]
    public function hidingAContentElementDecidesTheOthersOfItsPageWithAListener(): void
    {
        $this->excludeContentElements([4]);

        $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->update('tt_content', ['hidden' => 1], ['uid' => 1]);

        $this->get(EventDispatcherInterface::class)
            ->dispatch(new DataHandlerRecordUpdateEvent('tt_content', 1, ['hidden' => 1]));

        // The hidden element is queued as a removal, which the search engine did not take
        self::assertSame([1, 2, 5], $this->fetchQueuedRecordUids('tt_content'));
    }

    /**
     * Tests that the save of a content element queues no other element without a listener.
     */
    #[Test]
    public function theSaveOfAContentElementLeavesTheOthersAloneWithoutAListener(): void
    {
        $this->get(EventDispatcherInterface::class)
            ->dispatch(new DataHandlerRecordUpdateEvent('tt_content', 1, ['header' => 'New']));

        self::assertSame([1], $this->fetchQueuedRecordUids('tt_content'));
    }
}
