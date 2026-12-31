<?php

/**
 * Check that the API reference pages and the public methods of their classes agree.
 *
 * Usage: php bin/check-api-reference.php [api-reference-docs-root]
 *
 * Every *.md page must be mapped to a class in $classes or listed in $nonClassPages.
 * Each public method that the class declares must be documented. Each documented method must
 * exist and be public: a `##`-`######` heading that starts with `name(`, or a `function name(`
 * signature in the Overview section. A `## <Name> Class` heading makes the headings below it
 * belong to that project class. Pages in $nonClassPages are not checked.
 */

declare(strict_types=1);

use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\SuperStreamConsumer;
use CrazyGoat\RabbitStream\Client\SuperStreamProducer;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\ResponseBuilder;
use CrazyGoat\RabbitStream\StreamConnection;

$repositoryRoot = dirname(__DIR__);
$docsRoot = $argv[1] ?? $repositoryRoot . '/docs/en/api-reference';
$classes = [
    'connection.md' => Connection::class,
    'producer.md' => Producer::class,
    'consumer.md' => Consumer::class,
    'super-stream-producer.md' => SuperStreamProducer::class,
    'super-stream-consumer.md' => SuperStreamConsumer::class,
    'stream-connection.md' => StreamConnection::class,
    'read-buffer.md' => ReadBuffer::class,
    'write-buffer.md' => WriteBuffer::class,
    'response-builder.md' => ResponseBuilder::class,
    'message.md' => Message::class,
    'open-response.md' => OpenResponseV1::class,
];
// Pages that describe many types, not one class.
$nonClassPages = ['enums.md', 'value-objects.md'];
$autoload = $repositoryRoot . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (!is_dir($docsRoot)) {
    fwrite(STDERR, "Usage: php bin/check-api-reference.php [api-reference-docs-root]\n");
    exit(2);
}

$errors = [];
try {
    $pages = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docsRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($pages as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'md') {
            continue;
        }
        $page = ltrim(substr($file->getPathname(), strlen($docsRoot)), DIRECTORY_SEPARATOR);
        if (!isset($classes[$page]) && !in_array($page, $nonClassPages, true)) {
            $errors[] = sprintf(
                '%s: page is not mapped to a class; add it to $classes or $nonClassPages in '
                . 'bin/check-api-reference.php',
                $page
            );
        }
    }
} catch (UnexpectedValueException $exception) {
    fwrite(STDERR, "Cannot read API reference directory: {$exception->getMessage()}\n");
    exit(2);
}

foreach ($classes as $page => $className) {
    $path = $docsRoot . '/' . $page;
    if (!is_file($path)) {
        $errors[] = sprintf('%s: missing API reference page for %s', $page, $className);
        continue;
    }
    if (!class_exists($className)) {
        $errors[] = sprintf('%s: class %s does not exist', $page, $className);
        continue;
    }

    $content = is_readable($path) ? file_get_contents($path) : false;
    if ($content === false) {
        fwrite(STDERR, "Cannot read API reference page: $path\n");
        exit(2);
    }

    $overview = '';
    if (preg_match('/^##+\s+(?:Class )?Overview\s*\R(.*?)(?=^##+\s|\z)/ms', $content, $matches)) {
        $overview = $matches[1];
    }

    $reflection = new ReflectionClass($className);
    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (
            $method->isConstructor()
            || $method->isDestructor()
            || str_starts_with($method->getName(), '__')
            || $method->getDeclaringClass()->getName() !== $className
        ) {
            continue;
        }

        $name = preg_quote($method->getName(), '/');
        $heading = preg_match('/^#{1,6}\s+[^\r\n]*\b' . $name . '\s*\(\s*\)[^\r\n]*$/mi', $content) === 1;
        $overviewEntry = preg_match('/\b' . $name . '\s*\(/', $overview) === 1;
        if (!$heading && !$overviewEntry) {
            $errors[] = sprintf('%s: undocumented public method %s::%s()', $page, $className, $method->getName());
        }
    }

    // The reverse direction: each documented method exists.
    $section = $reflection;
    $inOverview = false;
    $inFence = false;
    foreach (explode("\n", str_replace("\r\n", "\n", $content)) as $index => $line) {
        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $inFence = !$inFence;
            continue;
        }
        $documented = [];
        if ($inFence) {
            if ($inOverview && preg_match('/\bfunction\s+(\w+)\s*\(/', $line, $matches) === 1) {
                $documented = [$reflection, $matches[1]];
            }
        } elseif (preg_match('/^##\s+(.*?)\s*$/', $line, $matches) === 1) {
            $inOverview = preg_match('/^(?:Class )?Overview$/', $matches[1]) === 1;
            $section = $reflection;
            $name = preg_replace('/\s+Class$/', '', $matches[1]);
            foreach (['Client', 'VO'] as $namespace) {
                $candidate = 'CrazyGoat\\RabbitStream\\' . $namespace . '\\' . $name;
                if (class_exists($candidate)) {
                    $section = new ReflectionClass($candidate);
                }
            }
        }
        if (!$inFence && preg_match('/^#{2,6}\s+`?(?:(\w+)::|\$\w+->)?(\w+)\(/', $line, $matches) === 1) {
            $qualifier = $matches[1];
            $target = match ($qualifier) {
                '', $section->getShortName() => $section,
                $reflection->getShortName() => $reflection,
                default => null,
            };
            $documented = [$target, $matches[2], $qualifier];
        }
        if ($documented === []) {
            continue;
        }
        [$target, $name] = $documented;
        $exists = $target instanceof ReflectionClass && $target->hasMethod($name);
        if (!$exists || !$target->getMethod($name)->isPublic()) {
            $errors[] = sprintf(
                '%s:%d: documented method %s::%s() is not a public method of the class',
                $page,
                $index + 1,
                $target?->getName() ?? $documented[2] ?? '',
                $name
            );
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, "API reference drift detected:\n" . implode("\n", $errors) . "\n");
    exit(1);
}

echo "The API reference pages and the public methods of their classes agree.\n";
exit(0);
