<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/examples', __DIR__ . '/bin'])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@PSR12' => true,
        // The code uses both `fn(` and `fn (`, and both `new class {` and `new class (`.
        // Keep the next two rules off. PHP_CodeSniffer does not check these forms either.
        // PHP_CodeSniffer checks named functions and classes, so phpcs.xml.dist keeps that check.
        'function_declaration' => false,
        'class_definition' => false,
        'new_with_parentheses' => ['anonymous_class' => false],
        'declare_strict_types' => true,
        // Imports classes that are written inline with a full name. Functions and constants stay.
        // `phpdoc_tags` is empty: this rule leaves docblocks as written.
        // bin/check-inline-class-names.php finds the names this rule cannot import (name clashes).
        'fully_qualified_strict_types' => ['import_symbols' => true, 'phpdoc_tags' => []],
        // The rule above leaves global classes (`\Throwable`) in namespaced files. This rule also
        // shortens global classes in docblocks; it has no option to turn that off.
        'global_namespace_import' => [
            'import_classes' => true,
            'import_functions' => null,
            'import_constants' => null,
        ],
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'trailing_comma_in_multiline' => ['elements' => ['arrays']],
        'ternary_to_null_coalescing' => true,
        'single_blank_line_at_eof' => true,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.cache');
