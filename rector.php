<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Set\ValueObject\SetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/examples',
        __DIR__ . '/bin',
    ])
    ->withPhpVersion(\Rector\ValueObject\PhpVersion::PHP_81)
    ->withSets([
        LevelSetList::UP_TO_PHP_81,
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
