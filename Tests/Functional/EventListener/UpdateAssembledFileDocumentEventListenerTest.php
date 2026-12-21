<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\EventListener;

use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\AfterDocumentAssembledEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\UpdateAssembledFileDocumentEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\Model\Document;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\FileIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\StorageRepository;

use function strlen;

/**
 * Functional test for the file document listener as the container builds it.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://github.com/meine-krankenkasse/typo3-search-algolia
 */
#[CoversNothing]
final class UpdateAssembledFileDocumentEventListenerTest extends AbstractFunctionalTestCase
{
    /**
     * The PDF that the test instance provides in its file storage.
     *
     * @var array<string, non-empty-string>
     */
    protected array $pathsToProvideInTestInstance = [
        'typo3conf/ext/typo3_search_algolia/Tests/Unit/EventListener/Fixtures/pdf-exceeding-default-limit.pdf' => 'fileadmin/long.pdf',
    ];

    /**
     * Tests that the listener from the container reads the limit of the extension configuration.
     */
    #[Test]
    public function theListenerFromTheContainerReadsTheConfiguredByteLimit(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['fileContentMaxBytes'] = '100';

        $storageRepository = $this->get(StorageRepository::class);
        $storage           = $storageRepository->findByUid(
            $storageRepository->createLocalStorage('fileadmin', 'fileadmin', 'relative', default: true),
        );

        self::assertNotNull($storage);

        $file = $storage->getFile('long.pdf');
        self::assertInstanceOf(File::class, $file);

        $record   = ['uid' => 1, 'file' => $file->getUid()];
        $indexer  = self::createStub(FileIndexer::class);
        $document = new Document($indexer, $record);
        $listener = $this->get(UpdateAssembledFileDocumentEventListener::class);

        $listener(new AfterDocumentAssembledEvent($document, $indexer, new IndexingService(), $record));

        self::assertSame(100, strlen((string) $document->getFields()['content']));
    }
}
