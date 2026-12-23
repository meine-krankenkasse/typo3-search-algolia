<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\DataHandling;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\IndexingServiceRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Repository\QueueItemRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionException;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\FileIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\ShownFileFinder;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Registry;

use function array_diff;
use function array_push;
use function is_array;

/**
 * Queues the files that content started to show since the previous call, and removes the
 * documents of those that no content shows any longer, unless an indexing service still
 * accepts the file, for example through a file collection.
 *
 * Many changes decide whether a file is shown, for example a save, a deletion, a restricted
 * page or a start time. Comparing the result covers all of them.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
final readonly class ShownFileRequeuer
{
    /**
     * The start of the registry key of the files an indexing service showed at the previous
     * call, followed by the UID of the service.
     */
    private const string REGISTRY_KEY_PREFIX = 'shown-files-';

    /**
     * Constructor.
     *
     * @param IndexingServiceRepository $indexingServiceRepository The repository of the indexing services
     * @param ShownFileFinder           $shownFileFinder           Finds the files that content shows
     * @param QueueItemRepository       $queueItemRepository       The repository of the queued files
     * @param IndexerFactory            $indexerFactory            The factory of the indexer that knows the file collections
     * @param RecordHandlerInterface    $recordHandler             Queues the files and removes their documents
     * @param Registry                  $registry                  The registry that keeps the files of the previous call
     * @param LoggerInterface           $logger                    The logger for a call that changes nothing
     */
    public function __construct(
        private IndexingServiceRepository $indexingServiceRepository,
        private ShownFileFinder $shownFileFinder,
        private QueueItemRepository $queueItemRepository,
        private IndexerFactory $indexerFactory,
        private RecordHandlerInterface $recordHandler,
        private Registry $registry,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Updates the files whose state changed since the previous call.
     *
     * The first call for an indexing service queues all of its shown files. A service that no
     * longer includes shown files counts as one whose content shows none, so the documents of
     * the files of the previous call that it does not accept otherwise are removed.
     *
     * A service that neither includes shown files nor has a selected file collection is left
     * alone, once the files of its previous call are handled. Queued as a whole it takes the
     * files of every collection, but it accepts none of them on its own, so its documents would
     * be removed.
     *
     * Nothing changes for any file when the shown files cannot be determined for one of the
     * services, because a changed file is offered to all others. The files that wait in the
     * queue must not be indexed then, because their content can be restricted by now.
     *
     * @return bool TRUE if the shown files of every indexing service are known
     */
    public function requeue(): bool
    {
        $fileIndexer = $this->indexerFactory->makeInstanceByType(FileIndexer::TABLE);

        if (!($fileIndexer instanceof FileIndexer)) {
            return true;
        }

        $changed               = [];
        $shownFiles            = [];
        $unaffectedServiceUids = [];

        /** @var IndexingService $indexingService */
        foreach ($this->indexingServiceRepository->findAllByTableName(FileIndexer::TABLE) as $indexingService) {
            try {
                $shown = $this->shownFileFinder->findMetadataUids($indexingService);
            } catch (AccessRestrictionException $exception) {
                $this->logger->error(
                    'The files shown in content could not be determined',
                    [
                        'serviceUid' => $indexingService->getUid(),
                        'exception'  => $exception,
                    ],
                );

                return false;
            }

            $registryKey     = self::REGISTRY_KEY_PREFIX . $indexingService->getUid();
            $previouslyShown = $this->registry->get(Constants::EXTENSION_NAME, $registryKey);

            if (!is_array($previouslyShown)) {
                $previouslyShown = [];
            }

            $shownFiles[$registryKey] = $shown;

            if (
                !$indexingService->isIncludeShownFiles()
                && ($previouslyShown === [])
                && ($indexingService->getFileCollections() === '')
            ) {
                $unaffectedServiceUids[] = (int) $indexingService->getUid();
            }

            array_push(
                $changed,
                ...array_diff($shown, $previouslyShown),
                ...array_diff($previouslyShown, $shown),
                ...$this->findQueuedFilesToRemove($indexingService, $fileIndexer, $shown),
            );
        }

        if ($changed === []) {
            return true;
        }

        // Files belong to no page, so no root page is named
        $this->recordHandler->updateRecordsInQueue(
            0,
            FileIndexer::TABLE,
            $changed,
            unaffectedServiceUids: $unaffectedServiceUids,
        );

        foreach ($shownFiles as $registryKey => $shown) {
            $this->registry->set(Constants::EXTENSION_NAME, $registryKey, $shown);
        }

        return true;
    }

    /**
     * Returns the files that wait in the queue of an indexing service although neither content
     * nor a selected file collection holds them. The comparison with the previous call misses
     * such a file when no call has seen it as shown, for example because it was queued and lost
     * its content between two calls, or because its collection was deselected.
     *
     * @param IndexingService $indexingService The file indexing service
     * @param FileIndexer     $fileIndexer     The indexer of the files
     * @param int[]           $shown           The files that content shows
     *
     * @return int[] The UIDs of the file metadata, empty while the service does not include shown files
     */
    private function findQueuedFilesToRemove(
        IndexingService $indexingService,
        FileIndexer $fileIndexer,
        array $shown,
    ): array {
        if (!$indexingService->isIncludeShownFiles()) {
            return [];
        }

        $queued = $this->queueItemRepository
            ->findRecordUidsToIndex($indexingService, FileIndexer::TABLE);

        return $fileIndexer->findUidsOutsideOfCollections(
            array_diff($queued, $shown),
            $indexingService,
        );
    }
}
