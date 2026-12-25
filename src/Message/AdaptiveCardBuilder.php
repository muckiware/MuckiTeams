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
namespace MuckiTeamsPlugin\Message;

/**
 * Builds the webhook payload with an adaptive card.
 * Only TextRun elements are used, because they show markdown and links literally.
 */
final class AdaptiveCardBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(MessageText $message): array
    {
        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.2',
                    'body' => $this->buildBody($message),
                ],
            ]],
        ];
    }

    /**
     * One block for the title and one per line; a blank line becomes space above the next block.
     *
     * @return list<array<string, mixed>>
     */
    private function buildBody(MessageText $message): array
    {
        $body = [$this->buildBlock($message->title, 'None', ['weight' => 'Bolder'])];
        $spacing = 'None';

        foreach (explode("\n", $message->text) as $line) {
            if ($line === '') {
                $spacing = 'Medium';
                continue;
            }

            $body[] = $this->buildBlock($line, $spacing);
            $spacing = 'None';
        }

        return $body;
    }

    /**
     * @param array<string, string> $style
     *
     * @return array<string, mixed>
     */
    private function buildBlock(string $text, string $spacing, array $style = []): array
    {
        return [
            'type' => 'RichTextBlock',
            'spacing' => $spacing,
            'inlines' => [['type' => 'TextRun', 'text' => $text] + $style],
        ];
    }
}
