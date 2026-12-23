<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\EventListener;

use MeineKrankenkasse\Typo3SearchAlgolia\ContentExtractor;
use MeineKrankenkasse\Typo3SearchAlgolia\Domain\Model\IndexingService;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\AfterDocumentAssembledEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent;
use MeineKrankenkasse\Typo3SearchAlgolia\EventListener\UpdateAssembledPageDocumentEventListener;
use MeineKrankenkasse\Typo3SearchAlgolia\Model\Document;
use MeineKrankenkasse\Typo3SearchAlgolia\Repository\ContentRepository;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicy;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Access\AccessRestrictionPolicyInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\InlineChildFields;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Content\PageContentElementResolver;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\AbstractIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\Indexer\PageIndexer;
use MeineKrankenkasse\Typo3SearchAlgolia\Service\TypoScriptServiceInterface;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AbstractFunctionalTestCase;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\AddsContentElementTypesTrait;
use MeineKrankenkasse\Typo3SearchAlgolia\Tests\Functional\RegistersContentElementListenerTrait;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Functional tests for the content of a page record, built from database rows
 * by the repository, the resolver and the page listener.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(UpdateAssembledPageDocumentEventListener::class)]
#[UsesClass(AbstractIndexer::class)]
#[UsesClass(AccessRestrictionPolicy::class)]
#[UsesClass(AfterDocumentAssembledEvent::class)]
#[UsesClass(BeforeContentElementIndexedEvent::class)]
#[UsesClass(BeforeInlineChildrenFollowedEvent::class)]
#[UsesClass(ContentExtractor::class)]
#[UsesClass(ContentRepository::class)]
#[UsesClass(Document::class)]
#[UsesClass(InlineChildFields::class)]
#[UsesClass(PageContentElementResolver::class)]
final class PageContentTest extends AbstractFunctionalTestCase
{
    use AddsContentElementTypesTrait;
    use RegistersContentElementListenerTrait;

    /**
     * Adds the content element types with inline children.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->addContentElementTypes();
    }

    /**
     * Returns content element rows, the selected content element types and the
     * content of the page record.
     *
     * @return iterable<string, array{array<int, array<string, int|string>>, string, string|null}>
     */
    public static function pageProvider(): iterable
    {
        $accordion = ['CType' => 'test_accordion'];
        $child     = ['colPos' => self::EXCLUDED, 'tx_test_parent' => 10];
        $both      = 'Element 10 Element 11';

        yield 'page without elements' => [[], '', null];

        yield 'open, no parent' => [[10 => []], '', 'Element 10'];

        yield 'text after a mapped field without a column' => [
            [10 => ['bodytext' => 'Text 10']],
            '',
            'Element 10 Text 10',
        ];

        yield 'excluded, no parent' => [[10 => ['colPos' => self::EXCLUDED]], '', null];

        yield 'open, parent field set, parent hidden' => [
            [10 => $accordion + ['hidden' => 1], 11 => ['tx_test_parent' => 10]],
            '',
            'Element 11',
        ];

        yield 'excluded child of a taken parent with the field' => [[10 => $accordion, 11 => $child], '', $both];

        foreach (self::UNAVAILABLE as $label => $state) {
            yield 'excluded child, parent ' . $label => [[10 => $accordion + $state, 11 => $child], '', null];

            yield 'excluded child ' . $label . ', parent taken' => [
                [10 => $accordion, 11 => $child + $state],
                '',
                'Element 10',
            ];
        }

        yield 'excluded child, parent type without the field' => [[10 => [], 11 => $child], '', 'Element 10'];

        yield 'excluded child, parent on another page' => [
            [10 => $accordion + ['pid' => 3], 11 => $child],
            '',
            null,
        ];

        yield 'excluded child of an excluded child, whole chain taken' => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
                11 => $child,
                20 => $accordion,
            ],
            '',
            'Element 10 Element 11 Element 20',
        ];

        yield 'excluded child of an excluded child, grandparent hidden' => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 20],
                11 => $child,
                20 => $accordion + ['hidden' => 1],
            ],
            '',
            null,
        ];

        yield 'excluded child with a user group' => [
            [10 => $accordion, 11 => $child + ['fe_group' => '1']],
            '',
            'Element 10',
        ];

        yield 'excluded child with fe_group -1' => [
            [10 => $accordion, 11 => $child + ['fe_group' => '-1']],
            '',
            $both,
        ];

        // A restricted element is left out itself, and everything it holds with it
        yield 'excluded child, parent with a user group' => [
            [10 => $accordion + ['fe_group' => '1'], 11 => $child],
            '',
            null,
        ];

        $overrideChild = ['colPos' => self::EXCLUDED, 'tx_test_override_parent' => 10];

        yield 'relation of one type only, open parent' => [
            [10 => ['CType' => 'test_override'], 11 => $overrideChild],
            '',
            $both,
        ];

        yield 'relation of one type only, parent with a user group' => [
            [10 => ['CType' => 'test_override', 'fe_group' => '1'], 11 => $overrideChild],
            '',
            null,
        ];

        $partialChild = ['colPos' => self::EXCLUDED, 'tx_test_partial_parent' => 10];

        yield 'foreign field named by the type only, open parent' => [
            [10 => ['CType' => 'test_partial'], 11 => $partialChild],
            '',
            $both,
        ];

        yield 'foreign field named by the type only, parent with a user group' => [
            [
                10 => ['CType' => 'test_partial', 'fe_group' => '1'],
                11 => $partialChild,
            ],
            '',
            null,
        ];

        $typedParent = ['CType' => 'test_typed', 'fe_group' => '1'];

        yield 'child that names the table of its parent with a user group' => [
            [10 => $typedParent, 11 => ['tx_test_typed_parent' => 10, 'tx_test_typed_table' => 'tt_content']],
            '',
            null,
        ];

        yield 'child that names another table than that of the parent with a user group' => [
            [10 => $typedParent, 11 => ['tx_test_typed_parent' => 10, 'tx_test_typed_table' => 'pages']],
            '',
            'Element 11',
        ];

        yield 'excluded child, parent with fe_group -1' => [
            [10 => $accordion + ['fe_group' => '-1'], 11 => $child],
            '',
            $both,
        ];

        yield 'excluded child, user group above the open parent' => [
            [
                10 => $accordion + ['tx_test_parent' => 20],
                11 => $child,
                20 => $accordion + ['fe_group' => '1'],
            ],
            '',
            null,
        ];

        yield 'open workspace row' => [[10 => $accordion, 11 => ['t3ver_wsid' => 1]], '', 'Element 10'];

        yield 'excluded workspace row' => [
            [10 => $accordion, 11 => $child + ['t3ver_wsid' => 1]],
            '',
            'Element 10',
        ];

        yield 'excluded child, CType not selected' => [
            [10 => $accordion, 11 => $child],
            'test_accordion',
            'Element 10',
        ];

        yield 'excluded child, CType selected, CType of the parent not selected' => [
            [10 => $accordion, 11 => $child],
            'test_plain',
            'Element 11',
        ];

        yield 'two CTypes selected, a third one left out' => [
            [10 => $accordion, 11 => $child, 20 => ['CType' => 'test_cards']],
            'test_accordion,test_plain',
            $both,
        ];

        yield 'string column as foreign field' => [
            [10 => ['CType' => 'test_text'], 11 => ['colPos' => self::EXCLUDED, 'tx_test_text_parent' => '10']],
            '',
            $both,
        ];

        $columnChild = ['colPos' => self::EXCLUDED, 'tx_test_column_parent' => 10];

        yield 'field offered through a palette' => [
            [10 => ['CType' => 'test_cards'], 11 => $columnChild],
            '',
            $both,
        ];

        // test_cards and test_columns offer the same foreign field
        yield 'foreign field used by two types, parent of the second type' => [
            [10 => ['CType' => 'test_columns'], 11 => $columnChild],
            '',
            $both,
        ];

        yield 'two parent fields, one parent valid' => [
            [
                10 => ['CType' => 'test_cards'],
                11 => $columnChild + ['tx_test_parent' => 20],
                20 => $accordion + ['hidden' => 1],
            ],
            '',
            $both,
        ];

        yield "excluded rows that are each other's parent" => [
            [
                10 => $accordion + ['colPos' => self::EXCLUDED, 'tx_test_parent' => 11],
                11 => $accordion + $child,
            ],
            '',
            null,
        ];
    }

    /**
     * The content of the page record holds the text of those elements taken for the
     * page whose type is selected and that an anonymous visitor can see. A mapped
     * field that the table does not have adds nothing.
     *
     * @param array<int, array<string, int|string>> $rows          The column values of the elements by UID
     * @param string                                $selectedTypes The selected content element types, all if empty
     * @param string|null                           $expected      The content of the page record
     */
    #[Test]
    #[DataProvider('pageProvider')]
    public function invokeIndexesTheTextOfTheTakenElements(array $rows, string $selectedTypes, ?string $expected): void
    {
        $this->insertElements($rows);

        $this->assertContentOfThePageRecord($expected, $selectedTypes);
    }

    /**
     * Tests that the text of a content element that a listener excludes is left out, while
     * the element it holds is decided on its own.
     */
    #[Test]
    public function invokeLeavesOutTheElementsAListenerExcludes(): void
    {
        $this->insertElements(
            [
                10 => ['CType' => 'test_accordion'],
                11 => ['colPos' => self::EXCLUDED, 'tx_test_parent' => 10],
                12 => [],
            ],
        );
        $this->excludeContentElements([10]);

        $this->assertContentOfThePageRecord('Element 11 Element 12', '');
    }

    /**
     * Assembles the document of the page and compares its content.
     *
     * @param string|null $expected      The content of the page record
     * @param string      $selectedTypes The selected content element types, all if empty
     */
    private function assertContentOfThePageRecord(
        ?string $expected,
        string $selectedTypes,
    ): void {
        $typoScriptService = self::createStub(TypoScriptServiceInterface::class);
        $typoScriptService->method('getFieldMappingByType')
            ->willReturn(['header' => 'title', 'tx_test_no_column' => 'other', 'bodytext' => 'content']);
        $typoScriptService->method('getExcludedColPos')
            ->willReturn([self::EXCLUDED]);

        $indexingService = self::createStub(IndexingService::class);
        $indexingService->method('isIncludeContentElements')
            ->willReturn(true);
        $indexingService->method('getContentElementTypes')
            ->willReturn($selectedTypes);

        $indexer  = self::createStub(PageIndexer::class);
        $record   = ['uid' => self::PAGE, 'pid' => 0];
        $document = new Document($indexer, $record);

        $listener = new UpdateAssembledPageDocumentEventListener(
            $this->get(SiteFinder::class),
            new PageContentElementResolver(
                new ContentRepository($this->getConnectionPool()),
                new InlineChildFields(),
                $this->get(EventDispatcherInterface::class),
            ),
            $typoScriptService,
            $this->get(AccessRestrictionPolicyInterface::class),
        );

        $listener(new AfterDocumentAssembledEvent($document, $indexer, $indexingService, $record));

        self::assertSame($expected, $document->getFields()['content'] ?? null);
    }
}
