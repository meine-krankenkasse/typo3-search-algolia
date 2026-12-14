<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\DataHandling;

use MeineKrankenkasse\Typo3SearchAlgolia\DataHandling\RecordHandler;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\SearchEngine;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\CreateUniqueDocumentIdEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\IndexerInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;

/**
 * Unit tests for RecordHandler.
 *
 * Tests the record handling logic for search indexing operations including
 * record deletion from queue and index, and indexer generator creation.
 *
 * Note: getRecordRootPageId() tests are omitted here because they require
 * RootlineUtility which needs a full TYPO3 bootstrap. These should be covered
 * by functional tests.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(RecordHandler::class)]
#[UsesClass(ContentRepository::class)]
#[UsesClass(CreateUniqueDocumentIdEvent::class)]
#[UsesClass(PageRepository::class)]
final class RecordHandlerTest extends TestCase
{
    /**
     * @var Stub&SearchEngineFactory
     */
    private Stub $searchEngineFactoryMock;

    /**
     * @var Stub&IndexingServiceRepository
     */
    private Stub $indexingServiceRepositoryMock;

    private RecordHandler $recordHandler;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->searchEngineFactoryMock       = self::createStub(SearchEngineFactory::class);
        $this->indexingServiceRepositoryMock = self::createStub(IndexingServiceRepository::class);

        // PageRepository and ContentRepository are readonly classes and cannot be mocked.
        // Create real instances with mocked ConnectionPool (which is not readonly).
        $connectionPoolMock = self::createStub(ConnectionPool::class);
        $pageRepository     = new PageRepository($connectionPoolMock);
        $contentRepository  = new ContentRepository($connectionPoolMock);

        $this->recordHandler = new RecordHandler(
            $this->searchEngineFactoryMock,
            self::createStub(IndexerFactory::class),
            $pageRepository,
            $this->indexingServiceRepositoryMock,
            $contentRepository,
        );
    }

    /**
     * Tests that removeRecordsFromTargets() dequeues multiple record UIDs at once from the indexer
     * and removes them from the search engine index with one batch call. Verifies that
     * dequeueMultiple is called with the full UID array and deleteManyFromIndex is called
     * once with all records.
     */
    #[Test]
    public function removeRecordsFromTargetsDequeuesMultipleAndRemovesFromIndex(): void
    {
        $indexingServiceMock = self::createStub(IndexingService::class);

        $searchEngineMock = self::createStub(SearchEngine::class);
        $searchEngineMock
            ->method('getIndexName')
            ->willReturn('test_index');
        $searchEngineMock
            ->method('getEngine')
            ->willReturn('algolia');

        $indexingServiceMock
            ->method('getSearchEngine')
            ->willReturn($searchEngineMock);

        $indexerMock = $this->createMock(IndexerInterface::class);
        $indexerMock
            ->expects(self::once())
            ->method('dequeueMultiple')
            ->with([1, 2, 3]);

        $searchEngineServiceMock = $this->createMock(SearchEngineInterface::class);
        $searchEngineServiceMock
            ->method('withIndexName')
            ->willReturn($searchEngineServiceMock);
        $searchEngineServiceMock
            ->expects(self::once())
            ->method('deleteManyFromIndex')
            ->with('pages', [1, 2, 3]);

        $this->searchEngineFactoryMock
            ->method('makeInstanceBySearchEngineModel')
            ->willReturn($searchEngineServiceMock);

        $this->recordHandler->removeRecordsFromTargets(
            [[$indexingServiceMock, $indexerMock]],
            'pages',
            [1, 2, 3],
        );
    }

    /**
     * Tests that createIndexerGenerator() yields no results when the indexing service
     * repository returns an empty list of services for the given table name. The generator
     * should produce an empty iterable.
     */
    #[Test]
    public function createIndexerGeneratorYieldsNothingWhenNoServices(): void
    {
        $queryResultMock = self::createStub(QueryResultInterface::class);
        $queryResultMock
            ->method('valid')
            ->willReturn(false);

        $this->indexingServiceRepositoryMock
            ->method('findAllByTableName')
            ->willReturn($queryResultMock);

        $generator = $this->recordHandler->createIndexerGenerator(1, 'pages');

        self::assertSame([], iterator_to_array($generator));
    }

    /**
     * Tests that createIndexerGenerator() yields an entry for every
     * configured indexing service, not just the first one, proving the
     * foreach loop actually iterates the full result set rather than
     * being a no-op.
     */
    #[Test]
    public function createIndexerGeneratorYieldsAnEntryForEveryConfiguredService(): void
    {
        $indexingServiceMock1 = self::createStub(IndexingService::class);
        $indexingServiceMock1->method('getType')->willReturn('sys_file_metadata');

        $indexingServiceMock2 = self::createStub(IndexingService::class);
        $indexingServiceMock2->method('getType')->willReturn('sys_file_metadata');

        $positions = [$indexingServiceMock1, $indexingServiceMock2];
        $index     = 0;

        $queryResultMock = self::createStub(QueryResultInterface::class);
        $queryResultMock->method('rewind')->willReturnCallback(static function () use (&$index): void {
            $index = 0;
        });
        $queryResultMock->method('valid')->willReturnCallback(static function () use (&$positions, &$index): bool {
            return $index < count($positions);
        });
        $queryResultMock->method('current')->willReturnCallback(static function () use (&$positions, &$index): IndexingService {
            return $positions[$index];
        });
        $queryResultMock->method('key')->willReturnCallback(static function () use (&$index): int {
            return $index;
        });
        $queryResultMock->method('next')->willReturnCallback(static function () use (&$index): void {
            ++$index;
        });

        $this->indexingServiceRepositoryMock
            ->method('findAllByTableName')
            ->willReturn($queryResultMock);

        $indexerMock1 = self::createStub(IndexerInterface::class);
        $indexerMock1->method('withIndexingService')->willReturnSelf();

        $indexerMock2 = self::createStub(IndexerInterface::class);
        $indexerMock2->method('withIndexingService')->willReturnSelf();

        $indexerFactoryMock = $this->createMock(IndexerFactory::class);
        $indexerFactoryMock
            ->method('makeInstanceByType')
            ->with('sys_file_metadata')
            ->willReturnOnConsecutiveCalls(
                $indexerMock1,
                $indexerMock2,
            );

        $connectionPoolMock = self::createStub(ConnectionPool::class);
        $pageRepository     = new PageRepository($connectionPoolMock);
        $contentRepository  = new ContentRepository($connectionPoolMock);

        $recordHandler = new RecordHandler(
            $this->searchEngineFactoryMock,
            $indexerFactoryMock,
            $pageRepository,
            $this->indexingServiceRepositoryMock,
            $contentRepository,
        );

        $yieldedIndexers = [];

        foreach ($recordHandler->createIndexerGenerator(1, 'sys_file_metadata') as $indexerInstance) {
            $yieldedIndexers[] = $indexerInstance;
        }

        self::assertSame([$indexerMock1, $indexerMock2], $yieldedIndexers);
    }
}
