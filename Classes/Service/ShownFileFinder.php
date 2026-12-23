<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service;

use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\FileRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\ContentIndexer;

/**
 * Finds the files that public content elements show, embedded or linked.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
final readonly class ShownFileFinder
{
    /**
     * Constructor.
     *
     * @param IndexerFactory    $indexerFactory    The factory of the indexer that knows the public content elements
     * @param FileRepository    $fileRepository    The repository that finds the files of the content elements
     * @param TypoScriptService $typoScriptService The service that knows the allowed file extensions
     */
    public function __construct(
        private IndexerFactory $indexerFactory,
        private FileRepository $fileRepository,
        private TypoScriptService $typoScriptService,
    ) {
    }

    /**
     * Returns the files shown by the content elements on the pages of an indexing service.
     *
     * A content element counts when the content element indexer would take it, whatever its
     * type is.
     *
     * @param IndexingService $indexingService The file indexing service
     *
     * @return int[] The UIDs of the file metadata, empty while the service does not include shown files
     *
     * @throws AccessRestrictionException If it cannot be decided which content elements are public
     */
    public function findMetadataUids(IndexingService $indexingService): array
    {
        if (!$indexingService->isIncludeShownFiles()) {
            return [];
        }

        // A service for files has a selection of content element types too, which the backend
        // fills with the default although it does not offer the field
        $contentIndexingService = clone $indexingService;
        $contentIndexingService->setContentElementTypes('');

        $contentIndexer = $this->indexerFactory
            ->makeInstanceByType(ContentIndexer::TABLE)
            ?->withIndexingService($contentIndexingService)
            ->withExcludeHiddenPages(true);

        if (!($contentIndexer instanceof InScopeRecordUidProviderInterface)) {
            return [];
        }

        return $this->fileRepository
            ->findMetadataUidsShownByContent(
                $contentIndexer->findRecordUidsInScope(),
                $this->typoScriptService->getAllowedFileExtensions(),
            );
    }
}
