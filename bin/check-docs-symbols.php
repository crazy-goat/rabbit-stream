<?php

/**
 * Check project class references, constructor calls and method calls in docs PHP fences.
 *
 * Usage: php bin/check-docs-symbols.php [docs-root [composer-json [project-root]]]
 * Mark an intentionally illustrative PHP fence with `<!-- docs-lint: ignore -->`
 * immediately before its opening fence, or add `docs-lint-ignore` to the fence tag.
 *
 * Constructor calls are checked for unknown named arguments, missing required arguments
 * and a constructor that is not public. Method calls are checked for a public method.
 *
 * Limits. The check does not guess, so it skips a call when the fence does not show the type:
 * - A receiver has a type only from `new`, a declared return type of a project method, a typed
 *   parameter or a `catch`, all in the same fence. A variable that the fence only assumes
 *   (`$connection->...`), a property (`$this->x->...`) and a function call give no type.
 * - Each function has its own variables. A function that does not bind a name itself gives it
 *   no type; a closure takes the names in `use`, and an arrow function the outer names.
 * - A variable with two types, or with one unknown binding (`foreach`, destructuring,
 *   `instanceof`, `&`, `global`), is skipped in the whole scope. A by-reference argument of
 *   a function is not seen.
 * - Constructor calls in comments and strings are not checked.
 * - `self`, `static`, `parent`, `$this` and classes that the fence declares are skipped.
 * - A class with `__call` or `__callStatic` accepts every method name.
 * - A constructor call with `...` (spread, or a comment that holds it) is not checked for
 *   required arguments. Argument types and method arguments are not checked.
 */

declare(strict_types=1);

use CrazyGoat\RabbitStream\Bin\DocsFenceChecker;

require_once __DIR__ . '/lib/DocsFenceChecker.php';

// A directory walk throws for a subdirectory that it cannot read.
set_exception_handler(static function (Throwable $exception): void {
    if (!$exception instanceof UnexpectedValueException) {
        throw $exception;
    }
    fwrite(STDERR, "Cannot read directory: {$exception->getMessage()}\n");
    exit(2);
});

$repositoryRoot = dirname(__DIR__);
// The default scope is docs/en on purpose: docs/archive/ is deliberately excluded (#766).
// Its README says the notes there "describe past development states, not the current
// RabbitStream API", so checking them would report stale symbols that will never be fixed.
// An explicitly passed docs-root argument is still honoured exactly as before.
$projectRoot = $argv[3] ?? $repositoryRoot;
$docsRoot = $argv[1] ?? $projectRoot . '/docs/en';
$composerFile = $argv[2] ?? $projectRoot . '/composer.json';
$sourceRoot = $projectRoot . '/src';
$autoload = $repositoryRoot . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (!is_dir($docsRoot) || !is_dir($sourceRoot)) {
    fwrite(STDERR, "Usage: php bin/check-docs-symbols.php [docs-root [composer-json [project-root]]]\n");
    exit(2);
}

// The test namespace is the autoload-dev PSR-4 prefix in composer.json, so a rename there needs no edit here.
$composerJson = is_file($composerFile) && is_readable($composerFile) ? file_get_contents($composerFile) : false;
if ($composerJson === false) {
    fwrite(STDERR, "Cannot read composer file: $composerFile\n");
    exit(2);
}
$composerConfig = json_decode($composerJson, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "composer file is not valid JSON: $composerFile: " . json_last_error_msg() . "\n");
    exit(2);
}
if (!is_array($composerConfig)) {
    fwrite(STDERR, "composer file is not a JSON object: $composerFile\n");
    exit(2);
}
$autoloadDev = $composerConfig['autoload-dev'] ?? null;
$testPsr4 = is_array($autoloadDev) ? ($autoloadDev['psr-4'] ?? null) : null;
$testNamespaces = [];
foreach (is_array($testPsr4) ? array_keys($testPsr4) : [] as $prefix) {
    if (is_string($prefix) && $prefix !== '') {
        $testNamespaces[] = rtrim($prefix, '\\');
    }
}
if ($testNamespaces === []) {
    fwrite(STDERR, "composer file has no autoload-dev PSR-4 prefix for the test namespace: $composerFile\n");
    exit(2);
}
$autoloadMain = $composerConfig['autoload'] ?? null;
$sourcePsr4 = is_array($autoloadMain) ? ($autoloadMain['psr-4'] ?? null) : null;
$sourceNamespace = '';
foreach (is_array($sourcePsr4) ? $sourcePsr4 : [] as $prefix => $directories) {
    foreach ((array) $directories as $directory) {
        if (is_string($prefix) && is_string($directory) && rtrim($directory, '/') === 'src') {
            $sourceNamespace = rtrim($prefix, '\\');
        }
    }
}
if ($sourceNamespace === '') {
    fwrite(STDERR, "composer file has no autoload PSR-4 prefix for src/: $composerFile\n");
    exit(2);
}
// Matches a fully qualified project name in prose or code.
$symbolPattern = '/\\\\?' . preg_quote($sourceNamespace, '/') . '(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+/';
// A gate that cannot read its input must not report success.
$readInput = static function (string $path, string $what): string {
    $contents = is_readable($path) ? file_get_contents($path) : false;
    if ($contents === false) {
        fwrite(STDERR, "Cannot read $what: $path\n");
        exit(2);
    }
    return $contents;
};

/** @var array<string, true> $classes */
$classes = [];
/** @var array<string, true> $sourceDirectories */
$sourceDirectories = array_fill_keys($testNamespaces, true);
// Register every src/ directory as a namespace, even one with no PHP file yet:
// docs may name a planned namespace before its first class lands (#1137).
$namespaceForDirectory = static function (string $directory) use ($sourceRoot, $sourceNamespace): string {
    $relativeDirectory = substr($directory, strlen($sourceRoot));
    while ($relativeDirectory !== '' && $relativeDirectory[0] === DIRECTORY_SEPARATOR) {
        $relativeDirectory = substr($relativeDirectory, 1);
    }
    $directoryNamespace = str_replace(DIRECTORY_SEPARATOR, '\\', $relativeDirectory);
    return $directoryNamespace === ''
        ? $sourceNamespace
        : $sourceNamespace . '\\' . $directoryNamespace;
};
$sourceDirectoriesWalk = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($sourceDirectoriesWalk as $entry) {
    if ($entry instanceof SplFileInfo && $entry->isDir()) {
        $sourceDirectories[$namespaceForDirectory($entry->getPathname())] = true;
    }
}
$sourceDirectories[$namespaceForDirectory($sourceRoot)] = true;
$sourceFiles = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($sourceFiles as $sourceFile) {
    if (
        !$sourceFile instanceof SplFileInfo
        || !$sourceFile->isFile()
        || $sourceFile->getExtension() !== 'php'
    ) {
        continue;
    }

    $source = $readInput($sourceFile->getPathname(), 'source file');

    $tokens = token_get_all($source);
    $namespace = '';
    foreach ($tokens as $index => $token) {
        if (!is_array($token) || $token[0] !== T_NAMESPACE) {
            continue;
        }
        $namespaceParts = [];
        for ($cursor = $index + 1; isset($tokens[$cursor]); $cursor++) {
            $part = $tokens[$cursor];
            if ($part === ';' || $part === '{') {
                break;
            }
            if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespaceParts[] = $part[1];
            }
        }
        $namespace = implode('\\', $namespaceParts);
        break;
    }

    foreach ($tokens as $index => $token) {
        if (!is_array($token) || !in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            continue;
        }
        if ($token[0] === T_CLASS) {
            $previous = $index - 1;
            while (
                $previous >= 0
                && is_array($tokens[$previous])
                && in_array($tokens[$previous][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ) {
                $previous--;
            }
            if (
                $previous >= 0
                && is_array($tokens[$previous])
                && in_array($tokens[$previous][0], [T_NEW, T_DOUBLE_COLON], true)
            ) {
                continue;
            }
        }

        $nameIndex = $index + 1;
        while (isset($tokens[$nameIndex]) && is_array($tokens[$nameIndex]) && $tokens[$nameIndex][0] !== T_STRING) {
            $nameIndex++;
        }
        if (!isset($tokens[$nameIndex]) || !is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_STRING) {
            continue;
        }

        $classes[($namespace === '' ? '' : $namespace . '\\') . $tokens[$nameIndex][1]] = true;
    }

    $namespace = $namespaceForDirectory($sourceFile->getPath());
    $sourceDirectories[$namespace] = true;
}

/** @var list<class-string> $projectTypes */
$projectTypes = [];
/** @var array<string, list<class-string>> $shortNames */
$shortNames = [];
foreach (array_keys($classes) as $className) {
    if (class_exists($className) || interface_exists($className)) {
        $projectTypes[] = $className;
        $shortNames[strtolower((new ReflectionClass($className))->getShortName())][] = $className;
    }
}

$errors = [];
// Bare class names that a PHP fence may use without a use statement. A name that is the short
// name of one project class is checked as that class, unless the fence declares the name itself.
// Names are compared case-insensitively. To allow a new name, add it to this list. Prefer a use
// statement in the fence.
$allowedUnqualifiedClasses = array_fill_keys([
    'ChunkEntry',
    'ConnectionException',
    'CreditRequestV1',
    'DeclarePublisherRequestV1',
    'DeserializationException',
    'InvalidArgumentException',
    'KeyValue',
    'Logger',
    'LogicException',
    'Message',
    'MetadataRequestV1',
    'NullLogger',
    'OpenRequestV1',
    'PhpBinarySerializer',
    'Producer',
    'ProtocolException',
    'ReadBuffer',
    'ReflectionClass',
    'StreamConnection',
    'StreamHandler',
    'SubscribeRequestV1',
    'TuneResponseV1',
    'WriteBuffer',
], true);
$allowedUnqualifiedClasses = array_fill_keys(
    array_map(strtolower(...), array_keys($allowedUnqualifiedClasses)),
    true
);
// The project class that each allowed bare name means, or null.
$bareNames = [];
foreach (array_keys($allowedUnqualifiedClasses) as $name) {
    $bareNames[$name] = count($shortNames[$name] ?? []) === 1 ? $shortNames[$name][0] : null;
}
$markdownFiles = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($docsRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($markdownFiles as $markdownFile) {
    if (
        !$markdownFile instanceof SplFileInfo
        || !$markdownFile->isFile()
        || $markdownFile->getExtension() !== 'md'
    ) {
        continue;
    }
    $markdown = $readInput($markdownFile->getPathname(), 'docs page');

    $relativePath = str_starts_with($markdownFile->getPathname(), $repositoryRoot . DIRECTORY_SEPARATOR)
        ? ltrim(substr($markdownFile->getPathname(), strlen($repositoryRoot)), DIRECTORY_SEPARATOR)
        : ltrim(substr($markdownFile->getPathname(), strlen($docsRoot)), DIRECTORY_SEPARATOR);
    $lines = explode("\n", str_replace("\r\n", "\n", $markdown));
    $fence = null;
    $fenceStart = 0;
    $fenceText = [];
    $ignoreNextFence = false;
    $checkFence = static function (
        array $block,
        int $startLine,
        string $path,
        array &$errors,
        array $classes,
        array $sourceDirectories
    ) use (
        $testNamespaces,
        $sourceNamespace,
        $symbolPattern,
        $bareNames,
        $projectTypes
    ): void {
        $code = implode("\n", $block);
        $knownNamespace = static function (string $name) use ($sourceDirectories, $testNamespaces): bool {
            if (isset($sourceDirectories[$name])) {
                return true;
            }
            foreach ($sourceDirectories as $directory => $_) {
                if (str_starts_with($directory, $name . '\\')) {
                    return true;
                }
                if (
                    in_array($directory, $testNamespaces, true)
                    && str_starts_with($name, $directory . '\\')
                ) {
                    return true;
                }
            }
            return false;
        };
        $imports = [];
        if (
            preg_match_all(
                '/^\s*use\s+(?!function\b|const\b)([^;]+);/mi',
                $code,
                $useMatches,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE
            )
        ) {
            foreach ($useMatches as $useMatch) {
                $declaration = trim($useMatch[1][0]);
                if (
                    str_contains($declaration, '{')
                    || str_contains($declaration, ',')
                ) {
                    continue;
                }
                if (
                    preg_match(
                        '/^([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?$/i',
                        $declaration,
                        $parts
                    )
                ) {
                    $fqcn = ltrim($parts[1], '\\');
                    $alias = $parts[2] ?? substr($fqcn, (int) strrpos('\\' . $fqcn, '\\'));
                    $imports[strtolower($alias)] = $fqcn;
                    if (
                        str_starts_with($fqcn, $sourceNamespace . '\\')
                        && !isset($classes[$fqcn])
                        && !$knownNamespace($fqcn)
                    ) {
                        $line = $startLine + substr_count(substr($code, 0, $useMatch[0][1]), "\n");
                        $errors[] = sprintf('%s:%d: unknown class %s', $path, $line, $fqcn);
                    }
                }
            }
        }

        if (
            preg_match_all(
                $symbolPattern,
                $code,
                $symbolMatches,
                PREG_OFFSET_CAPTURE
            )
        ) {
            foreach ($symbolMatches[0] as [$symbol, $offset]) {
                $fqcn = ltrim($symbol, '\\');
                if (isset($classes[$fqcn]) || $knownNamespace($fqcn)) {
                    continue;
                }
                $line = $startLine + substr_count(substr($code, 0, $offset), "\n");
                $errors[] = sprintf('%s:%d: unknown class %s', $path, $line, $fqcn);
            }
        }

        $checker = new DocsFenceChecker(
            $code,
            $startLine,
            $path,
            $imports,
            $bareNames,
            $projectTypes,
            $sourceNamespace
        );
        array_push($errors, ...$checker->check());
    };

    foreach ($lines as $lineIndex => $line) {
        if ($fence === null) {
            if (preg_match_all($symbolPattern, $line, $symbols)) {
                foreach ($symbols[0] as $symbol) {
                    $fqcn = rtrim(ltrim($symbol, '\\'), '\\');
                    $isNamespace = isset($sourceDirectories[$fqcn]);
                    if (!$isNamespace) {
                        foreach ($sourceDirectories as $directory => $_) {
                            if (str_starts_with($directory, $fqcn . '\\')) {
                                $isNamespace = true;
                                break;
                            }
                        }
                    }
                    if (isset($classes[$fqcn]) || $isNamespace) {
                        continue;
                    }
                    $errors[] = sprintf('%s:%d: unknown class %s', $relativePath, $lineIndex + 1, $fqcn);
                }
            }
            if (trim($line) === '<!-- docs-lint: ignore -->') {
                $ignoreNextFence = true;
                continue;
            }
            // The full info string matters: 'php docs-lint-ignore' must be seen whole,
            // not just its first token (#1119).
            if (preg_match('/^\s*(```+|~~~+)\s*([^\s`][^`]*)?$/', $line, $matches)) {
                $tag = strtolower(trim($matches[2] ?? ''));
                $fence = $matches[1];
                $fenceStart = $lineIndex + 2;
                $fenceText = [];
                $ignore = $ignoreNextFence || str_contains($tag, 'docs-lint-ignore');
                $ignoreNextFence = false;
                if ($ignore) {
                    $fence = 'ignored:' . $fence;
                }
            } else {
                $ignoreNextFence = false;
            }
            continue;
        }
        if (preg_match('/^\s*(```+|~~~+)\s*$/', $line, $matches)) {
            if (!str_starts_with($fence, 'ignored:')) {
                $tagLine = $lines[$fenceStart - 2] ?? '';
                if (preg_match('/^\s*(```+|~~~+)\s*php\b/i', $tagLine)) {
                    $checkFence(
                        $fenceText,
                        $fenceStart,
                        $relativePath,
                        $errors,
                        $classes,
                        $sourceDirectories
                    );
                }
            }
            $fence = null;
            $fenceText = [];
            continue;
        }
        $fenceText[] = $line;
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Documentation symbol errors:\n" . implode("\n", array_unique($errors)) . "\n");
    exit(1);
}

echo "All class references, constructor calls and method calls in PHP docs fences resolve.\n";
exit(0);
