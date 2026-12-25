<?php declare(strict_types=1);
/**
 * MuckiTeamsPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiTeams
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiTeamsPlugin\tests\Unit\Message;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiTeamsPlugin\Message\MessageTextBuilder;

final class MessageTextBuilderTest extends TestCase
{
    private MessageTextBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new MessageTextBuilder();
    }

    public function testShortTextIsUnchanged(): void
    {
        $message = $this->builder->build("Backup failed:\n srv ", "a\r\n\r\n\r\n\r\nb\n", 'en-GB');
        self::assertSame('Backup failed: srv', $message->title);
        self::assertSame("a\n\nb", $message->text);
    }

    public function testLinesContainingOnlyWhitespaceCountAsBlank(): void
    {
        self::assertSame("a\n\nb", $this->builder->build('t', "a  \n \t\n\n  \nb", 'en-GB')->text);
    }

    public function testCutsAtWordBoundaryWithLocalizedMarker(): void
    {
        $text = str_repeat('wort ', 120);
        self::assertStringEndsWith("wort\n[gekürzt]", $this->builder->build('t', $text, 'de-DE')->text);
        self::assertStringEndsWith("wort\n[truncated]", $this->builder->build('t', $text, 'en-GB')->text);
    }

    public function testWordEndingExactlyAtTheLimitIsKept(): void
    {
        $head = str_repeat('a', 480) . ' ' . str_repeat('b', 19);
        $text = $this->builder->build('t', $head . ' tail', 'en-GB')->text;

        self::assertSame($head . "\n[truncated]", $text);
    }

    public function testSpaceOutsideTheWindowCausesHardCut(): void
    {
        $input = str_repeat('a', 400) . ' ' . str_repeat('b', 200);
        $text = $this->builder->build('t', $input, 'en-GB')->text;

        self::assertSame(substr($input, 0, 500) . "\n[truncated]", $text);
    }

    public function testTextOfExactlyTheLimitIsNotCut(): void
    {
        $input = str_repeat('x', 500);

        self::assertSame($input, $this->builder->build('t', $input, 'en-GB')->text);
    }

    public function testCutNeverBreaksCharacters(): void
    {
        $text = $this->builder->build('t', str_repeat('ü', 499) . '👨‍👩‍👧' . 'x', 'de-DE')->text;
        self::assertTrue(mb_check_encoding($text, 'UTF-8'));
        self::assertSame(str_repeat('ü', 499) . '👨‍👩‍👧' . "\n[gekürzt]", $text);
    }

    public function testLongTitleIsCutTo200(): void
    {
        $title = $this->builder->build(str_repeat('x', 300), '', 'de-DE')->title;

        self::assertSame(200, mb_strlen($title));
        self::assertStringEndsWith('x…', $title);
    }

    public function testManyLinesAreLimited(): void
    {
        $text = $this->builder->build('t', implode("\n", range(1, 60)), 'en-GB')->text;
        self::assertCount(21, explode("\n", $text));
    }

    public function testBlankLineBeforeTheLineLimitIsNotKeptBeforeTheMarker(): void
    {
        $input = implode("\n", range(1, 19)) . "\n\nrest";
        $text = $this->builder->build('t', $input, 'en-GB')->text;

        self::assertSame(implode("\n", range(1, 19)) . "\n[truncated]", $text);
    }

    public function testBothLimitsAddOnlyOneMarker(): void
    {
        $input = implode("\n", array_fill(0, 30, str_repeat('y', 40)));
        $text = $this->builder->build('t', $input, 'de-DE')->text;

        self::assertSame(1, substr_count($text, '[gekürzt]'));
        self::assertStringEndsWith("y\n[gekürzt]", $text);
        self::assertLessThanOrEqual(500, mb_strlen(str_replace("\n[gekürzt]", '', $text)));
    }

    #[DataProvider('locales')]
    public function testMarkerFollowsTheLanguage(string $locale, string $marker): void
    {
        $text = $this->builder->build('t', str_repeat('x', 600), $locale)->text;

        self::assertStringEndsWith("\n" . $marker, $text);
    }

    /**
     * @return list<list<string>>
     */
    public static function locales(): array
    {
        return [
            ['de-AT', '[gekürzt]'],
            ['de-CH', '[gekürzt]'],
            ['fr-FR', '[truncated]'],
            ['', '[truncated]'],
        ];
    }

    public function testInvalidUtf8IsScrubbed(): void
    {
        $message = $this->builder->build("ti\xFFtle", str_repeat("a\xC3", 400), 'en-GB');

        self::assertSame('ti?tle', $message->title);
        self::assertTrue(mb_check_encoding($message->text, 'UTF-8'));
        self::assertJson((string) json_encode([$message->title, $message->text]));
    }
}
