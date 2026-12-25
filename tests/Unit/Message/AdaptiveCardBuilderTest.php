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

use PHPUnit\Framework\TestCase;

use MuckiTeamsPlugin\Message\AdaptiveCardBuilder;
use MuckiTeamsPlugin\Message\MessageText;
use MuckiTeamsPlugin\Message\MessageTextBuilder;

final class AdaptiveCardBuilderTest extends TestCase
{
    private AdaptiveCardBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new AdaptiveCardBuilder();
    }

    public function testPayloadEnvelope(): void
    {
        $payload = $this->builder->build(new MessageText('Title', 'Text'));
        $attachment = $payload['attachments'][0];

        self::assertSame('message', $payload['type']);
        self::assertSame('application/vnd.microsoft.card.adaptive', $attachment['contentType']);
        self::assertArrayHasKey('contentUrl', $attachment);
        self::assertNull($attachment['contentUrl']);
        self::assertSame('AdaptiveCard', $attachment['content']['type']);
        self::assertSame('1.2', $attachment['content']['version']);
    }

    public function testFirstBlockIsTheBoldTitle(): void
    {
        $run = $this->getBody(new MessageText('Title', 'Text'))[0]['inlines'][0];

        self::assertSame('Title', $run['text']);
        self::assertSame('Bolder', $run['weight']);
    }

    public function testMarkdownStaysLiteralAndNoTextBlockIsUsed(): void
    {
        $body = $this->getBody(new MessageText('Title', '**x** [a](https://b)'));

        self::assertSame([['type' => 'TextRun', 'text' => '**x** [a](https://b)']], $body[1]['inlines']);
        self::assertNotContains('TextBlock', array_column($body, 'type'));
    }

    public function testEveryLineIsABlockAndBlankLinesBecomeSpacing(): void
    {
        $body = $this->getBody(new MessageText('Title', "a\nb\n\nc"));

        self::assertSame(['RichTextBlock', 'RichTextBlock', 'RichTextBlock', 'RichTextBlock'], array_column($body, 'type'));
        self::assertSame(['None', 'None', 'None', 'Medium'], array_column($body, 'spacing'));
        self::assertSame('c', $body[3]['inlines'][0]['text']);
    }

    public function testLineContainingOnlyZeroIsKept(): void
    {
        self::assertSame('0', $this->getBody(new MessageText('Title', '0'))[1]['inlines'][0]['text']);
    }

    public function testEmptyTextGivesOneBlock(): void
    {
        self::assertCount(1, $this->getBody(new MessageText('Title', '')));
    }

    public function testLongestEmojiMessageStaysBelowTheSizeLimit(): void
    {
        $emoji = '👨‍👩‍👧';
        $text = implode("\n", array_fill(0, 20, str_repeat($emoji, 30)));
        $message = (new MessageTextBuilder())->build(str_repeat($emoji, 300), $text, 'de-DE');

        $json = json_encode($this->builder->build($message), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        self::assertLessThan(28000, strlen($json));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getBody(MessageText $message): array
    {
        return $this->builder->build($message)['attachments'][0]['content']['body'];
    }
}
