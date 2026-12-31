<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\Set\ValueObject\SetList;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/examples',
        __DIR__ . '/bin',
    ])
    ->withPhpVersion(PhpVersion::PHP_81)
    // Replaces LevelSetList::UP_TO_PHP_81, deprecated in Rector 2.9.4. php81 caps
    // the polyfill rules at PHP 8.1 too; rules for later versions stay inactive
    // because of withPhpVersion() above.
    ->withPhpSets(php81: true)
    // Rules that add a class name import it, as PHP-CS-Fixer requires. PHP-CS-Fixer
    // removes unused imports, and docblocks stay as written.
    ->withImportNames(importDocBlockNames: false, removeUnusedImports: false)
    ->withSets([
        SetList::DEAD_CODE,
        SetList::CODE_QUALITY,
        SetList::TYPE_DECLARATION,
        SetList::PRIVATIZATION,
    ])
    // The empty missingMethod() in this test is intentional: the guard test
    // builds a ReflectionMethod for it, so removing it breaks the test.
    ->withSkip([
        RemoveEmptyClassMethodRector::class => [
            __DIR__ . '/tests/Contract/InterfaceImplementationTest.php',
        ],
    ]);
