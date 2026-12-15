<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every hook the plugin fires is its own (`quelora_comments_…`) or a documented hook of another plugin
 * (WordPress.org "Common issues": prefixing). Plugin Check reports the hooks named by class constants as
 * `PrefixAllGlobals.DynamicHooknameFound` because it cannot read the constants; this test reads them.
 */
final class HookNamesTest extends TestCase
{
    private const PREFIX = 'quelora_comments_';

    /**
     * Hooks of other plugins that the plugin fires on purpose, and why.
     */
    private const OTHER_PLUGINS = [
        'litespeed_control_set_nocache' => 'LiteSpeed Cache: keeps a token answer out of its page cache',
    ];

    private const FIRING = ['apply_filters', 'apply_filters_ref_array', 'do_action', 'do_action_ref_array'];

    public function testEveryFiredHookHasThePluginsPrefix(): void
    {
        $root = dirname(__DIR__, 2);
        $found = 0;
        foreach (self::files($root . '/src') as $file) {
            foreach (self::firstArguments((string) file_get_contents($file)) as [$line, $argument]) {
                ++$found;
                $name = self::resolve($argument, $file, $root . '/src');
                $where = substr($file, strlen($root) + 1) . ':' . $line . ' (' . $argument . ')';
                $this->assertNotNull($name, 'Cannot read the hook name at ' . $where . '.');
                $this->assertTrue(
                    str_starts_with((string) $name, self::PREFIX) || isset(self::OTHER_PLUGINS[$name]),
                    'The hook ' . $name . ' at ' . $where . ' does not start with ' . self::PREFIX . '.'
                );
            }
        }
        $this->assertGreaterThan(10, $found, 'The scan finds the plugin\'s hooks.');
    }

    /**
     * The first argument of each call that fires a hook, with its line.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function firstArguments(string $code): array
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn ($token): bool => !is_array($token)
                || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $calls = [];
        $count = count($tokens);
        for ($i = 0; $i < $count - 2; ++$i) {
            $token = $tokens[$i];
            $previous = $tokens[$i - 1] ?? null;
            $member = [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON];
            if (
                !is_array($token) || !in_array(ltrim($token[1], '\\'), self::FIRING, true) || '(' !== $tokens[$i + 1]
                || (is_array($previous) && in_array($previous[0], $member, true))
            ) {
                continue;
            }
            $argument = '';
            for ($j = $i + 2; $j < $count && ',' !== $tokens[$j] && ')' !== $tokens[$j]; ++$j) {
                $argument .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            }
            $calls[] = [$token[2], $argument];
        }

        return $calls;
    }

    /**
     * The hook name an argument holds: a string literal, or a class constant whose value is one.
     */
    private static function resolve(string $argument, string $file, string $src): ?string
    {
        if (1 === preg_match('/^\'([a-z0-9_]+)\'$/', $argument, $literal)) {
            return $literal[1];
        }
        if (1 !== preg_match('/^\\\\?([A-Za-z0-9_\\\\]+)::([A-Z0-9_]+)$/', $argument, $constant)) {
            return null;
        }
        $class = $constant[1];
        if ('self' === $class || 'static' === $class) {
            $source = $file;
        } else {
            $short = substr((string) strrchr('\\' . $class, '\\'), 1);
            $matches = array_values(array_filter(
                self::files($src),
                static fn (string $path): bool => basename($path) === $short . '.php'
            ));
            if (1 !== count($matches)) {
                return null;
            }
            $source = $matches[0];
        }
        $pattern = '/\bconst\s+' . preg_quote($constant[2], '/') . '\s*=\s*\'([a-z0-9_]+)\'/';

        return 1 === preg_match($pattern, (string) file_get_contents($source), $value) ? $value[1] : null;
    }

    /**
     * @return list<string>
     */
    private static function files(string $folder): array
    {
        static $cache = [];
        if (!isset($cache[$folder])) {
            $files = [];
            $tree = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($folder, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            /** @var SplFileInfo $info */
            foreach ($tree as $info) {
                if ($info->isFile() && 'php' === $info->getExtension()) {
                    $files[] = $info->getPathname();
                }
            }
            sort($files);
            $cache[$folder] = $files;
        }

        return $cache[$folder];
    }
}
