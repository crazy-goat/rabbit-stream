<?php

/**
 * Check project class references, constructor calls and method calls in docs PHP fences.
 *
 * Usage: php bin/check-docs-symbols.php [docs-root [composer-json]]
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
 * - Scopes are not separated: a variable name with two types, or with one unknown binding,
 *   `foreach`, destructuring, `instanceof`, `&` or `global`, is skipped in the whole fence.
 *   A by-reference argument of a function is not seen.
 * - `self`, `static`, `parent`, `$this` and classes that the fence declares are skipped.
 * - A class with `__call` or `__callStatic` accepts every method name.
 * - A constructor call with `...` (spread, or a comment that holds it) is not checked for
 *   required arguments. Argument types and method arguments are not checked.
 */

declare(strict_types=1);

use CrazyGoat\RabbitStream\Bin\DocsFenceChecker;

require_once __DIR__ . '/lib/DocsFenceChecker.php';

$repositoryRoot = dirname(__DIR__);
// The default scope is docs/en on purpose: docs/archive/ is deliberately excluded (#766).
// Its README says the notes there "describe past development states, not the current
// RabbitStream API", so checking them would report stale symbols that will never be fixed.
// An explicitly passed docs-root argument is still honoured exactly as before.
$docsRoot = $argv[1] ?? $repositoryRoot . '/docs/en';
$composerFile = $argv[2] ?? $repositoryRoot . '/composer.json';
$sourceRoot = $repositoryRoot . '/src';
$autoload = $repositoryRoot . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (!is_dir($docsRoot)) {
    fwrite(STDERR, "Usage: php bin/check-docs-symbols.php [docs-root [composer-json]]\n");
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

/** @var array<string, array{file: string, parameters: list<string>, parent: ?string}> $classes */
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
if (is_dir($sourceRoot)) {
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
}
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

    /** @var array<string, array{parameters: list<string>, parent: ?string}> $classNames */
    $classNames = [];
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

        $className = ($namespace === '' ? '' : $namespace . '\\') . $tokens[$nameIndex][1];
        $classNames[$className] = ['parameters' => [], 'parent' => null];
        for ($parentIndex = $nameIndex + 1; isset($tokens[$parentIndex]); $parentIndex++) {
            $parentToken = $tokens[$parentIndex];
            if ($parentToken === '{') {
                break;
            }
            if (is_array($parentToken) && $parentToken[0] === T_EXTENDS) {
                $parentName = '';
                for ($nameCursor = $parentIndex + 1; isset($tokens[$nameCursor]); $nameCursor++) {
                    $parentPart = $tokens[$nameCursor];
                    if (is_array($parentPart) && $parentPart[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (
                        !is_array($parentPart)
                        || !in_array($parentPart[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                    ) {
                        break;
                    }
                    $parentName .= $parentPart[1];
                }
                $classNames[$className]['parent'] = str_starts_with($parentName, '\\')
                    ? ltrim($parentName, '\\')
                    : ($namespace === '' ? $parentName : $namespace . '\\' . $parentName);
                break;
            }
        }

        // Locate the class body and collect constructor parameter names.
        $bodyStart = $nameIndex;
        while (isset($tokens[$bodyStart]) && $tokens[$bodyStart] !== '{') {
            $bodyStart++;
        }
        if (!isset($tokens[$bodyStart])) {
            continue;
        }
        $depth = 1;
        for ($cursor = $bodyStart + 1; isset($tokens[$cursor]) && $depth > 0; $cursor++) {
            $part = $tokens[$cursor];
            if ($part === '{') {
                $depth++;
                continue;
            }
            if ($part === '}') {
                $depth--;
                continue;
            }
            if ($depth !== 1 || !is_array($part) || $part[0] !== T_FUNCTION) {
                continue;
            }

            $functionIndex = $cursor + 1;
            while (
                isset($tokens[$functionIndex])
                && is_array($tokens[$functionIndex])
                && in_array(
                    $tokens[$functionIndex][0],
                    [T_WHITESPACE, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG],
                    true
                )
            ) {
                $functionIndex++;
            }
            if (
                !isset($tokens[$functionIndex])
                || !is_array($tokens[$functionIndex])
                || $tokens[$functionIndex][0] !== T_STRING
                || strtolower($tokens[$functionIndex][1]) !== '__construct'
            ) {
                continue;
            }

            $openParen = $functionIndex + 1;
            while (isset($tokens[$openParen]) && $tokens[$openParen] !== '(') {
                $openParen++;
            }
            $parameterTokens = [];
            $parameterDepth = 1;
            for ($paramIndex = $openParen + 1; isset($tokens[$paramIndex]) && $parameterDepth > 0; $paramIndex++) {
                $part = $tokens[$paramIndex];
                if ($part === '(') {
                    $parameterDepth++;
                } elseif ($part === ')') {
                    $parameterDepth--;
                }
                if ($parameterDepth > 0) {
                    $parameterTokens[] = $part;
                }
            }

            $segments = [];
            $segment = [];
            $parenDepth = 0;
            $bracketDepth = 0;
            $braceDepth = 0;
            foreach ($parameterTokens as $part) {
                if ($part === ',' && $parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                    $segments[] = $segment;
                    $segment = [];
                    continue;
                }
                if ($part === '(') {
                    $parenDepth++;
                } elseif ($part === ')') {
                    $parenDepth--;
                } elseif ($part === '[') {
                    $bracketDepth++;
                } elseif ($part === ']') {
                    $bracketDepth--;
                } elseif ($part === '{') {
                    $braceDepth++;
                } elseif ($part === '}') {
                    $braceDepth--;
                }
                $segment[] = $part;
            }
            if ($segment !== []) {
                $segments[] = $segment;
            }
            $parameterNames = [];
            foreach ($segments as $segment) {
                foreach ($segment as $part) {
                    if (is_array($part) && $part[0] === T_VARIABLE) {
                        $parameterNames[] = substr($part[1], 1);
                        break;
                    }
                }
            }
            $classNames[$className]['parameters'] = $parameterNames;
            break;
        }
    }

    foreach ($classNames as $className => $class) {
        $classes[$className] = [
            'file' => $sourceFile->getPathname(),
            'parameters' => $class['parameters'],
            'parent' => $class['parent'],
        ];
    }

    $namespace = $namespaceForDirectory($sourceFile->getPath());
    $sourceDirectories[$namespace] = true;
}

foreach ($classes as $className => $class) {
    if (class_exists($className)) {
        $constructor = (new ReflectionClass($className))->getConstructor();
        $classes[$className]['parameters'] = $constructor instanceof \ReflectionMethod
            ? array_map(
                static fn (ReflectionParameter $parameter): string => $parameter->getName(),
                $constructor->getParameters()
            )
            : [];
        continue;
    }

    $parent = $class['parent'];
    while (is_string($parent) && isset($classes[$parent])) {
        $classes[$className]['parameters'] = array_values(array_unique(array_merge(
            $classes[$className]['parameters'],
            $classes[$parent]['parameters']
        )));
        $parent = $classes[$parent]['parent'];
    }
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
// Bare class names that a PHP fence may use without a use statement. The checker does not
// check the named arguments of a constructor call to one of these names. Names are compared
// case-insensitively. To allow a new name, add it to this list. Prefer a use statement in the fence.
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
// An allow-listed name that is the short name of one project class is checked as that class.
$bareNames = [];
foreach (array_keys($allowedUnqualifiedClasses) as $name) {
    if (count($shortNames[$name] ?? []) === 1) {
        $bareNames[$name] = $shortNames[$name][0];
    }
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
        array $sourceDirectories,
        array $allowedUnqualifiedClasses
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

        if (
            !preg_match_all(
                '/\bnew\s+([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*\(/',
                $code,
                $constructors,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE
            )
        ) {
            return;
        }
        foreach ($constructors as $constructor) {
            $classToken = $constructor[1][0];
            $offset = $constructor[1][1];
            if (str_starts_with($classToken, '\\')) {
                $fqcn = ltrim($classToken, '\\');
            } elseif (str_contains($classToken, '\\')) {
                $fqcn = $sourceNamespace . '\\' . $classToken;
            } else {
                $fqcn = $imports[strtolower($classToken)] ?? $bareNames[strtolower($classToken)] ?? '';
            }
            if ($fqcn === '') {
                if (
                    !in_array(strtolower($classToken), ['class', 'self', 'parent', 'static'], true)
                    && !isset($allowedUnqualifiedClasses[strtolower($classToken)])
                    && !preg_match('/\b(?:class|enum)\s+' . $classToken . '\b/i', $code)
                ) {
                    $line = $startLine + substr_count(substr($code, 0, $offset), "\n");
                    $errors[] = sprintf(
                        '%s:%d: class %s is not imported or fully qualified — the fence cannot be checked. '
                        . 'Add a use statement or the fully qualified name, or add the bare name to '
                        . '$allowedUnqualifiedClasses in bin/check-docs-symbols.php',
                        $path,
                        $line,
                        $classToken
                    );
                }
                continue;
            }
            if (!isset($classes[$fqcn])) {
                continue;
            }

            $open = strpos($code, '(', $offset + strlen($classToken));
            if ($open === false) {
                continue;
            }
            $depth = 1;
            $quote = '';
            $escaped = false;
            $argument = '';
            $arguments = [];
            $argumentOffset = $open + 1;
            for ($cursor = $open + 1, $length = strlen($code); $cursor < $length && $depth > 0; $cursor++) {
                $character = $code[$cursor];
                if ($quote !== '') {
                    $argument .= $character;
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($character === '\\') {
                        $escaped = true;
                    } elseif ($character === $quote) {
                        $quote = '';
                    }
                    continue;
                }
                if (in_array($character, ["'", '"', '`'], true)) {
                    $quote = $character;
                    $argument .= $character;
                } elseif (in_array($character, ['(', '[', '{'], true)) {
                    $depth++;
                    $argument .= $character;
                } elseif ($character === ')' && $depth === 1) {
                    if (trim($argument) !== '') {
                        $arguments[] = ['text' => $argument, 'offset' => $argumentOffset];
                    }
                    break;
                } elseif (in_array($character, [')', ']', '}'], true)) {
                    $depth--;
                    $argument .= $character;
                } elseif ($character === ',' && $depth === 1) {
                    $arguments[] = ['text' => $argument, 'offset' => $argumentOffset];
                    $argument = '';
                    $argumentOffset = $cursor + 1;
                } else {
                    $argument .= $character;
                }
            }

            foreach ($arguments as $argument) {
                if (!preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*:(?!:)/', $argument['text'], $namedArgument)) {
                    continue;
                }
                if (in_array($namedArgument[1], $classes[$fqcn]['parameters'], true)) {
                    continue;
                }
                $line = $startLine + substr_count(substr($code, 0, $argument['offset']), "\n");
                $errors[] = sprintf('%s:%d: unknown named argument %s for %s', $path, $line, $namedArgument[1], $fqcn);
            }
        }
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
                        $sourceDirectories,
                        $allowedUnqualifiedClasses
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

echo "All class references and named constructor arguments in PHP docs fences resolve.\n";
exit(0);
