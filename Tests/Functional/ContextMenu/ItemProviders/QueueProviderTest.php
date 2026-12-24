<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\ContextMenu\ItemProviders;

use MeineKrankenkasse\Typo3SearchAlgolia\ContextMenu\ItemProviders\QueueProvider;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersEventListenerTrait;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\ShowsFilesInContentTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\File;

/**
 * Functional tests for QueueProvider.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Lufox Digital https://www.lufox.de
 * @link    https://www.lufox.de
 */
#[CoversClass(QueueProvider::class)]
final class QueueProviderTest extends AbstractFunctionalTestCase
{
    use RegistersEventListenerTrait;
    use ShowsFilesInContentTrait;

    /**
     * Imports the content elements and the file indexing service, and logs an admin in.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/be_users.csv');
        $this->importContentAndIncludeShownFiles();

        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)
            ->createFromUserPreferences($this->setUpBackendUser(1));
    }

    /**
     * Tests that a file can be queued by hand when content shows it, and not otherwise.
     */
    #[Test]
    public function theEntryIsOfferedForAFileThatContentShows(): void
    {
        $shown = $this->createFile('shown.pdf');
        $this->embedFile($shown, 1);

        self::assertArrayHasKey('algolia_enqueue_one', $this->getItems($shown));
        self::assertArrayNotHasKey('algolia_enqueue_one', $this->getItems($this->createFile('unused.pdf')));
    }

    /**
     * Tests that only the entry of the extension is missing when a listener fails, and that
     * the context menu keeps the entries of the other providers.
     */
    #[Test]
    public function theContextMenuStaysWhenAListenerFails(): void
    {
        $file = $this->createFile('shown.pdf');
        $this->embedFile($file, 1);

        $this->registerEventListener(
            BeforeContentElementIndexedEvent::class,
            static function (): never {
                throw new RuntimeException('The rule cannot be read');
            },
        );

        $items = $this->getItems($file, ['info' => []]);

        self::assertArrayHasKey('info', $items);
        self::assertArrayNotHasKey('algolia_enqueue_one', $items);
    }

    /**
     * Returns the entries of the context menu of a file after the provider added its own.
     *
     * @param File                                          $file  The file
     * @param array<string, array<string, string|string[]>> $items The entries of the other providers
     *
     * @return array<string, array<string, string|string[]>> The entries by their name
     */
    private function getItems(File $file, array $items = []): array
    {
        $provider = $this->get(QueueProvider::class);
        $provider->setContext('sys_file', $file->getCombinedIdentifier());

        return $provider->addItems($items);
    }
}
