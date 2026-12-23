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
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\ShowsFilesInContentTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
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
    use ShowsFilesInContentTrait;

    /**
     * Imports the content elements and the file indexing service, and logs an admin in.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (
            [
                'be_users',
                'pages',
                'tt_content',
                'tx_typo3searchalgolia_domain_model_searchengine',
                'tx_typo3searchalgolia_domain_model_indexingservice',
            ] as $table
        ) {
            $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Database/' . $table . '.csv');
        }

        $this->includeShownFiles();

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
     * Returns the entries that the provider adds to the context menu of a file.
     *
     * @param File $file The file
     *
     * @return array<string, array<string, string|string[]>> The entries by their name
     */
    private function getItems(File $file): array
    {
        $provider = $this->get(QueueProvider::class);
        $provider->setContext('sys_file', $file->getCombinedIdentifier());

        return $provider->addItems([]);
    }
}
