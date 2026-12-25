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
namespace MuckiTeamsPlugin\tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiTeamsPlugin\Core\LogText;

final class LogTextTest extends TestCase
{
    #[DataProvider('lineBreaks')]
    public function testLineBreakBecomesOneSpace(string $lineBreak): void
    {
        self::assertSame('Ops forged line', LogText::singleLine('Ops' . $lineBreak . 'forged line'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lineBreaks(): iterable
    {
        yield 'CRLF' => ["\r\n"];
        yield 'CR' => ["\r"];
        yield 'LF' => ["\n"];
        yield 'vertical tab' => ["\v"];
        yield 'form feed' => ["\f"];
        yield 'next line' => ["\u{0085}"];
        yield 'line separator' => ["\u{2028}"];
        yield 'paragraph separator' => ["\u{2029}"];
    }

    public function testEveryLineBreakIsReplaced(): void
    {
        self::assertSame(' a  b ', LogText::singleLine("\na\n\nb\r\n"));
    }

    public function testOtherCharactersStay(): void
    {
        self::assertSame("Büro\t„Süd“ 🚀", LogText::singleLine("Büro\t„Süd“ 🚀"));
    }
}
