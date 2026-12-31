<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Util;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class CheckInlineClassNamesTest extends TestCase
{
    private const HEADER = "<?php\n\nnamespace App;\n\n";

    private const DIRECTORIES = ['src', 'tests', 'examples', 'bin'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/inline-names-' . bin2hex(random_bytes(6));
        foreach (self::DIRECTORIES as $directory) {
            mkdir($this->root . '/' . $directory, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{string}> */
    public static function inlineNames(): iterable
    {
        yield 'new' => ['new \Foo\Bar();'];
        yield 'global class' => ['new \DateTime();'];
        yield 'catch' => ['try {} catch (\Throwable) {}'];
        yield 'instanceof' => ['$a instanceof \Foo;'];
        yield 'parameter type' => ['function f(\Foo $a) {}'];
        yield 'union return type' => ['function f(): int|\Foo {}'];
        yield 'nullable property type' => ['class A { private ?\Foo $a; }'];
        yield 'class constant' => ['$a = \Foo::class;'];
        yield 'attribute' => ['#[\Foo] class A {}'];
        yield 'static call' => ['\Foo::bar();'];
        yield 'extends' => ['class A extends \Foo {}'];
        yield 'trait use' => ['class A { use \Foo; }'];
    }

    #[DataProvider('inlineNames')]
    public function testFailsOnInlineNameInEveryDirectory(string $code): void
    {
        foreach (self::DIRECTORIES as $directory) {
            file_put_contents($this->root . '/' . $directory . '/A.php', self::HEADER . $code);
        }

        [$exit, $output] = $this->runCommand($this->checker());

        $this->assertSame(1, $exit, $output);
        foreach (self::DIRECTORIES as $directory) {
            $this->assertStringContainsString($directory . '/A.php:5: inline class name \\', $output);
        }
    }

    #[DataProvider('inlineNames')]
    public function testFixerRejectsInlineName(string $code): void
    {
        $file = $this->root . '/src/A.php';
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\n" . $code . "\n");
        $repository = dirname(__DIR__, 2);

        [$exit, $output] = $this->runCommand([
            PHP_BINARY,
            $repository . '/vendor/bin/php-cs-fixer',
            'fix',
            '--dry-run',
            '--diff',
            '--using-cache=no',
            '--path-mode=override',
            '--config=' . $repository . '/.php-cs-fixer.dist.php',
            $file,
        ]);

        $this->assertNotSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/^\+use (Foo|Foo\\\\Bar|DateTime|Throwable);$/m', $output);
    }

    public function testFailsOnNameClashThatNeedsAnAlias(): void
    {
        file_put_contents(
            $this->root . '/src/A.php',
            self::HEADER . "class Error extends \Error {}\n"
        );

        [$exit, $output] = $this->runCommand($this->checker());

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('src/A.php:5: inline class name \Error', $output);
    }

    public function testFailsOnQualifiedNameInFileWithoutNamespace(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n\nnew Foo\Bar();\n");

        [$exit, $output] = $this->runCommand($this->checker());

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('src/A.php:3: inline class name Foo\Bar', $output);
    }

    public function testAllowsImportsFunctionsConstantsStringsAndComments(): void
    {
        file_put_contents($this->root . '/src/A.php', self::HEADER . <<<'PHP'
            use Foo\Bar;
            use Foo\Baz as Qux;

            /** @param \Foo\Doc $a */
            function f($a) {
                // new \Foo\Comment()
                \strlen('\Foo\InString');
                \Foo\helper(\PHP_INT_MAX, \Foo\VALUE);
                new Bar(); new Qux(); new Sub\Relative();
            }
            PHP);

        [$exit, $output] = $this->runCommand($this->checker());

        $this->assertSame(0, $exit, $output);
    }

    /** @return list<string> */
    private function checker(): array
    {
        return [PHP_BINARY, dirname(__DIR__, 2) . '/bin/check-inline-class-names.php', $this->root];
    }

    /**
     * @param list<string> $command
     * @return array{int, string}
     */
    private function runCommand(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $output .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
