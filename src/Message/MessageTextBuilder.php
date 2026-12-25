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
 * Cleans up title and text and cuts them. Lengths are counted in graphemes, so no character is broken.
 */
final class MessageTextBuilder
{
    public const MAX_TITLE = 200;
    public const MAX_TEXT = 500;
    public const MAX_LINES = 20;

    /**
     * How far a cut may move back to reach the end of a word.
     */
    private const WORD_BOUNDARY_WINDOW = 40;

    private const TITLE_ELLIPSIS = '…';

    public function build(string $title, string $text, string $locale): MessageText
    {
        return new MessageText(
            $this->buildTitle(mb_scrub($title, 'UTF-8')),
            $this->buildText(mb_scrub($text, 'UTF-8'), $locale)
        );
    }

    private function buildTitle(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if (grapheme_strlen($title) <= self::MAX_TITLE) {
            return $title;
        }

        return $this->cut($title, self::MAX_TITLE - 1) . self::TITLE_ELLIPSIS;
    }

    private function buildText(string $text, string $locale): string
    {
        $lines = explode("\n", $this->normalizeLines($text));
        $isCut = count($lines) > self::MAX_LINES;
        $text = implode("\n", array_slice($lines, 0, self::MAX_LINES));

        if (grapheme_strlen($text) > self::MAX_TEXT) {
            $text = $this->cut($text, self::MAX_TEXT);
            $isCut = true;
        }

        if (!$isCut) {
            return $text;
        }

        return rtrim($text) . "\n" . (str_starts_with($locale, 'de') ? '[gekürzt]' : '[truncated]');
    }

    /**
     * Unifies line breaks, removes trailing whitespace and keeps at most one blank line in a row.
     */
    private function normalizeLines(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\S\n]+$/mu', '', $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /**
     * Cuts after the last word which ends close to the limit, otherwise exactly at the limit.
     */
    private function cut(string $value, int $limit): string
    {
        // One grapheme more than allowed, so a word ending exactly at the limit is kept.
        $head = (string) grapheme_substr($value, 0, $limit + 1);
        $boundary = max((int) grapheme_strrpos($head, ' '), (int) grapheme_strrpos($head, "\n"));
        $length = $boundary >= $limit - self::WORD_BOUNDARY_WINDOW ? $boundary : $limit;

        return rtrim((string) grapheme_substr($head, 0, $length));
    }
}
