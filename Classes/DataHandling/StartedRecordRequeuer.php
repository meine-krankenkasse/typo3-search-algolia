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
use MeineKrankenkasse\Typo3SearchAlgolia\Event\DataHandlerRecordUpdateEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\IndexerRegistry;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\RecordRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Exception\Page\PageNotFoundException;
use TYPO3\CMS\Core\Registry;

use function array_column;
use function is_int;

/**
 * Handles the records whose start time was reached since the previous call like saved ones.
 *
 * Nothing is saved when a start time is reached, so without this a scheduled record would
 * stay out of the index until something else queues it.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
final readonly class StartedRecordRequeuer
{
    /**
     * The registry key of the time up to which the start times were handled.
     */
    private const string REGISTRY_KEY = 'started-records-handled-until';

    /**
     * Constructor.
     *
     * @param RecordRepositoryInterface $recordRepository The repository that finds the started records
     * @param EventDispatcherInterface  $eventDispatcher  The dispatcher for the update events of the records
     * @param Registry                  $registry         The registry that keeps the time of the previous call
     * @param Context                   $context          The context that holds the current time
     */
    public function __construct(
        private RecordRepositoryInterface $recordRepository,
        private EventDispatcherInterface $eventDispatcher,
        private Registry $registry,
        private Context $context,
    ) {
    }

    /**
     * Dispatches the update event for every record that started since the previous call.
     *
     * The first call only remembers the time. The time is remembered after the records were
     * handled, so that a call that ends with an exception is repeated by the next one. A record
     * whose access could not be decided is only logged by the record handler, so it is not
     * handled again.
     *
     * @return void
     */
    public function requeue(): void
    {
        // The start time restriction of TYPO3 compares with this time too, and not with the exact
        // current one. A record that it still leaves out is then found by the next call.
        $accessTime   = (int) $this->context->getPropertyFromAspect('date', 'accessTime');
        $handledUntil = $this->registry->get(Constants::EXTENSION_NAME, self::REGISTRY_KEY);

        if (is_int($handledUntil)) {
            foreach (array_column(IndexerRegistry::getRegisteredIndexers(), 'tableName') as $tableName) {
                $this->requeueTable($tableName, $handledUntil);
            }
        }

        $this->registry->set(Constants::EXTENSION_NAME, self::REGISTRY_KEY, $accessTime);
    }

    /**
     * Dispatches the update event for the started records of a table.
     *
     * The event names the start time as the changed field, so that the subpages of a page that
     * extends its state are decided as well.
     *
     * @param string $tableName    The table of the records
     * @param int    $handledUntil The time after which the records have started
     *
     * @return void
     */
    private function requeueTable(
        string $tableName,
        int $handledUntil,
    ): void {
        $startTimes = $this->recordRepository
            ->findStartTimesSince($tableName, $handledUntil);

        foreach ($startTimes as $recordUid => $startTime) {
            try {
                $this->eventDispatcher
                    ->dispatch(
                        new DataHandlerRecordUpdateEvent(
                            $tableName,
                            $recordUid,
                            ['starttime' => $startTime],
                        ),
                    );
            } catch (PageNotFoundException) {
                // A record without its page belongs to no site. It is skipped, because every
                // later run of the queue worker would end at it as well.
                continue;
            }
        }
    }
}
