<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\Configuration;

use MeineKrankenkasse\Typo3SearchAlgolia\Constants;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Functional test for the settings that the backend offers for the extension.
 *
 * @author  Rico Sonntag <rico.sonntag@lufox.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://github.com/meine-krankenkasse/typo3-search-algolia
 */
#[CoversNothing]
final class ExtensionConfigurationTemplateTest extends AbstractFunctionalTestCase
{
    /**
     * Tests that the settings are offered without a value, so that the defaults and a
     * constructor argument keep applying, and that credentials set in PHP stay.
     */
    #[Test]
    public function theBackendSettingsStartEmptyAndKeepTheCredentials(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Constants::EXTENSION_NAME] = ['apiKey' => 'secret'];

        $extensionConfiguration = $this->get(ExtensionConfiguration::class);
        $extensionConfiguration->synchronizeExtConfTemplateWithLocalConfiguration(Constants::EXTENSION_NAME);

        $configuration = $extensionConfiguration->get(Constants::EXTENSION_NAME);

        self::assertIsArray($configuration);
        self::assertSame('', $configuration['fileContentMaxBytes'] ?? null);
        self::assertSame('', $configuration['recurringLinesMinPages'] ?? null);
        self::assertSame('secret', $configuration['apiKey'] ?? null);
    }
}
