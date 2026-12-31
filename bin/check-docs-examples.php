<?php

/**
 * Check that the PHP fences copied from examples/ still match their files.
 *
 * Usage: php bin/check-docs-examples.php [--fix] [docs-root]
 * Mark a copied fence with `<!-- docs-lint: example examples/<file>.php -->` immediately before
 * its opening fence. The path resolves from the current working directory.
 */

declare(strict_types=1);

$arguments = array_slice($argv ?? [], 1);
$fix = in_array('--fix', $arguments, true);
$arguments = array_values(array_diff($arguments, ['--fix']));
$root = $arguments[0] ?? 'docs/en';

if (count($arguments) > 1 || !is_dir($root)) {
    fwrite(STDERR, "Usage: php bin/check-docs-examples.php [--fix] [docs-root]\n");
    exit(2);
}

$pages = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);
foreach ($iterator as $file) {
    if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
        $pages[] = $file->getPathname();
    }
}
sort($pages);

$readLines = static function (string $path): array {
    $content = is_file($path) ? file_get_contents($path) : false;
    if ($content === false) {
        return [];
    }

    return explode("\n", rtrim(str_replace("\r\n", "\n", $content), "\n"));
};

$errors = [];
$checked = 0;
$fixed = 0;

foreach ($pages as $page) {
    $lines = $readLines($page);
    $output = [];
    $changed = false;

    for ($i = 0, $count = count($lines); $i < $count; $i++) {
        $output[] = $lines[$i];
        if (!preg_match('/^<!-- docs-lint: example (\S+) -->$/', trim($lines[$i]), $marker)) {
            continue;
        }

        $example = $marker[1];
        $location = sprintf('%s:%d', $page, $i + 1);
        $expected = $readLines($example);
        if ($expected === []) {
            $errors[] = "{$location}: {$example} is missing or empty";
            continue;
        }
        if (!preg_match('/^(`{3,})php\b/', $lines[$i + 1] ?? '', $fence)) {
            $errors[] = "{$location}: no php fence on the line after the marker";
            continue;
        }

        $start = $i + 2;
        $end = $start;
        while ($end < $count && rtrim($lines[$end]) !== $fence[1]) {
            $end++;
        }
        if ($end === $count) {
            $errors[] = "{$location}: the php fence is not closed";
            continue;
        }

        $checked++;
        $actual = array_slice($lines, $start, $end - $start);
        if ($actual !== $expected) {
            if ($fix) {
                $changed = true;
                $fixed++;
            } else {
                $offset = 0;
                while (isset($actual[$offset], $expected[$offset]) && $actual[$offset] === $expected[$offset]) {
                    $offset++;
                }
                $errors[] = sprintf(
                    '%s:%d: differs from %s:%d',
                    $page,
                    $start + $offset + 1,
                    $example,
                    $offset + 1
                );
            }
        }

        array_push($output, $lines[$i + 1], ...($fix ? $expected : $actual));
        $i = $end - 1;
    }

    if ($changed) {
        file_put_contents($page, implode("\n", $output) . "\n");
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Example fences to correct:\n" . implode("\n", $errors) . "\n");
    if (!$fix) {
        fwrite(STDERR, "\nRun `php bin/check-docs-examples.php --fix` to copy the files into the pages.\n");
    }
    exit(1);
}

echo $fix
    ? "{$fixed} of {$checked} example fence(s) in {$root} updated.\n"
    : "All {$checked} example fence(s) in {$root} match their files.\n";
exit(0);
