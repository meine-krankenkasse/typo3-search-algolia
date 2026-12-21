<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\EventListener;

use GuzzleHttp\Psr7\Uri;
use MeineKrankenkasse\Typo3SearchAlgolia\ContentExtractor;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\AfterDocumentAssembledEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\UpdateAssembledPageDocumentEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\Model\Document;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\PageRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\PageContentElementResolverInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\AbstractIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\ContentIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\PageIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\TypoScriptServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Unit tests for UpdateAssembledPageDocumentEventListener.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(UpdateAssembledPageDocumentEventListener::class)]
#[UsesClass(AfterDocumentAssembledEvent::class)]
#[UsesClass(Document::class)]
#[UsesClass(AbstractIndexer::class)]
#[UsesClass(ContentExtractor::class)]
#[UsesClass(PageRepository::class)]
class UpdateAssembledPageDocumentEventListenerTest extends TestCase
{
    /**
     * Tests that the listener does nothing when the indexer
     * is not a PageIndexer instance.
     */
    #[Test]
    public function invokeDoesNothingForNonPageIndexer(): void
    {
        $siteFinderMock = $this->createMock(SiteFinder::class);
        $siteFinderMock->expects(self::never())
            ->method('getSiteByPageId');

        $resolverMock          = $this->createMock(PageContentElementResolverInterface::class);
        $typoScriptServiceMock = $this->createMock(TypoScriptServiceInterface::class);

        $indexerMock         = $this->createMock(ContentIndexer::class);
        $indexingServiceMock = $this->createMock(IndexingService::class);
        $record              = ['uid' => 42, 'pid' => 10];
        $document            = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderMock,
            $resolverMock,
            $typoScriptServiceMock,
        );
        $listener($event);

        self::assertEmpty($document->getFields());
    }

    /**
     * Tests that the listener sets the site domain and URL fields
     * on the document for a valid page record.
     */
    #[Test]
    public function invokeSetsSiteDomainAndUrlForPage(): void
    {
        $routerMock = $this->createMock(RouterInterface::class);
        $routerMock->method('generateUri')
            ->with(42)
            ->willReturn(new Uri('https://www.example.com/test-page'));

        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getBase')
            ->willReturn(new Uri('https://www.example.com'));
        $siteMock->method('getRouter')
            ->willReturn($routerMock);

        $siteFinderMock = $this->createMock(SiteFinder::class);
        $siteFinderMock->method('getSiteByPageId')
            ->with(42)
            ->willReturn($siteMock);

        $resolverMock          = $this->createMock(PageContentElementResolverInterface::class);
        $typoScriptServiceMock = $this->createMock(TypoScriptServiceInterface::class);

        $indexerMock = $this->createMock(PageIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('pages');

        $indexingServiceMock = $this->createMock(IndexingService::class);
        $indexingServiceMock->method('isIncludeContentElements')
            ->willReturn(false);

        $record   = ['uid' => 42, 'pid' => 0, 'SYS_LASTCHANGED' => 1700000000];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderMock,
            $resolverMock,
            $typoScriptServiceMock,
        );
        $listener($event);

        self::assertSame('www.example.com', $document->getFields()['site']);
        self::assertSame('https://www.example.com/test-page', $document->getFields()['url']);
        self::assertSame(1700000000, $document->getFields()['changed']);
        self::assertArrayNotHasKey('categories', $document->getFields());
    }

    /**
     * Tests that the listener falls back to a NullSite when the
     * SiteFinder throws a SiteNotFoundException.
     */
    #[Test]
    public function invokeUsesNullSiteWhenSiteNotFound(): void
    {
        $siteFinderMock = $this->createMock(SiteFinder::class);
        $siteFinderMock->method('getSiteByPageId')
            ->willThrowException(new SiteNotFoundException('Not found'));

        $resolverMock          = $this->createMock(PageContentElementResolverInterface::class);
        $typoScriptServiceMock = $this->createMock(TypoScriptServiceInterface::class);

        $indexerMock = $this->createMock(PageIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('pages');

        $indexingServiceMock = $this->createMock(IndexingService::class);
        $indexingServiceMock->method('isIncludeContentElements')
            ->willReturn(false);

        $record   = ['uid' => 42, 'pid' => 0, 'SYS_LASTCHANGED' => 0];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderMock,
            $resolverMock,
            $typoScriptServiceMock,
        );
        $listener($event);

        // NullSite returns empty host
        self::assertSame('', $document->getFields()['site']);
        // No 'url' field since NullSite is not instanceof Site
        self::assertArrayNotHasKey('url', $document->getFields());
        // SYS_LASTCHANGED is 0, so 'changed' field should not be set
        self::assertArrayNotHasKey('changed', $document->getFields());
    }

    /**
     * Tests that the listener adds content element text to the document
     * when includeContentElements is enabled on the indexing service.
     */
    #[Test]
    public function invokeAddsContentElementsWhenIncludeContentEnabled(): void
    {
        $routerMock = $this->createMock(RouterInterface::class);
        $routerMock->method('generateUri')
            ->willReturn(new Uri('https://www.example.com/page'));

        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getBase')
            ->willReturn(new Uri('https://www.example.com'));
        $siteMock->method('getRouter')
            ->willReturn($routerMock);

        $siteFinderMock = $this->createMock(SiteFinder::class);
        $siteFinderMock->method('getSiteByPageId')
            ->willReturn($siteMock);

        $resolverMock = $this->createMock(PageContentElementResolverInterface::class);
        $resolverMock
            ->expects(self::once())
            ->method('resolve')
            ->with(42, [])
            ->willReturn([
                ['CType' => 'text', 'bodytext' => 'Hello World'],
                ['CType' => 'textmedia', 'bodytext' => 'More content here'],
            ]);

        $typoScriptServiceMock = $this->createMock(TypoScriptServiceInterface::class);
        $typoScriptServiceMock->method('getFieldMappingByType')
            ->with('tt_content')
            ->willReturn(['bodytext' => 'bodytext']);

        $indexerMock = $this->createMock(PageIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('pages');

        $indexingServiceMock = $this->createMock(IndexingService::class);
        $indexingServiceMock->method('isIncludeContentElements')
            ->willReturn(true);
        $indexingServiceMock->method('getContentElementTypes')
            ->willReturn('');

        $record   = ['uid' => 42, 'pid' => 0, 'SYS_LASTCHANGED' => 0];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderMock,
            $resolverMock,
            $typoScriptServiceMock,
        );
        $listener($event);

        self::assertArrayHasKey('content', $document->getFields());
        self::assertStringContainsString('Hello World', $document->getFields()['content']);
        self::assertStringContainsString('More content here', $document->getFields()['content']);
    }

    /**
     * Tests that the listener passes the colPos values excluded via TypoScript
     * for the page indexer on to the resolver, including the value 0, which
     * must not be dropped as if nothing had been configured.
     */
    #[Test]
    public function invokeExcludesConfiguredColPos(): void
    {
        $routerMock = $this->createMock(RouterInterface::class);
        $routerMock->method('generateUri')
            ->willReturn(new Uri('https://www.example.com/page'));

        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getBase')
            ->willReturn(new Uri('https://www.example.com'));
        $siteMock->method('getRouter')
            ->willReturn($routerMock);

        $siteFinderMock = $this->createMock(SiteFinder::class);
        $siteFinderMock->method('getSiteByPageId')
            ->willReturn($siteMock);

        $resolverMock = $this->createMock(PageContentElementResolverInterface::class);
        $resolverMock
            ->expects(self::once())
            ->method('resolve')
            ->with(42, [0, 9999])
            ->willReturn([
                ['CType' => 'text', 'bodytext' => 'Visible content'],
            ]);

        $typoScriptServiceMock = $this->createMock(TypoScriptServiceInterface::class);
        $typoScriptServiceMock->method('getFieldMappingByType')
            ->with('tt_content')
            ->willReturn(['bodytext' => 'bodytext']);
        $typoScriptServiceMock->method('getExcludedColPos')
            ->with('pages')
            ->willReturn([0, 9999]);

        $indexerMock = $this->createMock(PageIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('pages');

        $indexingServiceMock = $this->createMock(IndexingService::class);
        $indexingServiceMock->method('isIncludeContentElements')
            ->willReturn(true);
        $indexingServiceMock->method('getContentElementTypes')
            ->willReturn('');

        $record   = ['uid' => 42, 'pid' => 0, 'SYS_LASTCHANGED' => 0];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderMock,
            $resolverMock,
            $typoScriptServiceMock,
        );

        $listener($event);

        self::assertArrayHasKey('content', $document->getFields());
        self::assertStringContainsString('Visible content', $document->getFields()['content']);
    }

    /**
     * Tests that the listener does not add content when the
     * TypoScript field mapping for tt_content is empty.
     */
    #[Test]
    public function invokeDoesNotAddContentWhenFieldMappingEmpty(): void
    {
        $routerMock = $this->createMock(RouterInterface::class);
        $routerMock->method('generateUri')
            ->willReturn(new Uri('https://www.example.com/page'));

        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getBase')
            ->willReturn(new Uri('https://www.example.com'));
        $siteMock->method('getRouter')
            ->willReturn($routerMock);

        $siteFinderMock = $this->createMock(SiteFinder::class);
        $siteFinderMock->method('getSiteByPageId')
            ->willReturn($siteMock);

        $resolverMock = $this->createMock(PageContentElementResolverInterface::class);
        $resolverMock
            ->expects(self::never())
            ->method('resolve');

        $typoScriptServiceMock = $this->createMock(TypoScriptServiceInterface::class);
        $typoScriptServiceMock->method('getFieldMappingByType')
            ->with('tt_content')
            ->willReturn([]);

        $indexerMock = $this->createMock(PageIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('pages');

        $indexingServiceMock = $this->createMock(IndexingService::class);
        $indexingServiceMock->method('isIncludeContentElements')
            ->willReturn(true);

        $record   = ['uid' => 42, 'pid' => 0, 'SYS_LASTCHANGED' => 0];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderMock,
            $resolverMock,
            $typoScriptServiceMock,
        );
        $listener($event);

        // content field is not set (null removes field), or key does not exist
        self::assertArrayNotHasKey('content', $document->getFields());
    }

    /**
     * Tests that the content holds only the mapped fields of the selected
     * content element types, in the order of the field mapping.
     */
    #[Test]
    public function invokeConcatenatesOnlyMappedFieldsOfSelectedTypes(): void
    {
        $content = $this->buildContent(
            'text',
            [
                ['uid' => 1, 'CType' => 'text', 'colPos' => 0, 'bodytext' => 'First body', 'header' => 'First header'],
                ['uid' => 2, 'CType' => 'textmedia', 'colPos' => 0, 'header' => 'Media', 'bodytext' => 'Media body'],
                ['uid' => 3, 'CType' => 'text', 'colPos' => 0, 'header' => 'Second header', 'bodytext' => null],
            ],
        );

        self::assertSame('First header First body Second header', $content);
    }

    /**
     * Tests that elements of every content element type are taken when the
     * indexing service selects none.
     */
    #[Test]
    public function invokeTakesEveryTypeWhenNoneIsSelected(): void
    {
        $content = $this->buildContent(
            '',
            [
                ['uid' => 1, 'CType' => 'text', 'colPos' => 0, 'header' => 'Text', 'bodytext' => 'Body'],
                ['uid' => 2, 'CType' => 'textmedia', 'colPos' => 0, 'header' => 'Media', 'bodytext' => 'More'],
            ],
        );

        self::assertSame('Text Body Media More', $content);
    }

    /**
     * Returns the content the listener builds from the resolved rows, with the
     * columns header and bodytext mapped.
     *
     * @param string                                     $selectedTypes The CTypes of the indexing service
     * @param list<array<string, int|float|string|null>> $rows          The rows the resolver returns
     */
    private function buildContent(string $selectedTypes, array $rows): ?string
    {
        $resolverStub = self::createStub(PageContentElementResolverInterface::class);
        $resolverStub->method('resolve')
            ->willReturn($rows);

        $typoScriptServiceStub = self::createStub(TypoScriptServiceInterface::class);
        $typoScriptServiceStub->method('getFieldMappingByType')
            ->willReturn(['header' => 'title', 'bodytext' => 'description']);

        $indexingServiceStub = self::createStub(IndexingService::class);
        $indexingServiceStub->method('isIncludeContentElements')
            ->willReturn(true);
        $indexingServiceStub->method('getContentElementTypes')
            ->willReturn($selectedTypes);

        $siteFinderStub = self::createStub(SiteFinder::class);
        $siteFinderStub->method('getSiteByPageId')
            ->willThrowException(new SiteNotFoundException('Not found'));

        $indexerStub = self::createStub(PageIndexer::class);
        $record      = ['uid' => 42, 'pid' => 0];
        $document    = new Document($indexerStub, $record);

        $listener = new UpdateAssembledPageDocumentEventListener(
            $siteFinderStub,
            $resolverStub,
            $typoScriptServiceStub,
        );
        $listener(new AfterDocumentAssembledEvent($document, $indexerStub, $indexingServiceStub, $record));

        return $document->getFields()['content'] ?? null;
    }
}
