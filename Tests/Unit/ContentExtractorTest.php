<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Tests\Unit;

use MeineKrankenkasse\Typo3SearchAlgolia\ContentExtractor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function hrtime;
use function ini_get;
use function ini_set;
use function str_repeat;

/**
 * Unit tests for ContentExtractor.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
#[CoversClass(ContentExtractor::class)]
final class ContentExtractorTest extends TestCase
{
    /**
     * Tests that sanitizeContent() strips inline <script> blocks and their content
     * from the HTML string, leaving only the surrounding text joined by a space.
     */
    #[Test]
    public function sanitizeContentRemovesScriptBlocks(): void
    {
        $html = 'Hello <script>alert("xss")</script> World';

        self::assertSame('Hello World', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() strips inline <style> blocks and their CSS content
     * from the HTML string, leaving only the surrounding text joined by a space.
     */
    #[Test]
    public function sanitizeContentRemovesStyleBlocks(): void
    {
        $html = 'Hello <style>.foo { color: red; }</style> World';

        self::assertSame('Hello World', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() correctly removes multiline <script> and <style> blocks
     * including their full content spanning multiple lines, returning only the visible
     * text content with normalized whitespace.
     */
    #[Test]
    public function sanitizeContentRemovesMultilineScriptAndStyle(): void
    {
        $html = <<<'HTML'
            <p>Before</p>
            <script type="text/javascript">
                var x = 1;
                console.log(x);
            </script>
            <style type="text/css">
                body { margin: 0; }
            </style>
            <p>After</p>
            HTML;

        self::assertSame('Before After', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() inserts spaces between adjacent block-level elements
     * to prevent text from separate paragraphs being concatenated without a separator.
     */
    #[Test]
    public function sanitizeContentPreventsWordConcatenation(): void
    {
        $html = '<p>First</p><p>Second</p>';

        self::assertSame('First Second', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() converts non-breaking space HTML entities (&nbsp;)
     * into regular spaces and collapses consecutive non-breaking spaces into a
     * single space character.
     */
    #[Test]
    public function sanitizeContentConvertsNonBreakingSpaces(): void
    {
        $html = 'Word1&nbsp;Word2&nbsp;&nbsp;Word3';

        self::assertSame('Word1 Word2 Word3', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() removes all HTML tags including nested formatting tags
     * like <strong> and <em>, as well as structural tags like <div> and <h1>,
     * returning only the plain text content with proper spacing.
     */
    #[Test]
    public function sanitizeContentStripsAllHtmlTags(): void
    {
        $html = '<div class="wrapper"><h1>Title</h1><p>Content with <strong>bold</strong> and <em>italic</em></p></div>';

        self::assertSame('Title Content with bold and italic', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() decodes HTML entities such as &eacute;, &amp;,
     * &lt;, and &gt; into their corresponding UTF-8 characters after stripping tags.
     */
    #[Test]
    public function sanitizeContentDecodesHtmlEntities(): void
    {
        $html = 'Caf&eacute; &amp; Restaurant &lt;Gourmet&gt;';

        self::assertSame('Café & Restaurant <Gourmet>', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() normalizes all forms of whitespace (multiple spaces,
     * newlines, tabs, carriage returns) into single space characters, producing
     * a clean single-line string.
     */
    #[Test]
    public function sanitizeContentNormalizesWhitespace(): void
    {
        $html = "Word1   Word2\n\nWord3\t\tWord4\r\nWord5";

        self::assertSame('Word1 Word2 Word3 Word4 Word5', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() trims leading and trailing whitespace from the final
     * result, including whitespace that was outside or inside HTML tags at the
     * boundaries of the input string.
     */
    #[Test]
    public function sanitizeContentTrimsLeadingAndTrailingWhitespace(): void
    {
        $html = '   <p> Content </p>   ';

        self::assertSame('Content', ContentExtractor::sanitizeContent($html));
    }

    /**
     * Tests that sanitizeContent() returns an empty string when given an empty string
     * as input, confirming it handles the edge case without errors.
     */
    #[Test]
    public function sanitizeContentReturnsEmptyStringForEmptyInput(): void
    {
        self::assertSame('', ContentExtractor::sanitizeContent(''));
    }

    /**
     * Tests that sanitizeContent() correctly processes a full HTML document including
     * DOCTYPE, head section with script/style resources, and body with navigation,
     * main content, and footer. Verifies that visible text is preserved, &nbsp;
     * entities are converted, HTML entities are decoded, and all tags, scripts,
     * and styles are completely removed from the output.
     */
    #[Test]
    public function sanitizeContentHandlesComplexDocument(): void
    {
        $html = <<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <title>Test</title>
                <script src="app.js"></script>
                <style>body { font-size: 14px; }</style>
            </head>
            <body>
                <nav>Navigation</nav>
                <main>
                    <h1>Page&nbsp;Title</h1>
                    <p>First paragraph with <a href="#">link</a>.</p>
                    <p>Second paragraph with <strong>bold</strong> &amp; <em>italic</em>.</p>
                </main>
                <footer>&copy; 2024</footer>
            </body>
            </html>
            HTML;

        $result = ContentExtractor::sanitizeContent($html);

        self::assertStringContainsString('Navigation', $result);
        self::assertStringContainsString('Page Title', $result);
        self::assertStringContainsString('First paragraph with link', $result);
        self::assertStringContainsString('bold & italic', $result);
        self::assertStringNotContainsString('<', $result);
        self::assertStringNotContainsString('>', $result);
        self::assertStringNotContainsString('font-size', $result);
        self::assertStringNotContainsString('app.js', $result);
    }

    /**
     * Tests that sanitizeContent() removes a script block up to the first closing tag when
     * its code holds another script tag, and keeps the text before and after it.
     */
    #[Test]
    public function sanitizeContentHandlesNestedScriptTags(): void
    {
        $html = 'Before<script>var s = "<script>nested</script>";</script>After';

        $result = ContentExtractor::sanitizeContent($html);

        self::assertStringContainsString('Before', $result);
        self::assertStringContainsString('After', $result);
        self::assertStringNotContainsString('nested', $result);
    }

    /**
     * Tests that sanitizeContent() returns plain text input unchanged when the string
     * contains no HTML tags, entities, or special characters that require processing.
     */
    #[Test]
    public function sanitizeContentHandlesPlainTextWithoutTags(): void
    {
        $plainText = 'This is plain text without any HTML tags.';

        self::assertSame($plainText, ContentExtractor::sanitizeContent($plainText));
    }

    /**
     * Provides content with a "<" that belongs to the text or to markup and the
     * text that is expected to remain.
     *
     * @return array<string, array{string, string}>
     */
    public static function lessThanSignProvider(): array
    {
        return [
            'digit in a cell' => [
                '<td>Kinder <1 Jahr</td><td>zweite Zelle</td><p>Text danach</p>',
                'Kinder <1 Jahr zweite Zelle Text danach',
            ],
            'digit in front of a greater-than sign' => [
                '<p>unter <1 oder > 5</p>',
                'unter <1 oder > 5',
            ],
            'letter outside ASCII in front of a greater-than sign' => [
                'x<über 5 und z>3 danach',
                'x<über 5 und z>3 danach',
            ],
            'letter in front of a closing tag' => [
                '<p>x<y und mehr</p><p>Text danach</p>',
                'x<y und mehr Text danach',
            ],
            'letter in plain text' => [
                'x<y und mehr',
                'x<y und mehr',
            ],
            'letter in front of a quoted text and a tag with an attribute' => [
                '<p>x<y und "mehr</p><p class="a">Text danach</p>',
                'x<y und "mehr Text danach',
            ],
            'letter in front of a quoted text that holds a greater-than sign' => [
                '<p>x<y und z="a>b" und <b>fett</b></p>',
                'x<y und z="a>b" und fett',
            ],
            'letter in front of apostrophes and a greater-than sign' => [
                "<p>x<y, that's all</p><p>it's > 5</p>",
                "x<y, that's all it's > 5",
            ],
            'apostrophe in a text in the shape of a tag' => [
                "<p>x<y, that's all, z>3</p><p>Text danach</p>",
                'x 3 Text danach',
            ],
            'stray quote in a tag' => [
                '<p class="a"">Text</p><p>Text danach</p>',
                'Text Text danach',
            ],
            'unclosed quote in a tag' => [
                '<p class="a>Text</p><p>Text danach</p>',
                'Text Text danach',
            ],
            'apostrophe in an attribute value without quotes' => [
                "<p title=it's>Text</p><p>Text danach</p>",
                'Text Text danach',
            ],
            'both signs in a comment' => [
                'Text<!-- x<y und <p>a -- > b -> c</p> --> danach',
                'Text danach',
            ],
            'namespace tag of a word processor' => [
                '<p>Eins</p><?xml:namespace prefix = o ns = "urn:schemas-microsoft-com:office:office" /><p>Zwei <o:p></o:p></p><p>Drei</p>',
                'Eins Zwei Drei',
            ],
            'space in front of a greater-than sign' => [
                'Wert < Grenzwert und Puls > 100 danach',
                'Wert < Grenzwert und Puls > 100 danach',
            ],
            'less-than-or-equal sign in front of a greater-than sign' => [
                'a <= b und c >= 3 danach',
                'a <= b und c >= 3 danach',
            ],
            'invalid UTF-8 in front of a less-than sign' => [
                "Fieber \xFF bei <1 Jahr",
                'Fieber ? bei <1 Jahr',
            ],
            'slash behind a less-than sign in the text' => [
                'Herz </3 und x > 5 danach',
                'Herz </3 und x > 5 danach',
            ],
            'unclosed comment' => [
                'Text<!-- x > y <p>danach</p>',
                'Text',
            ],
            'less-than sign in a processing instruction' => [
                'Text<?php if ($a < 1) ?> danach',
                'Text danach',
            ],
            'unclosed processing instruction' => [
                'Text<?php danach',
                'Text',
            ],
            'unclosed declaration' => [
                'Text<!DOCTYPE danach',
                'Text',
            ],
            'tag with more attributes than the limit allows' => [
                '<p' . str_repeat(' a="1"', 101) . '>Text</p>',
                '<p' . str_repeat(' a="1"', 101) . '>Text',
            ],
            'space' => [
                '<p>x < y</p>',
                'x < y',
            ],
            'entity' => [
                '<p>x &lt;y</p>',
                'x <y',
            ],
            'attribute value with both signs' => [
                '<p title="1<2 und 3>2">Text</p>',
                'Text',
            ],
            'attribute value in single quotes' => [
                "<p title='1<2 und 3>2'>Text</p>",
                'Text',
            ],
            'attribute value without quotes' => [
                '<p class=a>Text</p>',
                'Text',
            ],
            'attribute value behind a space' => [
                '<p title =  "1<2 und 3>2">Text</p>',
                'Text',
            ],
            'attribute value behind a line break' => [
                "<p title=\n\"1<2 und 3>2\">Text</p>",
                'Text',
            ],
            'tag with many attributes' => [
                '<p' . str_repeat(' data-a="1<2"', 100) . '>Text</p>',
                'Text',
            ],
            'tag over several lines' => [
                "<p\n    class=\"a\"\n>Text</p>",
                'Text',
            ],
            'upper case, self-closing and custom elements' => [
                'Eins<BR/>Zwei<my-element>Drei</my-element>',
                'Eins Zwei Drei',
            ],
            'comment, doctype and processing instruction' => [
                '<!DOCTYPE html><?xml version="1.0"?><!-- 1 <2 -->Text',
                'Text',
            ],
        ];
    }

    /**
     * Cleans the content with a backtrack limit that a small content can exceed.
     *
     * @param string $content The content to clean
     *
     * @return string The cleaned content
     */
    private static function sanitizeWithLowBacktrackLimit(string $content): string
    {
        $limit = (string) ini_get('pcre.backtrack_limit');

        ini_set('pcre.backtrack_limit', '10000');

        try {
            return ContentExtractor::sanitizeContent($content);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    /**
     * Tests that sanitizeContent() keeps the text around a comment that exceeds the
     * backtrack limit, and the space between the words of adjacent elements.
     */
    #[Test]
    public function sanitizeContentKeepsTheTextAroundAVeryLongComment(): void
    {
        $comment = '<!--' . str_repeat('a>', 100_000) . '-->';

        self::assertSame(
            'Eins Zwei Drei',
            self::sanitizeWithLowBacktrackLimit('<p>Eins</p><p>Zwei</p>' . $comment . '<p>Drei</p>'),
        );
    }

    /**
     * Tests that sanitizeContent() removes a script or style block of any length and
     * keeps the text around it.
     *
     * @param string $tagName The name of the tag that encloses the block
     */
    #[Test]
    #[TestWith(['script'])]
    #[TestWith(['style'])]
    public function sanitizeContentRemovesAVeryLongBlock(string $tagName): void
    {
        $block = '<' . $tagName . '>' . str_repeat('1 < 2; ', 100_000) . '</' . $tagName . '>';

        self::assertSame(
            'Kinder <1 Jahr danach',
            self::sanitizeWithLowBacktrackLimit('Kinder <1 Jahr ' . $block . ' danach'),
        );
    }

    /**
     * Provides content with script and style blocks, with and without an end, and the
     * text that is expected to remain.
     *
     * @return array<string, array{string, string}>
     */
    public static function blockProvider(): array
    {
        return [
            'script without an end' => [
                'Eins <script>var a; <p>Zwei</p>',
                'Eins var a; Zwei',
            ],
            'style without an end' => [
                'Eins <style>p {} <p>Zwei</p>',
                'Eins p {} Zwei',
            ],
            'script tag without a greater-than sign' => [
                'Eins </script> Zwei <script src="a"',
                'Eins Zwei <script src="a"',
            ],
            'closed scripts' => [
                'Eins <script src="a.js"></script> Zwei <script>var b;</script> Drei',
                'Eins Zwei Drei',
            ],
            'closed styles' => [
                'Eins <style>p {}</style> Zwei <style>b {}</style> Drei',
                'Eins Zwei Drei',
            ],
            'closed script in front of an unclosed one' => [
                'Eins <script>var a;</script> Zwei <script>var b;',
                'Eins Zwei var b;',
            ],
            'closed style behind an unclosed script' => [
                'Eins <script> Zwei <style>p {}</style> Drei',
                'Eins Zwei Drei',
            ],
            'closed script behind an unclosed style' => [
                'Eins <style> Zwei <script>var a;</script> Drei',
                'Eins Zwei Drei',
            ],
            'unclosed style in a script' => [
                'Eins <script>var a = "<style>";</script> Zwei <style>p {}</style> Drei',
                'Eins Zwei Drei',
            ],
            'less-than sign in a script' => [
                'Eins<script>if (a <b) {} </style></script>Zwei',
                'Eins Zwei',
            ],
            'less-than sign in a style' => [
                'Eins<style>p {content: "</b> a <b"}</style>Zwei',
                'Eins Zwei',
            ],
            'end tag of a script in a style' => [
                'Eins <style>p {content: "</script>"}</style> Zwei',
                'Eins Zwei',
            ],
            'closed style in front of an unclosed one' => [
                'Eins <style>p {}</style> Zwei <style>b {}',
                'Eins Zwei b {}',
            ],
            'less-than sign in an attribute of a script' => [
                'Eins <script data-label="Alter <18">var a;</script> Zwei',
                'Eins Zwei',
            ],
            'less-than sign in an attribute of a style' => [
                'Eins <style data-label="Alter <18">p {}</style> Zwei',
                'Eins Zwei',
            ],
            'end tag in an attribute of a script' => [
                '<p>Eins</p> <script data-end="</script>">var a;</script> Zwei',
                'Eins Zwei',
            ],
            'line break behind the tag name' => [
                "Eins <script\nsrc=\"a.js\">var a;</script> Zwei",
                'Eins Zwei',
            ],
            'slash behind the tag name' => [
                'Eins <script/src="a.js">var a;</script> Zwei',
                'Eins Zwei',
            ],
            'element with a name that starts with style' => [
                'Eins <style-guide>Zwei</style-guide> <style>p {}</style> Drei',
                'Eins Zwei Drei',
            ],
            'element with a name that starts with script' => [
                'Eins <scripture>Zwei</scripture> <script>var a;</script> Drei',
                'Eins Zwei Drei',
            ],
            'upper case letters that grow in lower case in front of a script' => [
                'İstanbul İzmir <script>var a;</script> Zwei',
                'İstanbul İzmir Zwei',
            ],
            'upper case script' => [
                'Eins <SCRIPT TYPE="a">var a;</Script> Zwei',
                'Eins Zwei',
            ],
            'upper case style' => [
                'Eins <STYLE TYPE="a">p {}</Style> Zwei',
                'Eins Zwei',
            ],
        ];
    }

    /**
     * Tests that sanitizeContent() removes script and style blocks only up to their
     * end and keeps the text behind an opening tag without one.
     *
     * @param string $content  The content with the blocks
     * @param string $expected The text that remains
     */
    #[Test]
    #[DataProvider('blockProvider')]
    public function sanitizeContentRemovesBlocksOnlyUpToTheirEnd(string $content, string $expected): void
    {
        self::assertSame($expected, ContentExtractor::sanitizeContent($content));
    }

    /**
     * Tests that sanitizeContent() stays fast for content with very many opening
     * script or style tags without an end.
     *
     * @param string $tag The repeated opening tag
     */
    #[Test]
    #[TestWith(['<script>'])]
    #[TestWith(['<style>'])]
    public function sanitizeContentIsFastForManyUnclosedBlocks(string $tag): void
    {
        $start  = hrtime(true);
        $result = ContentExtractor::sanitizeContent(str_repeat($tag, 30_000));

        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
        self::assertSame('', $result);
    }

    /**
     * Tests that sanitizeContent() removes the NUL bytes that the text of a PDF file can
     * hold between the characters of a word, also inside a tag, before it looks for script
     * blocks.
     */
    #[Test]
    public function sanitizeContentRemovesNulBytes(): void
    {
        self::assertSame(
            'Versicherung danach',
            ContentExtractor::sanitizeContent("V\0e\0r\0sicherung<\0p><\0script>var a;</script> danach"),
        );
    }

    /**
     * Tests that sanitizeContent() keeps a "<" that starts no tag together with the
     * text behind it, and removes the markup around it.
     *
     * @param string $content  The content with a "<" in the text or in the markup
     * @param string $expected The text that remains
     */
    #[Test]
    #[DataProvider('lessThanSignProvider')]
    public function sanitizeContentTellsALessThanSignInTheTextFromMarkup(string $content, string $expected): void
    {
        self::assertSame($expected, ContentExtractor::sanitizeContent($content));
    }

    /**
     * Tests that sanitizeContent() keeps a long text with many "=" in which no further
     * "<" follows, such as the text of a large PDF file.
     */
    #[Test]
    public function sanitizeContentKeepsALongTextBehindALessThanSign(): void
    {
        // So many "=" that a pattern without a limited repetition exceeds the backtrack limit
        $content = 'x<y' . str_repeat(' a=', 100_000);

        self::assertSame($content, self::sanitizeWithLowBacktrackLimit($content));
    }

    // -----------------------------------------------------------------------
    // UTF-8 sanitization (integrated in sanitizeContent)
    // -----------------------------------------------------------------------

    /**
     * Tests that sanitizeContent() replaces invalid UTF-8 byte sequences in a string,
     * producing output that is valid UTF-8 and can be safely passed to json_encode().
     * This is a regression test for the "json_encode error: Malformed UTF-8 characters,
     * possibly incorrectly encoded" bug that occurred when indexing PDF files.
     */
    #[Test]
    public function sanitizeContentReplacesInvalidUtf8ByteSequences(): void
    {
        // \xC0\xAF is an overlong encoding (invalid UTF-8),
        // \x80 is a continuation byte without a leading byte (also invalid UTF-8).
        $malformed = "Valid start \xC0\xAF middle \x80 end";

        // Precondition: the input IS actually malformed
        self::assertFalse(mb_check_encoding($malformed, 'UTF-8'), 'Precondition: input must contain invalid UTF-8');
        self::assertFalse(json_encode($malformed), 'Precondition: json_encode must fail on malformed input');

        $sanitized = ContentExtractor::sanitizeContent($malformed);

        self::assertTrue(mb_check_encoding($sanitized, 'UTF-8'), 'Output must be valid UTF-8');
        self::assertNotFalse(json_encode($sanitized), 'json_encode must succeed after cleaning');
        self::assertStringStartsWith('Valid start ', $sanitized);
        self::assertStringEndsWith(' end', $sanitized);
    }

    /**
     * Tests that sanitizeContent() preserves already-valid UTF-8 multi-byte characters
     * like umlauts and CJK characters without mangling them.
     */
    #[Test]
    public function sanitizeContentPreservesValidUtf8MultiByteCharacters(): void
    {
        $validUtf8 = 'Ärzte für Überweisung — 日本語 🔍';

        self::assertSame($validUtf8, ContentExtractor::sanitizeContent($validUtf8));
    }

    // -----------------------------------------------------------------------
    // truncateToByteLength()
    // -----------------------------------------------------------------------

    /**
     * Tests that truncateToByteLength() returns the content unchanged when
     * it is already shorter than the given byte limit.
     */
    #[Test]
    public function truncateToByteLengthReturnsContentUnchangedWhenUnderLimit(): void
    {
        $content = 'Short content';

        self::assertSame($content, ContentExtractor::truncateToByteLength($content, 1000));
    }

    /**
     * Tests that truncateToByteLength() returns the content unchanged when
     * its byte length exactly matches the given limit.
     */
    #[Test]
    public function truncateToByteLengthReturnsContentUnchangedWhenExactlyAtLimit(): void
    {
        $content = str_repeat('a', 10);

        self::assertSame($content, ContentExtractor::truncateToByteLength($content, 10));
    }

    /**
     * Tests that truncateToByteLength() cuts plain ASCII content down to
     * exactly the given number of bytes.
     */
    #[Test]
    public function truncateToByteLengthCutsAsciiContentToExactByteLength(): void
    {
        $content = str_repeat('a', 20);

        $result = ContentExtractor::truncateToByteLength($content, 10);

        self::assertSame(str_repeat('a', 10), $result);
        self::assertSame(10, strlen($result));
    }

    /**
     * Tests that truncateToByteLength() never splits a multi-byte UTF-8
     * character in the middle, even when the byte limit falls inside one.
     * Splitting mid-character would produce invalid UTF-8 and break
     * json_encode() when the document is sent to the search engine.
     */
    #[Test]
    public function truncateToByteLengthDoesNotSplitMultiByteCharacter(): void
    {
        // Each 'ä' is 2 bytes in UTF-8, so a limit of 11 bytes falls exactly
        // in the middle of the 6th character.
        $content = str_repeat('ä', 10);

        $result = ContentExtractor::truncateToByteLength($content, 11);

        self::assertTrue(mb_check_encoding($result, 'UTF-8'), 'Result must be valid UTF-8');
        self::assertLessThanOrEqual(11, strlen($result));
        self::assertSame(str_repeat('ä', 5), $result);
    }

    /**
     * Tests that truncateToByteLength() returns an empty string when given
     * an empty string, regardless of the byte limit.
     */
    #[Test]
    public function truncateToByteLengthReturnsEmptyStringForEmptyInput(): void
    {
        self::assertSame('', ContentExtractor::truncateToByteLength('', 100));
    }

    /**
     * Tests that truncateToByteLength() returns an empty string when the
     * byte limit itself is zero, the degenerate case of the limit.
     */
    #[Test]
    public function truncateToByteLengthReturnsEmptyStringWhenMaxBytesIsZero(): void
    {
        self::assertSame('', ContentExtractor::truncateToByteLength('non-empty content', 0));
    }

    // -----------------------------------------------------------------------
    // removeRecurringLines()
    // -----------------------------------------------------------------------

    /**
     * Tests that removeRecurringLines() leaves the pages untouched when the
     * number of pages is below the minimum required to reliably detect a
     * recurring header or footer.
     */
    #[Test]
    public function removeRecurringLinesKeepsAllLinesBelowMinimumPageCount(): void
    {
        $pages = [
            "Recurring Header\nFirst page content.",
            "Recurring Header\nSecond page content.",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringContainsString('Recurring Header', $result);
        self::assertStringContainsString('First page content.', $result);
        self::assertStringContainsString('Second page content.', $result);
    }

    /**
     * Tests that removeRecurringLines() strips a line that appears as the
     * first line on every page once the minimum page count is reached.
     */
    #[Test]
    public function removeRecurringLinesStripsRecurringHeaderLine(): void
    {
        $pages = [
            "Satzung der Krankenkasse\nContent of page one.",
            "Satzung der Krankenkasse\nContent of page two.",
            "Satzung der Krankenkasse\nContent of page three.",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('Satzung der Krankenkasse', $result);
        self::assertStringContainsString('Content of page one.', $result);
        self::assertStringContainsString('Content of page two.', $result);
        self::assertStringContainsString('Content of page three.', $result);
    }

    /**
     * Tests that removeRecurringLines() strips a line that appears as the
     * last line on every page (a footer), not just header lines.
     */
    #[Test]
    public function removeRecurringLinesStripsRecurringFooterLine(): void
    {
        $pages = [
            "Content of page one.\nConfidential internal document",
            "Content of page two.\nConfidential internal document",
            "Content of page three.\nConfidential internal document",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('Confidential internal document', $result);
        self::assertStringContainsString('Content of page one.', $result);
    }

    /**
     * Tests that removeRecurringLines() keeps a line that only appears on a
     * minority of pages, since it does not meet the recurrence threshold
     * and is therefore not reliably a header or footer.
     */
    #[Test]
    public function removeRecurringLinesKeepsLineBelowFrequencyThreshold(): void
    {
        $pages = [
            "Occasional Note\nContent of page one.",
            'Content of page two.',
            'Content of page three.',
            'Content of page four.',
            'Content of page five.',
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringContainsString('Occasional Note', $result);
    }

    /**
     * Tests that a line classified as recurring boilerplate (because it
     * appears at the edge of most pages) is only removed from the pages
     * where it actually occupies an edge position. On a page where the
     * same exact text happens to occur in the interior instead, it is
     * genuine body content there and must be kept, even though the
     * removal set was built from other pages' edge occurrences.
     */
    #[Test]
    public function removeRecurringLinesKeepsInteriorOccurrenceOfALineThatIsRecurringElsewhere(): void
    {
        $pages = [
            "Page 1 body.\nMore body text line.\nConfidential internal use only",
            "Page 2 body.\nMore body text line.\nConfidential internal use only",
            "Page 3 body.\nMore body text line.\nConfidential internal use only",
            "Page 4 body.\nMore body text line.\nConfidential internal use only",
            "Intro line.\nAs stated above,\nConfidential internal use only\nis the classification used here.\nFinal line.",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringContainsString('is the classification used here.', $result);
        self::assertStringContainsString('As stated above,', $result);
        self::assertStringContainsString('Confidential internal use only', $result);
    }

    /**
     * Tests that removeRecurringLines() only inspects the leading and
     * trailing lines of each page for recurrence, so an identical sentence
     * appearing in the middle of every page (not a header or footer) is
     * preserved rather than removed as if it were boilerplate.
     */
    #[Test]
    public function removeRecurringLinesKeepsIdenticalInteriorLine(): void
    {
        $pages = [
            "Page 1 line 1\nPage 1 line 2\nSame middle sentence.\nPage 1 line 4\nPage 1 line 5",
            "Page 2 line 1\nPage 2 line 2\nSame middle sentence.\nPage 2 line 4\nPage 2 line 5",
            "Page 3 line 1\nPage 3 line 2\nSame middle sentence.\nPage 3 line 4\nPage 3 line 5",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringContainsString('Same middle sentence.', $result);
    }

    /**
     * Tests that removeRecurringLines() strips a line that recurs on exactly
     * the minimum frequency ratio (3 of 5 pages = 0.6), the inclusive
     * boundary of the default threshold.
     */
    #[Test]
    public function removeRecurringLinesStripsLineAtExactFrequencyThreshold(): void
    {
        $pages = [
            "Shared Header\nContent of page one.",
            "Shared Header\nContent of page two.",
            "Shared Header\nContent of page three.",
            'Content of page four.',
            'Content of page five.',
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('Shared Header', $result);
        self::assertStringContainsString('Content of page four.', $result);
    }

    /**
     * Tests that a page short enough for its leading and trailing edge
     * slices to overlap (e.g. a single-line page) only counts its line once
     * towards the recurrence frequency, not once per overlapping slice.
     * Without that de-duplication, a line below the frequency threshold
     * could be miscounted as recurring often enough to be stripped.
     */
    #[Test]
    public function removeRecurringLinesDoesNotDoubleCountLinesOnAShortOverlappingPage(): void
    {
        $pages = [
            'Short Boilerplate',
            "Short Boilerplate\nContent of page two.",
            'Content of page three.',
            'Content of page four.',
            'Content of page five.',
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringContainsString('Short Boilerplate', $result);
    }

    /**
     * Tests that a blank page mixed in among pages with a recurring header
     * neither crashes nor prevents the header from being detected, as long
     * as the header still meets the frequency threshold among all pages.
     */
    #[Test]
    public function removeRecurringLinesTreatsBlankPageAsHavingNoEdgeLines(): void
    {
        $pages = [
            "Recurring Header\nContent of page one.",
            "Recurring Header\nContent of page two.",
            "Recurring Header\nContent of page three.",
            "Recurring Header\nContent of page four.",
            "   \n\t  ",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('Recurring Header', $result);
        self::assertStringContainsString('Content of page one.', $result);
    }

    /**
     * Tests that a recurring line at the second line of each page (not just
     * the very first line) is still detected, pinning the configured edge
     * width rather than only ever exercising a width of one.
     */
    #[Test]
    public function removeRecurringLinesStripsLineAtSecondLinePosition(): void
    {
        $pages = [
            "Page 1 title.\nRecurring Subtitle\nBody content one.",
            "Page 2 title.\nRecurring Subtitle\nBody content two.",
            "Page 3 title.\nRecurring Subtitle\nBody content three.",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('Recurring Subtitle', $result);
        self::assertStringContainsString('Page 1 title.', $result);
        self::assertStringContainsString('Body content one.', $result);
    }

    /**
     * Tests that a repeated line of three pages is removed when no page count is given.
     */
    #[Test]
    public function removeRecurringLinesRemovesARepeatedLineOfThreePagesByDefault(): void
    {
        $result = ContentExtractor::removeRecurringLines([
            "Repeated title\nFirst page",
            "Repeated title\nSecond page",
            "Repeated title\nThird page",
        ]);

        self::assertStringNotContainsString('Repeated title', $result);
        self::assertStringContainsString('Third page', $result);
    }

    /**
     * Tests that removeRecurringLines() does not strip a line when called
     * with its default $minPages, using fewer pages than that default
     * requires, pinning the default's exact value rather than only ever
     * exercising it via an explicitly passed, equal argument.
     */
    #[Test]
    public function removeRecurringLinesKeepsAllLinesBelowDefaultMinimumPageCount(): void
    {
        $pages = [
            "Recurring Header\nFirst page content.",
            "Recurring Header\nSecond page content.",
        ];

        $result = ContentExtractor::removeRecurringLines($pages);

        self::assertStringContainsString('Recurring Header', $result);
    }

    /**
     * Tests that a purely numeric line (e.g. a document reference number
     * printed as a running header) is stripped like any other recurring
     * line. PHP coerces a numeric-string array key to int, so the line's
     * text must survive that round trip as a string for the later strict
     * in_array() comparison to still match it.
     */
    #[Test]
    public function removeRecurringLinesStripsPurelyNumericRecurringLine(): void
    {
        $pages = [
            "12345\nContent of page one.",
            "12345\nContent of page two.",
            "12345\nContent of page three.",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('12345', $result);
        self::assertStringContainsString('Content of page one.', $result);
    }

    /**
     * Tests that a recurring line exactly at the first index of the
     * trailing edge window (index 4 of a 6-line page, with the default
     * edge width of 2) is stripped, on a page long enough that the
     * leading-edge condition alone does not already cover that index.
     * Pins the trailing-edge boundary as inclusive (>=), not exclusive (>).
     */
    #[Test]
    public function removeRecurringLinesStripsLineAtTrailingEdgeBoundary(): void
    {
        // Lines 1, 2 and 6 are unique per page so they never qualify as
        // recurring themselves, isolating the boundary line at index 4
        // (line 5) as the only thing this test is actually pinning.
        $pages = [
            "Page one start a\nPage one start b\nPage one middle\nPage one filler\nRecurring Footer\nPage one end",
            "Page two start a\nPage two start b\nPage two middle\nPage two filler\nRecurring Footer\nPage two end",
            "Page three start a\nPage three start b\nPage three middle\nPage three filler\nRecurring Footer\nPage three end",
        ];

        $result = ContentExtractor::removeRecurringLines($pages, 3);

        self::assertStringNotContainsString('Recurring Footer', $result);
        self::assertStringContainsString('Page one middle', $result);
        self::assertStringContainsString('Page one end', $result);
    }
}
