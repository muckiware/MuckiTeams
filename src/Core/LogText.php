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
namespace MuckiTeamsPlugin\Core;

final class LogText
{
    private const LINE_BREAKS = ["\r\n", "\r", "\n", "\v", "\f", "\u{0085}", "\u{2028}", "\u{2029}"];

    /**
     * For names in log messages: a line break in them could forge a log line.
     */
    public static function singleLine(string $value): string
    {
        return str_replace(self::LINE_BREAKS, ' ', $value);
    }
}
