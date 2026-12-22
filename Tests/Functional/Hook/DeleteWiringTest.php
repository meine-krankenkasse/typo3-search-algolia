<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Hook;

use FilesystemIterator;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\Resource\AfterFileDeletedEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\SearchEngineFactory;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\SearchEngineInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AddsInlineChildRelationTrait;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Hook\Fixtures\NestedDeleteHook;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\Event\AfterFileDeletedEvent;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\Processing\FileDeletionAspect;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function array_map;
use function array_search;
use function file_get_contents;
use function intval;
use function is_array;
use function preg_match_all;

/**
 * Functional tests for the wiring of the delete path through the real
 * container, the real DataHandler, the hook, the event listeners and the real
 * indexers. Nothing of the extension except the search engine factory is
 * replaced, so a listener that is not registered or a service that cannot be
 * built fails here and not only in the backend.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversNothing]
final class DeleteWiringTest extends AbstractFunctionalTestCase
{
    use AddsInlineChildRelationTrait;

    /**
     * Imports the page tree, the indexing services and an admin user, and
     * queues pages 2, 3 and 4 for the page indexing service.
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/tx_typo3searchalgolia_domain_model_searchengine.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/tx_typo3searchalgolia_domain_model_indexingservice.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database/be_users.csv');

        $backendUser     = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);

        $connection = $this->getConnectionPool()
            ->getConnectionForTable('tx_typo3searchalgolia_domain_model_queueitem');

        foreach ([2, 3, 4] as $pageUid) {
            $connection->insert(
                'tx_typo3searchalgolia_domain_model_queueitem',
                [
                    'pid'         => 0,
                    'table_name'  => 'pages',
                    'record_uid'  => $pageUid,
                    'service_uid' => 1,
                ],
            );
        }
    }

    /**
     * Returns the UIDs of the pages in the indexing queue.
     *
     * @return list<int> The queued page UIDs in ascending order
     */
    private function findQueuedPageUids(): array
    {
        $queryBuilder = $this->getConnectionPool()
            ->getQueryBuilderForTable('tx_typo3searchalgolia_domain_model_queueitem');

        $recordUids = $queryBuilder
            ->select('record_uid')
            ->from('tx_typo3searchalgolia_domain_model_queueitem')
            ->where(
                $queryBuilder->expr()->eq(
                    'table_name',
                    $queryBuilder->createNamedParameter('pages'),
                ),
            )
            ->orderBy('record_uid')
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map(intval(...), $recordUids);
    }

    /**
     * Replaces the search engine factory of the container by a double that
     * records the removed documents, so no request leaves the test.
     *
     * @param list<string> $removed Receives the removed documents as table:uid
     *
     * @return void
     */
    private function recordRemovedDocuments(array &$removed): void
    {
        $searchEngine = self::createStub(SearchEngineInterface::class);
        $searchEngine
            ->method('withIndexName')
            ->willReturn($searchEngine);
        $searchEngine
            ->method('deleteManyFromIndex')
            ->willReturnCallback(
                static function (string $table, array $uids) use (&$removed): void {
                    foreach ($uids as $uid) {
                        $removed[] = $table . ':' . $uid;
                    }
                },
            );

        $searchEngineFactory = self::createStub(SearchEngineFactory::class);
        $searchEngineFactory
            ->method('makeInstanceBySearchEngineModel')
            ->willReturn($searchEngine);

        $container = $this->getContainer();

        self::assertInstanceOf(ContainerInterface::class, $container);

        // The factory is replaced before the record handler is built for the first time
        $container->set(SearchEngineFactory::class, $searchEngineFactory);
    }

    /**
     * Tests that a delete of a page through the real DataHandler removes the
     * queue rows of the page and of its subpage, and leaves the rows of the
     * pages that stay. The search engine factory is replaced by a double, so no
     * request leaves the test, and the removal from the index reaches it.
     */
    #[Test]
    public function aDeleteOfAPageRemovesTheQueueRowsOfThePageAndItsSubpage(): void
    {
        $removed = [];

        $this->recordRemovedDocuments($removed);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);

        $dataHandler->start([], ['pages' => [2 => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame([4], $this->findQueuedPageUids(), 'Only the page that stays is queued');
        self::assertContains('pages:2', $removed);
        self::assertContains('pages:3', $removed);
        self::assertNotContains('pages:4', $removed);
    }

    /**
     * Tests that a delete and a move of a content element through the real DataHandler
     * also remove the documents of its inline children that name the table of their
     * parent. The move goes to a hidden page. A child that names another table with
     * the same UID keeps its document.
     *
     * @param array<string, int> $command The command for the parent
     */
    #[Test]
    #[TestWith([['delete' => 1]], 'delete')]
    #[TestWith([['move' => 4]], 'move to a hidden page')]
    public function aCommandForAParentRemovesTheChildrenThatNameItsTable(array $command): void
    {
        $this->addInlineChildRelation(true);
        $this->get(TcaSchemaFactory::class)->rebuild($GLOBALS['TCA']);

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');

        foreach ([[10, 0, '', 1], [11, 10, 'tt_content', 0], [12, 10, 'pages', 0]] as [$uid, $parent, $parentTable, $children]) {
            $connection->insert(
                'tt_content',
                [
                    'uid'                  => $uid,
                    'pid'                  => 2,
                    'header'               => 'Element',
                    'CType'                => 'text',
                    'tx_test_children'     => $children,
                    'tx_test_parent'       => $parent,
                    'tx_test_parent_table' => $parentTable,
                ],
            );
        }

        $removed = [];

        $this->recordRemovedDocuments($removed);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);

        $dataHandler->start([], ['tt_content' => [10 => $command]]);
        $dataHandler->process_cmdmap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertContains('tt_content:10', $removed);
        self::assertContains('tt_content:11', $removed);
        self::assertNotContains('tt_content:12', $removed);
    }

    /**
     * Tests that the delete of a record is still announced as carried out when a
     * hook runs a nested DataHandler for another record while the command is in
     * progress, the way a container element extension deletes its children.
     */
    #[Test]
    public function aNestedCommandDoesNotMakeTheOuterDeleteLookRefused(): void
    {
        $removed = [];

        $this->recordRemovedDocuments($removed);

        NestedDeleteHook::reset();

        NestedDeleteHook::$triggerUid = 2;
        NestedDeleteHook::$nestedUid  = 4;

        $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][]
            = NestedDeleteHook::class;

        try {
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);

            $dataHandler->start([], ['pages' => [2 => ['delete' => 1]]]);
            $dataHandler->process_cmdmap();
        } finally {
            NestedDeleteHook::reset();
        }

        self::assertSame([], $this->findQueuedPageUids(), 'The pages of both commands are dequeued');
        self::assertContains('pages:2', $removed, 'The page of the outer command is removed');
        self::assertContains('pages:3', $removed);
        self::assertContains('pages:4', $removed);
    }

    /**
     * Tests that the listener that reacts to a deleted file is called after
     * the listener of the core that removes the processed files of the file,
     * because the listener of the extension relies on the state that listener
     * leaves. The order that this checks is the effective one. The clause in
     * the service configuration that asks for it is pinned by the unit test of
     * the listener registration, because the default order of the packages
     * already puts the core listener first.
     */
    #[Test]
    public function theFileDeletedListenerRunsAfterTheCoreListenerThatRemovesProcessedFiles(): void
    {
        $event = new AfterFileDeletedEvent(self::createStub(FileInterface::class));

        $listenerClasses = [];

        foreach ($this->get(ListenerProvider::class)->getListenersForEvent($event) as $listener) {
            $target            = is_array($listener) ? $listener[0] : $listener;
            $listenerClasses[] = $target::class;
        }

        $coreIndex      = array_search(FileDeletionAspect::class, $listenerClasses, true);
        $extensionIndex = array_search(AfterFileDeletedEventListener::class, $listenerClasses, true);

        self::assertNotFalse($coreIndex, 'The core listener is registered');
        self::assertNotFalse($extensionIndex, 'The listener of the extension is registered');
        self::assertLessThan($extensionIndex, $coreIndex);
    }

    /**
     * Tests that every listener the service configuration of the extension asks to run
     * after another one names an identifier that the listeners of the core declare. A
     * clause that names an identifier nobody declares is dropped without a message, so
     * the order the extension relies on would no longer be asked for.
     */
    #[Test]
    public function everyListenerPredecessorOfTheExtensionIsDeclaredByTheCore(): void
    {
        $extensionServices = Yaml::parseFile(ExtensionManagementUtility::extPath('typo3_search_algolia') . 'Configuration/Services.yaml');
        $coreServices      = Yaml::parseFile(ExtensionManagementUtility::extPath('core') . 'Configuration/Services.yaml', Yaml::PARSE_CUSTOM_TAGS);

        $declared = [];

        foreach ($coreServices['services'] as $service) {
            foreach ($service['tags'] ?? [] as $tag) {
                if (isset($tag['identifier'])) {
                    $declared[] = $tag['identifier'];
                }
            }
        }

        // The core declares a listener either in its service configuration or by an attribute
        $coreClasses = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(ExtensionManagementUtility::extPath('core') . 'Classes', FilesystemIterator::SKIP_DOTS),
        );

        foreach ($coreClasses as $classFile) {
            if (
                ($classFile instanceof SplFileInfo)
                && ($classFile->getExtension() === 'php')
                && (preg_match_all("/#\\[AsEventListener\\(\\s*(?:identifier:\\s*)?'([^']+)'/", (string) file_get_contents($classFile->getPathname()), $matches) > 0)
            ) {
                $declared = [...$declared, ...$matches[1]];
            }
        }

        $predecessors = [];

        foreach ($extensionServices['services'] as $service) {
            foreach ($service['tags'] ?? [] as $tag) {
                if (isset($tag['after'])) {
                    $predecessors[] = $tag['after'];
                }
            }
        }

        self::assertNotSame([], $predecessors, 'The extension asks for an order');

        foreach ($predecessors as $predecessor) {
            self::assertContains($predecessor, $declared, 'The core declares the listener ' . $predecessor);
        }
    }
}
