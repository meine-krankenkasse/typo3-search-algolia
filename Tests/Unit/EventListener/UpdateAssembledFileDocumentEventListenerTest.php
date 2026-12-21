<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit\EventListener;

use Exception;
use MeineKrankenkasse\Typo3SearchAlgolia\ContentExtractor;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\AfterDocumentAssembledEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\UpdateAssembledFileDocumentEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\Model\Document;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\FileIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\PageIndexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileRepository;
use TYPO3\CMS\Core\Resource\ResourceStorage;

use function file_get_contents;
use function mb_check_encoding;
use function strlen;

/**
 * Unit tests for UpdateAssembledFileDocumentEventListener.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(UpdateAssembledFileDocumentEventListener::class)]
#[UsesClass(AfterDocumentAssembledEvent::class)]
#[UsesClass(ContentExtractor::class)]
#[UsesClass(Document::class)]
final class UpdateAssembledFileDocumentEventListenerTest extends TestCase
{
    /**
     * Tests that the listener does nothing when the indexer
     * is not a FileIndexer instance.
     */
    #[Test]
    public function invokeDoesNothingForNonFileIndexer(): void
    {
        $fileRepositoryMock = $this->createMock(FileRepository::class);
        $fileRepositoryMock->expects(self::never())
            ->method('findByUid');

        $indexerMock         = self::createStub(PageIndexer::class);
        $indexingServiceMock = self::createStub(IndexingService::class);
        $record              = ['uid' => 42, 'file' => 1];
        $document            = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledFileDocumentEventListener($fileRepositoryMock, self::createStub(LoggerInterface::class));
        $listener($event);

        self::assertEmpty($document->getFields());
    }

    /**
     * Tests that the listener adds file-specific fields (extension,
     * mimeType, name, size, url) to the document.
     */
    #[Test]
    public function invokeAddsFileFieldsToDocument(): void
    {
        $storageMock = self::createStub(ResourceStorage::class);
        $storageMock->method('getDriverType')
            ->willReturn('Local');

        $fileMock = self::createStub(File::class);
        $fileMock->method('getExtension')->willReturn('pdf');
        $fileMock->method('getMimeType')->willReturn('application/pdf');
        $fileMock->method('getName')->willReturn('test-document.pdf');
        $fileMock->method('getSize')->willReturn(12345);
        $fileMock->method('getPublicUrl')->willReturn('/fileadmin/test-document.pdf');
        $fileMock->method('getStorage')->willReturn($storageMock);
        // Non-pdf returns null for content
        $fileMock->method('getContents')->willReturn('');

        $fileRepositoryMock = $this->createMock(FileRepository::class);
        $fileRepositoryMock->method('findByUid')
            ->with(5)
            ->willReturn($fileMock);

        $indexerMock = self::createStub(FileIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('sys_file_metadata');

        $indexingServiceMock = self::createStub(IndexingService::class);

        $record   = ['uid' => 42, 'file' => 5];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledFileDocumentEventListener($fileRepositoryMock, self::createStub(LoggerInterface::class));
        $listener($event);

        self::assertSame('pdf', $document->getFields()['extension']);
        self::assertSame('application/pdf', $document->getFields()['mimeType']);
        self::assertSame('test-document.pdf', $document->getFields()['name']);
        self::assertSame(12345, $document->getFields()['size']);
        self::assertSame('fileadmin/test-document.pdf', $document->getFields()['url']);
    }

    /**
     * Tests that the listener returns early without modifying
     * the document when the file repository throws an exception.
     */
    #[Test]
    public function invokeReturnsEarlyWhenFileNotFound(): void
    {
        $fileRepositoryMock = $this->createMock(FileRepository::class);
        $fileRepositoryMock->method('findByUid')
            ->with(999)
            ->willThrowException(new Exception('File not found'));

        $indexerMock         = self::createStub(FileIndexer::class);
        $indexingServiceMock = self::createStub(IndexingService::class);

        $record   = ['uid' => 42, 'file' => 999];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledFileDocumentEventListener($fileRepositoryMock, self::createStub(LoggerInterface::class));
        $listener($event);

        self::assertEmpty($document->getFields());
    }

    /**
     * Tests that the listener does not set a content field
     * for non-PDF files.
     */
    #[Test]
    public function invokeReturnsNullContentForNonPdfFile(): void
    {
        $storageMock = self::createStub(ResourceStorage::class);
        $storageMock->method('getDriverType')
            ->willReturn('Local');

        $fileMock = self::createStub(File::class);
        $fileMock->method('getExtension')->willReturn('docx');
        $fileMock->method('getMimeType')->willReturn('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $fileMock->method('getName')->willReturn('document.docx');
        $fileMock->method('getSize')->willReturn(5000);
        $fileMock->method('getPublicUrl')->willReturn('/fileadmin/document.docx');
        $fileMock->method('getStorage')->willReturn($storageMock);

        $fileRepositoryMock = $this->createMock(FileRepository::class);
        $fileRepositoryMock->method('findByUid')
            ->with(10)
            ->willReturn($fileMock);

        $indexerMock = self::createStub(FileIndexer::class);
        $indexerMock->method('getTable')
            ->willReturn('sys_file_metadata');

        $indexingServiceMock = self::createStub(IndexingService::class);

        $record   = ['uid' => 42, 'file' => 10];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        $listener = new UpdateAssembledFileDocumentEventListener($fileRepositoryMock, self::createStub(LoggerInterface::class));
        $listener($event);

        // Content is null for non-PDF files, so the field should not exist (setField with null removes the field)
        self::assertArrayNotHasKey('content', $document->getFields());
    }

    /**
     * Builds an AfterDocumentAssembledEvent, its Document, and a matching
     * FileRepository mock for a PDF file with the given identity and raw
     * PDF bytes, the setup every PDF-content extraction test needs.
     *
     * @param int    $fileUid     The sys_file UID the event's record refers to
     * @param string $fileName    The file name reported by the mocked File
     * @param int    $fileSize    The file size reported by the mocked File
     * @param string $pdfContents The raw PDF bytes returned by the mocked File's getContents()
     *
     * @return array{0: AfterDocumentAssembledEvent, 1: Document, 2: MockObject&FileRepository}
     */
    private function createPdfFileEvent(int $fileUid, string $fileName, int $fileSize, string $pdfContents): array
    {
        $storageMock = self::createStub(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');

        $fileMock = self::createStub(File::class);
        $fileMock->method('getExtension')->willReturn('pdf');
        $fileMock->method('getMimeType')->willReturn('application/pdf');
        $fileMock->method('getName')->willReturn($fileName);
        $fileMock->method('getSize')->willReturn($fileSize);
        $fileMock->method('getPublicUrl')->willReturn('/fileadmin/' . $fileName);
        $fileMock->method('getStorage')->willReturn($storageMock);
        $fileMock->method('getContents')->willReturn($pdfContents);

        $fileRepositoryMock = $this->createMock(FileRepository::class);
        $fileRepositoryMock->method('findByUid')
            ->with($fileUid)
            ->willReturn($fileMock);

        $indexerMock = self::createStub(FileIndexer::class);
        $indexerMock->method('getTable')->willReturn('sys_file_metadata');

        $indexingServiceMock = self::createStub(IndexingService::class);

        $record   = ['uid' => 42, 'file' => $fileUid];
        $document = new Document($indexerMock, $record);

        $event = new AfterDocumentAssembledEvent(
            $document,
            $indexerMock,
            $indexingServiceMock,
            $record,
        );

        return [$event, $document, $fileRepositoryMock];
    }

    /**
     * Tests that the listener extracts and sets the real text content of a
     * PDF file, proving getFileContent() actually parses the file instead
     * of always resolving to null.
     */
    #[Test]
    public function invokeExtractsRealTextContentFromAPdfFile(): void
    {
        $pdfContents = file_get_contents(__DIR__ . '/Fixtures/text-content.pdf');
        self::assertIsString($pdfContents);

        [$event, $document, $fileRepositoryMock] = $this->createPdfFileEvent(
            5,
            'text-content.pdf',
            strlen($pdfContents),
            $pdfContents,
        );

        $listener = new UpdateAssembledFileDocumentEventListener(
            $fileRepositoryMock,
            self::createStub(LoggerInterface::class),
        );

        $listener($event);

        self::assertArrayHasKey('content', $document->getFields());
        self::assertStringContainsString('Algolia Mutation Test', $document->getFields()['content']);
    }

    /**
     * Tests that the listener strips a line that recurs on every page of a
     * PDF (a repeated document title acting as a header) from the extracted
     * content field, while keeping each page's unique body text.
     */
    #[Test]
    public function invokeStripsRecurringHeaderFromPdfContent(): void
    {
        [$event, $document, $fileRepositoryMock] = $this->createPdfFileEvent(
            7,
            'satzung.pdf',
            1711,
            (string) file_get_contents(__DIR__ . '/Fixtures/pdf-with-repeated-header.pdf'),
        );

        $listener = new UpdateAssembledFileDocumentEventListener(
            $fileRepositoryMock,
            self::createStub(LoggerInterface::class),
        );

        $listener($event);

        $content = $document->getFields()['content'];

        self::assertStringNotContainsString('Satzung der Krankenkasse', $content);
        self::assertStringContainsString('Page 1 unique content marker.', $content);
        self::assertStringContainsString('Page 2 unique content marker.', $content);
        self::assertStringContainsString('Page 3 unique content marker.', $content);
        self::assertStringContainsString('Page 4 unique content marker.', $content);
    }

    /**
     * Tests that the listener correctly extracts and strips a recurring
     * header from a real-world-shaped PDF: FlateDecode-compressed content
     * streams and German umlaut text (WinAnsiEncoding), as a typical export
     * (word processor, scanner OCR) would produce, rather than the plain
     * uncompressed ASCII streams the other fixtures use.
     */
    #[Test]
    public function invokeHandlesCompressedPdfWithUmlautsCorrectly(): void
    {
        [$event, $document, $fileRepositoryMock] = $this->createPdfFileEvent(
            9,
            'satzung-umlaute.pdf',
            1481,
            (string) file_get_contents(__DIR__ . '/Fixtures/pdf-with-umlauts-compressed.pdf'),
        );

        $listener = new UpdateAssembledFileDocumentEventListener(
            $fileRepositoryMock,
            self::createStub(LoggerInterface::class),
        );

        $listener($event);

        $content = $document->getFields()['content'];

        self::assertTrue(mb_check_encoding($content, 'UTF-8'), 'Extracted content must be valid UTF-8');
        self::assertStringNotContainsString('Satzung der Krankenkasse für Versicherte', $content);
        self::assertStringContainsString('Übersicht enthält wichtige Informationen für Mitglieder.', $content);
        self::assertStringContainsString('Änderungen der Beiträge werden hier erläutert.', $content);
        self::assertStringContainsString('Zusätzliche Leistungen für Familienangehörige sind möglich.', $content);
    }

    /**
     * Tests that the listener truncates extracted PDF content that exceeds
     * the configured maximum size, so the document still gets indexed
     * instead of being rejected by the search engine as too big.
     */
    #[Test]
    public function invokeTruncatesContentExceedingConfiguredByteLimit(): void
    {
        [$event, $document, $fileRepositoryMock] = $this->createPdfFileEvent(
            8,
            'long-document.pdf',
            826,
            (string) file_get_contents(__DIR__ . '/Fixtures/pdf-exceeding-content-limit.pdf'),
        );

        // The fixture extracts to well over 50 bytes of text, so a 50-byte
        // limit forces truncation without needing an oversized fixture.
        $listener = new UpdateAssembledFileDocumentEventListener(
            $fileRepositoryMock,
            self::createStub(LoggerInterface::class),
            50,
        );

        $listener($event);

        $content = $document->getFields()['content'];

        // The cut is made on a character boundary, so at most one multi-byte
        // character is lost at the end
        self::assertLessThanOrEqual(50, strlen((string) $content));
        self::assertGreaterThanOrEqual(47, strlen((string) $content));
        self::assertTrue(mb_check_encoding($content, 'UTF-8'));
    }

    /**
     * Tests that the content is cut at the default limit when nothing else is configured.
     */
    #[Test]
    public function invokeCutsPdfContentAtTheDefaultByteLimit(): void
    {
        $content = $this->extractContent('pdf-exceeding-default-limit.pdf', []);

        self::assertSame(8000, strlen($content));
    }

    /**
     * Tests that the configured byte limit wins over the constructor argument, also when
     * it is configured as a string.
     */
    #[Test]
    public function invokeCutsPdfContentAtTheConfiguredByteLimit(): void
    {
        $content = $this->extractContent(
            'pdf-exceeding-default-limit.pdf',
            ['fileContentMaxBytes' => '100'],
            50,
        );

        // The cut is made on a character boundary and the fixture is plain ASCII
        self::assertSame(100, strlen($content));
    }

    /**
     * Provides values that are no byte limit.
     *
     * @return array<string, array{int|string|bool}>
     */
    public static function invalidByteLimits(): array
    {
        return [
            'zero'            => [0],
            'negative'        => ['-5'],
            'text'            => ['abc'],
            'number and text' => ['100abc'],
            'empty string'    => [''],
            'boolean'         => [true],
        ];
    }

    /**
     * Tests that an invalid byte limit falls back to the default.
     *
     * @param int|string|bool $value The configured value
     */
    #[Test]
    #[DataProvider('invalidByteLimits')]
    public function invokeIgnoresAnInvalidByteLimit(int|string|bool $value): void
    {
        $content = $this->extractContent('pdf-exceeding-default-limit.pdf', ['fileContentMaxBytes' => $value]);

        self::assertSame(8000, strlen($content));
    }

    /**
     * Tests that recurring lines stay in a PDF with fewer pages than configured.
     */
    #[Test]
    public function invokeKeepsRecurringLinesBelowTheConfiguredPageCount(): void
    {
        $content = $this->extractContent('pdf-with-repeated-header.pdf', ['recurringLinesMinPages' => 5]);

        self::assertStringContainsString('Satzung der Krankenkasse', $content);
    }

    /**
     * Tests that the smallest page count removes recurring lines from a PDF of two pages.
     */
    #[Test]
    public function invokeRemovesRecurringLinesFromTheSmallestConfigurablePageCount(): void
    {
        $content = $this->extractContent('pdf-two-pages-repeated-header.pdf', ['recurringLinesMinPages' => '2']);

        self::assertStringNotContainsString('Recurring title of the statute', $content);
        self::assertStringContainsString('Page 2 unique content marker.', $content);
    }

    /**
     * Tests that a PDF of two pages keeps its recurring lines when no page count is
     * configured.
     */
    #[Test]
    public function invokeKeepsRecurringLinesOfTwoPagesByDefault(): void
    {
        $content = $this->extractContent('pdf-two-pages-repeated-header.pdf', []);

        self::assertStringContainsString('Recurring title of the statute', $content);
    }

    /**
     * Tests that a page count below two is ignored, because the top and bottom lines of a
     * single page would count as recurring.
     */
    #[Test]
    public function invokeIgnoresAPageCountBelowTwo(): void
    {
        $content = $this->extractContent('text-content.pdf', ['recurringLinesMinPages' => 1]);

        self::assertStringContainsString('Algolia Mutation Test', $content);
    }

    /**
     * Tests that the default values apply when the configuration cannot be read.
     */
    #[Test]
    public function invokeUsesTheDefaultsWhenTheConfigurationCannotBeRead(): void
    {
        $content = $this->extractContent('pdf-exceeding-default-limit.pdf', new Exception('unreadable'));

        self::assertSame(8000, strlen($content));
    }

    /**
     * Tests that the default page count applies when the configuration cannot be read.
     */
    #[Test]
    public function invokeKeepsRecurringLinesOfTwoPagesWhenTheConfigurationCannotBeRead(): void
    {
        $content = $this->extractContent('pdf-two-pages-repeated-header.pdf', new Exception('unreadable'));

        self::assertStringContainsString('Recurring title of the statute', $content);
    }

    /**
     * Runs the listener for a PDF fixture and returns the extracted content.
     *
     * @param string                                   $fixture         The file name of the fixture
     * @param array<string, int|string|bool>|Exception $configuration   The extension configuration, or the failure that reading it raises
     * @param int|null                                 $maxContentBytes The limit given to the constructor, none when NULL
     *
     * @return string The extracted content
     */
    private function extractContent(
        string $fixture,
        array|Exception $configuration,
        ?int $maxContentBytes = null,
    ): string {
        [$event, $document, $fileRepositoryMock] = $this->createPdfFileEvent(
            11,
            $fixture,
            1,
            (string) file_get_contents(__DIR__ . '/Fixtures/' . $fixture),
        );

        $extensionConfiguration = self::createStub(ExtensionConfiguration::class);

        if ($configuration instanceof Exception) {
            $extensionConfiguration->method('get')->willThrowException($configuration);
        } else {
            $extensionConfiguration->method('get')->willReturn($configuration);
        }

        $arguments = [
            'fileRepository'         => $fileRepositoryMock,
            'logger'                 => self::createStub(LoggerInterface::class),
            'extensionConfiguration' => $extensionConfiguration,
        ];

        // Only a given limit is passed, so that the default of the listener applies otherwise
        if ($maxContentBytes !== null) {
            $arguments['maxContentBytes'] = $maxContentBytes;
        }

        $listener = new UpdateAssembledFileDocumentEventListener(...$arguments);

        $listener($event);

        $content = $document->getFields()['content'];

        self::assertIsString($content);

        return $content;
    }
}
