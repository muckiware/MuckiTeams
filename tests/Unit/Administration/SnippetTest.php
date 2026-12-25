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
namespace MuckiTeamsPlugin\tests\Unit\Administration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SnippetTest extends TestCase
{
    private const MODULES_PATH = __DIR__ . '/../../../src/Resources/app/administration/src/module/';

    #[DataProvider('modules')]
    public function testBothLanguagesHaveTheSameKeys(string $module): void
    {
        self::assertSame(array_keys($this->snippets($module, 'de-DE')), array_keys($this->snippets($module, 'en-GB')));
    }

    #[DataProvider('modulesAndLocales')]
    public function testNoSnippetIsEmpty(string $module, string $locale): void
    {
        $snippets = $this->snippets($module, $locale);

        self::assertNotEmpty($snippets);
        foreach ($snippets as $key => $text) {
            self::assertIsString($text, $key);
            self::assertNotSame('', trim($text), $key);
        }
    }

    #[DataProvider('modulesAndLocales')]
    public function testEverySnippetOfTheModuleSourcesExists(string $module, string $locale): void
    {
        $snippets = $this->snippets($module, $locale);
        $usedKeys = $this->usedKeys($module);

        self::assertNotEmpty($usedKeys);
        foreach ($usedKeys as $key) {
            self::assertArrayHasKey($key, $snippets);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modules(): iterable
    {
        yield 'muwa-teams-channel' => ['muwa-teams-channel'];
        yield 'sw-flow' => ['sw-flow'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function modulesAndLocales(): iterable
    {
        foreach (self::modules() as [$module]) {
            yield $module . ' de-DE' => [$module, 'de-DE'];
            yield $module . ' en-GB' => [$module, 'en-GB'];
        }
    }

    /**
     * @return list<string> Complete snippet keys of the plugin which are written out in the module sources
     */
    private function usedKeys(string $module): array
    {
        $keys = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::MODULES_PATH . $module, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if (\in_array($file->getExtension(), ['js', 'twig'], true)) {
                preg_match_all("/'(muwa-teams-(?:channel|flow)(?:\.\w+)+)'/", (string) file_get_contents($file->getPathname()), $matches);
                $keys = [...$keys, ...$matches[1]];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array<string, mixed> Sorted by the flattened key
     */
    private function snippets(string $module, string $locale): array
    {
        $json = (string) file_get_contents(self::MODULES_PATH . $module . '/snippet/' . $locale . '.json');
        $flat = $this->flatten(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        ksort($flat);

        return $flat;
    }

    /**
     * @param array<string, mixed> $snippets
     *
     * @return array<string, mixed>
     */
    private function flatten(array $snippets, string $prefix = ''): array
    {
        $flat = [];
        foreach ($snippets as $key => $value) {
            $flat += \is_array($value) ? $this->flatten($value, $prefix . $key . '.') : [$prefix . $key => $value];
        }

        return $flat;
    }
}
