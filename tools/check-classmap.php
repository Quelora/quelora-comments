<?php

/**
 * Fails when the authoritative classmap of a release copy misses a class, interface or trait of its src/ folder, or
 * maps one to another file (tools/build-release.sh). With `--classmap-authoritative` Composer's autoloader never
 * looks for a class on disk, so a class missing from the map would be a fatal error the first time the plugin needs
 * it.
 *
 * Usage: php tools/check-classmap.php <release copy>
 *
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

$root = rtrim((string) ($argv[1] ?? ''), '/');
if ($root === '' || !is_file($root . '/vendor/composer/autoload_classmap.php')) {
    fwrite(STDERR, "Usage: php tools/check-classmap.php <release copy with vendor/>\n");
    exit(64);
}
$real = (string) file_get_contents($root . '/vendor/composer/autoload_real.php');
if (strpos($real, 'setClassMapAuthoritative(true)') === false) {
    fwrite(STDERR, "The release copy's autoloader is not classmap-authoritative.\n");
    exit(1);
}

/** @var array<string, string> $map */
$map = require $root . '/vendor/composer/autoload_classmap.php';

/**
 * The classes, interfaces and traits a PHP file declares, with their namespace.
 *
 * @return list<string>
 */
$declared = static function (string $file): array {
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);
    $namespace = '';
    $names = [];
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] === T_NAMESPACE) {
            $namespace = '';
            for ($j = $i + 1; $j < $count && $tokens[$j] !== ';' && $tokens[$j] !== '{'; $j++) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                    $namespace .= $tokens[$j][1];
                }
            }
            continue;
        }
        if (!in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT], true)) {
            continue;
        }
        // `Foo::class` and `new class` are not declarations.
        $previous = $i - 1;
        while ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_WHITESPACE) {
            $previous--;
        }
        $before = $previous >= 0 ? $tokens[$previous] : null;
        if (is_array($before) && in_array($before[0], [T_DOUBLE_COLON, T_NEW], true)) {
            continue;
        }
        $next = $i + 1;
        while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
            $next++;
        }
        if ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
            $names[] = ltrim($namespace . '\\' . $tokens[$next][1], '\\');
        }
    }

    return $names;
};

$errors = [];
$found = 0;
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $path = (string) $file->getRealPath();
    foreach ($declared($path) as $class) {
        $found++;
        $mapped = isset($map[$class]) ? realpath($map[$class]) : false;
        if ($mapped === false) {
            $errors[] = "{$class} ({$path}) is not in the classmap.";
        } elseif ($mapped !== $path) {
            $errors[] = "{$class} is mapped to {$mapped}, not {$path}.";
        }
    }
}
foreach ($map as $class => $target) {
    if (!is_file($target)) {
        $errors[] = "{$class} is mapped to a missing file, {$target}.";
    }
}
if ($found === 0) {
    $errors[] = 'No class found in src/.';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Classmap: the %d classes of src/ are all mapped (%d entries).\n", $found, count($map)));
