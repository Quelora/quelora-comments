<?php

/**
 * Fails unless the project PHPCS ruleset reports the unprepared-SQL sample.
 *
 * Guards against a ruleset change that silently drops the WordPress.DB sniffs. Run with `composer lint:guard`.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$sample = $root . '/tests/phpcs/fixtures/unprepared-sql.inc';
$command = sprintf(
    '%s %s --standard=%s --extensions=inc/php --report=json --no-cache -q %s',
    escapeshellarg(PHP_BINARY),
    escapeshellarg($root . '/vendor/bin/phpcs'),
    escapeshellarg($root . '/phpcs.xml.dist'),
    escapeshellarg($sample)
);

exec($command, $output, $exitCode);
$report = json_decode(implode("\n", $output), true);

if (!is_array($report) || !isset($report['files']) || !is_array($report['files'])) {
    fwrite(STDERR, "Unexpected PHPCS output:\n" . implode("\n", $output) . "\n");
    exit(1);
}

$sources = [];
foreach ($report['files'] as $file) {
    foreach ($file['messages'] as $message) {
        $sources[] = $message['source'];
    }
}

$expected = 'WordPress.DB.PreparedSQL.InterpolatedNotPrepared';
if (0 === $exitCode || !in_array($expected, $sources, true)) {
    fwrite(STDERR, "PHPCS did not reject the unprepared-SQL sample with {$expected}.\n");
    fwrite(STDERR, 'Reported: ' . implode(', ', array_unique($sources)) . "\n");
    exit(1);
}

fwrite(STDOUT, "OK: the ruleset rejects unprepared SQL ({$expected}).\n");
