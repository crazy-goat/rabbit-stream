<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Contract;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Guards #917: every type in CrazyGoat\RabbitStream\Internal carries a class-level
 * @internal tag, and every class there is final.
 *
 * The namespace is outside the public API freeze only because of these two rules:
 * the @internal tag marks the type as not public API, and final stops a subclass
 * outside the library from depending on it. bin/check-api-signature.php skips the
 * directory, so a type that breaks a rule would leave the freeze unchecked.
 *
 * src/Internal/ holds only a placeholder today, so the loop runs zero times until
 * stage 1 adds the first class. The directory assertion still fails when the
 * placeholder is removed.
 */
class InternalNamespaceTest extends TestCase
{
    private const INTERNAL_DIR = __DIR__ . '/../../src/Internal';
    private const INTERNAL_NAMESPACE = 'CrazyGoat\\RabbitStream\\Internal\\';

    public function testInternalDirectoryExists(): void
    {
        $this->assertDirectoryExists(self::INTERNAL_DIR);
    }

    public function testEveryTypeInInternalNamespaceIsTaggedAndEveryClassIsFinal(): void
    {
        foreach ($this->internalTypes() as $className => $file) {
            $reflection = new ReflectionClass($className);

            $documentation = $reflection->getDocComment();
            $this->assertIsString(
                $documentation,
                sprintf('%s (%s) must have a class-level docblock with @internal', $className, $file),
            );
            $this->assertMatchesRegularExpression(
                '/@internal\b/',
                $documentation,
                sprintf('%s (%s) must carry @internal in its class-level docblock', $className, $file),
            );

            // An interface or a trait cannot be final, and an enum is final already.
            if ($reflection->isInterface() || $reflection->isTrait() || $reflection->isEnum()) {
                continue;
            }
            $this->assertTrue(
                $reflection->isFinal(),
                sprintf('%s (%s) must be final', $className, $file),
            );
        }
    }

    /**
     * @return array<class-string, string> class name => file path
     */
    private function internalTypes(): array
    {
        $this->assertDirectoryExists(self::INTERNAL_DIR);

        $types = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::INTERNAL_DIR, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen(self::INTERNAL_DIR) + 1, -strlen('.php'));
            $className = self::INTERNAL_NAMESPACE . str_replace('/', '\\', $relative);
            // Loaded by file, not by name: a file whose type name does not match its path
            // must fail here instead of making the autoloader include it twice.
            require_once $file->getPathname();
            $exists = class_exists($className, false)
                || interface_exists($className, false)
                || trait_exists($className, false)
                || enum_exists($className, false);
            $this->assertTrue(
                $exists,
                sprintf('%s must declare the type %s', $file->getPathname(), $className),
            );
            /** @var class-string $className */
            $types[$className] = $file->getPathname();
        }
        ksort($types);

        return $types;
    }
}
