<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Util;

use CrazyGoat\RabbitStream\Bin\DocsFenceChecker;
use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\DeleteSuperStreamRequestV1;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class CheckDocsSymbolsTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }

    public function testReportsClassReferenceOutsideCodeFence(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "See `\\CrazyGoat\\RabbitStream\\Missing\\Ghost`.\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:1: unknown class CrazyGoat\\RabbitStream\\Missing\\Ghost',
            $stderr
        );
    }

    public function testFailsOnUnknownClassWithPageLineAndSymbol(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "# Example\n\nSee `\\CrazyGoat\\RabbitStream\\Missing\\Ghost`.\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:3: unknown class CrazyGoat\\RabbitStream\\Missing\\Ghost',
            $stderr
        );
    }

    public function testFailsOnMissingClassInExistingNamespace(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nnew \\CrazyGoat\\RabbitStream\\Request\\Ghost();\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:2: unknown class CrazyGoat\\RabbitStream\\Request\\Ghost',
            $stderr
        );
    }

    public function testFailsOnUnknownImportedClass(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nuse CrazyGoat\\RabbitStream\\Missing\\Ghost;\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:2: unknown class CrazyGoat\\RabbitStream\\Missing\\Ghost',
            $stderr
        );
    }

    public function testAllowsImportFromTestSubnamespace(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertIsArray($composer['autoload-dev']['psr-4'] ?? null);
        $testNamespace = rtrim((string) array_key_first($composer['autoload-dev']['psr-4']), '\\');
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nuse {$testNamespace}\\Request\\SomeTest;\n```\n",
        ]);

        [$exit, $stdout, $stderr] = $this->runGate($docs);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('All class references, constructor calls and method calls', $stdout);
    }

    public function testFailsOnUnimportedBareConstructorClass(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nnew NopeClass();\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:2: class NopeClass is not imported or fully qualified',
            $stderr
        );
        $this->assertStringContainsString(
            'Add a use statement or the fully qualified name, or add the bare name to '
            . '$allowedUnqualifiedClasses in bin/check-docs-symbols.php',
            $stderr
        );
    }

    public function testAllowsBareConstructorClassFromAllowList(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nnew producer(...\$args);\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(0, $exit, $stderr);
    }

    public function testFailsOnUnknownNamedConstructorArgument(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => implode("\n", [
                '```php',
                'use CrazyGoat\\RabbitStream\\Request\\DeleteSuperStreamRequestV1;',
                '',
                "new DeleteSuperStreamRequestV1(superStream: 'events');",
                '```',
                '',
            ]),
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:4: unknown named argument superStream for '
            . DeleteSuperStreamRequestV1::class,
            $stderr
        );
    }

    public function testAllowsExistingNamedConstructorArgumentAndIgnoreMarker(): void
    {
        $docs = $this->makeDocs([
            'guide/valid.md' => implode("\n", [
                '```php',
                'use CrazyGoat\\RabbitStream\\Request\\DeleteSuperStreamRequestV1;',
                "new DeleteSuperStreamRequestV1(name: 'events');",
                '```',
                '',
            ]),
            'guide/illustrative.md' => implode("\n", [
                '<!-- docs-lint: ignore -->',
                '```php',
                'use CrazyGoat\\RabbitStream\\Missing\\Ghost;',
                'new Ghost(unknown: true);',
                '```',
                '',
            ]),
        ]);

        [$exit, $stdout, $stderr] = $this->runGate($docs);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('All class references, constructor calls and method calls', $stdout);
    }

    public function testFenceTagDocsLintIgnoreSuppressesPhpFence(): void
    {
        // GitHub #1119: the info string is two tokens (php + docs-lint-ignore);
        // capturing only the first token made the tag form a no-op.
        $docs = $this->makeDocs([
            'guide/illustrative.md' => implode("\n", [
                '```php docs-lint-ignore',
                'use CrazyGoat\\RabbitStream\\Missing\\Ghost;',
                'new Ghost(unknown: true);',
                '```',
                '',
            ]),
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(0, $exit, $stderr);
    }

    public function testPhpFenceWithoutOptOutStillReportsUnknownClass(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => implode("\n", [
                '```php',
                'use CrazyGoat\\RabbitStream\\Missing\\Ghost;',
                '```',
                '',
            ]),
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('unknown class', $stderr);
    }
    public function testNamespaceOfEmptySourceDirectoryIsKnown(): void
    {
        // GitHub #1137: a namespace whose src/ directory has no PHP file yet
        // must still be known, so docs can name a planned namespace.
        $project = $this->makeDocs([
            'src/Planned/.keep' => '',
            'docs/example.md' => "See `\\CrazyGoat\\RabbitStream\\Planned` .\n",
        ]);

        [$exit, , $stderr] = $this->runGate($project . '/docs', $this->composerFile(), $project);

        $this->assertSame(0, $exit, $stderr);
    }

    public function testUnknownNamespaceInUseIsNotTreatedAsClass(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => implode("\n", [
                '```php',
                'use CrazyGoat\\RabbitStream\\Request;',
                '```',
                '',
            ]),
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(0, $exit, $stderr);
    }

    public function testChecksOnlyPhpFences(): void
    {
        $docs = $this->makeDocs([
            'guide/example.md' => "```text\nCrazyGoat\\RabbitStream\\Missing\\Ghost\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs);

        $this->assertSame(0, $exit, $stderr);
    }

    public function testAllowsImportFromCustomTestPrefixInComposerJson(): void
    {
        $composer = $this->makeComposer('{"autoload": {"psr-4": {"CrazyGoat\\\\RabbitStream\\\\": "src/"}},'
            . ' "autoload-dev": {"psr-4": {"Foo\\\\Tests\\\\": "tests/"}}}');
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nuse Foo\\Tests\\Request\\SomeTest;\n```\n",
        ]);

        [$exit, $stdout, $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('All class references, constructor calls and method calls', $stdout);
    }

    public function testDefaultTestNamespaceIsNotAllowedWhenComposerJsonNamesAnotherPrefix(): void
    {
        $composer = $this->makeComposer('{"autoload": {"psr-4": {"CrazyGoat\\\\RabbitStream\\\\": "src/"}},'
            . ' "autoload-dev": {"psr-4": {"Foo\\\\Tests\\\\": "tests/"}}}');
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nuse CrazyGoat\\RabbitStream\\Tests\\Request\\SomeTest;\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'guide/example.md:2: unknown class CrazyGoat\\RabbitStream\\Tests\\Request\\SomeTest',
            $stderr
        );
    }

    public function testFailsWhenComposerJsonIsMissing(): void
    {
        $missing = $this->makeDocs(['marker.txt' => '']) . '/composer.json';
        $docs = $this->makeDocs(['guide/example.md' => "# Example\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $missing);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Cannot read composer file: ' . $missing, $stderr);
        $this->assertStringNotContainsString('Warning', $stderr);
    }

    public function testFailsWhenComposerJsonIsNotValidJson(): void
    {
        $composer = $this->makeComposer('{"autoload-dev": ');
        $docs = $this->makeDocs(['guide/example.md' => "# Example\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('composer file is not valid JSON: ' . $composer, $stderr);
        $this->assertStringNotContainsString('no autoload-dev PSR-4 prefix', $stderr);
    }

    public function testFailsWhenComposerJsonIsNotAnObject(): void
    {
        $composer = $this->makeComposer('"just a string"');
        $docs = $this->makeDocs(['guide/example.md' => "# Example\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('composer file is not a JSON object: ' . $composer, $stderr);
    }

    public function testFailsWhenComposerJsonHasNoAutoloadDevPrefix(): void
    {
        $composer = $this->makeComposer('{"autoload": {"psr-4": {"Foo\\\\": "src/"}}}');
        $docs = $this->makeDocs(['guide/example.md' => "# Example\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString(
            'composer file has no autoload-dev PSR-4 prefix for the test namespace: ' . $composer,
            $stderr
        );
    }

    public function testFailsWhenComposerJsonPrefixIsEmpty(): void
    {
        $composer = $this->makeComposer('{"autoload-dev": {"psr-4": {"": "tests/"}}}');
        $docs = $this->makeDocs(['guide/example.md' => "# Example\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('has no autoload-dev PSR-4 prefix', $stderr);
    }

    public function testFailsOnCallToMethodThatDoesNotExist(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\RabbitStream\Buffer\WriteBuffer;',
                '$buffer = new WriteBuffer();',
                '$frame = $buffer->getBytes();',
            ],
            'guide/example.md:4: unknown method CrazyGoat\RabbitStream\Buffer\WriteBuffer::getBytes()'
        );
    }

    public function testFailsOnUnknownMethodThroughFactoryReturnTypes(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\RabbitStream\Client\Connection;',
                '$connection = Connection::create();',
                "\$producer = \$connection->createProducer('s');",
                '$producer->publish("x");',
            ],
            'guide/example.md:5: unknown method CrazyGoat\RabbitStream\Contract\ProducerInterface::publish()'
        );
    }

    public function testFailsOnUnknownStaticMethodTypedParameterAndCaughtException(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\RabbitStream\Client\Connection;',
                'use CrazyGoat\RabbitStream\Exception\ProtocolException;',
                'Connection::connect();',
                'function run(Connection $c): void { $c->nope(); }',
                'try { } catch (ProtocolException $e) { $e->nope(); }',
                '(new Connection())->other();',
            ],
            'guide/example.md:4: unknown method CrazyGoat\RabbitStream\Client\Connection::connect()',
            'guide/example.md:5: unknown method CrazyGoat\RabbitStream\Client\Connection::nope()',
            'guide/example.md:6: unknown method CrazyGoat\RabbitStream\Exception\ProtocolException::nope()'
        );
    }

    public function testSkipsMethodCallsWhenTheReceiverTypeIsNotCertain(): void
    {
        $this->assertPhpFencePasses([
            'use CrazyGoat\RabbitStream\Buffer\WriteBuffer;',
            'use CrazyGoat\RabbitStream\Client\Connection;',
            '$assumed->nope();',
            '$a = new WriteBuffer(); $a = makeSomething(); $a->nope();',
            '$b = new WriteBuffer(); foreach ($list as $b) { $b->nope(); }',
            '$c = new WriteBuffer(); function f($c) { $c->nope(); }',
            '$d = $flag ? new WriteBuffer() : other(); $d->nope();',
            '$e = new WriteBuffer(); if ($e instanceof Other) { $e->nope(); }',
            '$f = new WriteBuffer(); [$f] = pair(); $f->nope();',
            '$g->nope(); $g = new WriteBuffer();',
            '$connection = Connection::create();',
            '$connection->createProducer("s")->querySequence();',
            'class Mine { public function x(): void { $this->nope(); self::nope(); } }',
            '$m = new Mine(); $m->nope();',
        ]);
    }

    public function testBracketsInInterpolatedStringsDoNotCountAsArguments(): void
    {
        $this->assertPhpFencePasses([
            'use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;',
            'new DeclarePublisherRequestV1(1, "$a) b", "stream");',
        ]);
    }

    public function testSkipsClassDeclaredByTheFence(): void
    {
        $this->assertPhpFencePasses([
            'class Producer { }',
            '$p = new Producer(); $p->nope();',
        ]);
    }

    public function testFailsOnMissingRequiredConstructorArgument(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;',
                "\$declare = new DeclarePublisherRequestV1(1, 'my-stream');",
            ],
            'guide/example.md:3: missing required argument $stream for '
            . DeclarePublisherRequestV1::class
        );
    }

    public function testAllowsElidedSpreadAndNamedConstructorArguments(): void
    {
        $this->assertPhpFencePasses([
            'use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;',
            'new DeclarePublisherRequestV1(...$args);',
            'new DeclarePublisherRequestV1(1, /* ... */);',
            'new DeclarePublisherRequestV1(' . "\n    // ...\n" . ');',
            "new DeclarePublisherRequestV1(stream: 's', publisherId: 1, publisherReference: 'r');",
        ]);
    }

    public function testFailsOnPrivateConstructor(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\RabbitStream\Client\Connection;',
                "\$connection = new Connection('localhost', 5552);",
            ],
            'guide/example.md:3: constructor of CrazyGoat\RabbitStream\Client\Connection is not public'
        );
    }

    public function testChecksConstructorArgumentsOfAllowListedBareName(): void
    {
        $this->assertPhpFenceFails(
            ['new WriteBuffer(nope: 1);', 'new DeclarePublisherRequestV1(1);'],
            'guide/example.md:2: unknown named argument nope for CrazyGoat\RabbitStream\Buffer\WriteBuffer',
            'guide/example.md:3: missing required argument'
        );
    }

    public function testSourceNamespaceComesFromComposerJson(): void
    {
        $composer = $this->makeComposer(
            '{"autoload": {"psr-4": {"Other\\\\": "src/"}}, "autoload-dev": {"psr-4": {"Foo\\\\": "tests/"}}}'
        );
        $docs = $this->makeDocs(['guide/example.md' => "See `\\Other\\Client` and `\\Other\\Missing\\Ghost`.\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('unknown class Other\Missing\Ghost', $stderr);
        $this->assertStringNotContainsString('unknown class Other\Client', $stderr);
    }

    public function testFailsWhenComposerJsonHasNoAutoloadEntryForSrc(): void
    {
        $composer = $this->makeComposer('{"autoload-dev": {"psr-4": {"Foo\\\\": "tests/"}}}');
        $docs = $this->makeDocs(['guide/example.md' => "# Example\n"]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('has no autoload PSR-4 prefix for src/: ' . $composer, $stderr);
    }

    public function testReadsEveryAutoloadDevPrefix(): void
    {
        $composer = $this->makeComposer(
            '{"autoload": {"psr-4": {"CrazyGoat\\\\RabbitStream\\\\": "src/"}},'
            . ' "autoload-dev": {"psr-4": {"Foo\\\\": "a/", "CrazyGoat\\\\RabbitStream\\\\Bench\\\\": "b/"}}}'
        );
        $docs = $this->makeDocs([
            'guide/example.md' => "```php\nuse CrazyGoat\\RabbitStream\\Bench\\Run\\SomeBench;\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($docs, $composer);

        $this->assertSame(0, $exit, $stderr);
    }

    public function testFailsWhenDocsPageCannotBeRead(): void
    {
        $docs = $this->makeDocs(['secret.md' => "# Secret\n"]);
        $path = $docs . '/secret.md';
        $this->makeUnreadable($path);

        [$exit, $stdout, $stderr] = $this->runGate($docs);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Cannot read docs page: ' . $path, $stderr);
        $this->assertStringNotContainsString('Warning', $stderr);
        $this->assertSame('', $stdout);
    }

    public function testFailsWhenSourceFileCannotBeRead(): void
    {
        $project = $this->makeDocs(['src/Unreadable.php' => "<?php\n", 'docs/example.md' => "# Example\n"]);
        $path = $project . '/src/Unreadable.php';
        $this->makeUnreadable($path);

        [$exit, , $stderr] = $this->runGate($project . '/docs', $this->composerFile(), $project);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Cannot read source file: ' . $path, $stderr);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function correctFences(): iterable
    {
        $connection = 'use CrazyGoat\\RabbitStream\\Client\\Connection;';
        yield 'declared Message' => [[
            'class Message { public function __construct(public string $text) {} }',
            "new Message(text: 'a');",
        ]];
        yield 'declared Producer' => [[
            'class Producer { public function __construct(private int $batch = 1) {} }',
            'new Producer(batch: 2);',
        ]];
        yield 'bare names in a foreign namespace' => [[
            'namespace App;',
            'new Producer(batch: 2);',
            "\$m = new Message('a'); \$m->render();",
        ]];
        yield 'destructuring after else' => [[
            'use CrazyGoat\\RabbitStream\\Buffer\\WriteBuffer;',
            '$a = new WriteBuffer(); if ($x) foo(); else [$a] = make(); $a->zz();',
        ]];
        yield 'chained destructuring' => [[
            'use CrazyGoat\\RabbitStream\\Buffer\\WriteBuffer;',
            '$a = new WriteBuffer(); $r = [$a] = make(); $a->zz();',
        ]];
        yield 'name bound in another function' => [[
            $connection,
            'function a() { $c = Connection::create(); $c->close(); }',
            'function b($items) { $c->whatever(); }',
        ]];
        yield 'name bound outside the function' => [[
            $connection,
            '$c = Connection::create();',
            'function b() { $c->whatever(); }',
            'class X { public function y(): void { $c->whatever(); } }',
            '$f = function () { $c->whatever(); };',
        ]];
        yield 'name bound in a closure' => [[
            $connection,
            '$f = function () { $c = Connection::create(); };',
            '$g = fn (Connection $d) => $d->close();',
            '$c->whatever(); $d->whatever();',
        ]];
    }

    /**
     * @param list<string> $code
     */
    #[DataProvider('correctFences')]
    public function testPassesCorrectFence(array $code): void
    {
        $this->assertPhpFencePasses($code);
    }

    public function testFailsWithExitTwoWhenSubdirectoryCannotBeRead(): void
    {
        $docs = $this->makeDocs(['sub/example.md' => "# Example\n"]);
        $path = $docs . '/sub';
        chmod($path, 0);

        try {
            if (is_readable($path)) {
                $this->markTestSkipped('File permissions are not enforced (running as root?)');
            }

            [$exit, , $stderr] = $this->runGate($docs);

            $this->assertSame(2, $exit, $stderr);
            $this->assertStringContainsString('Cannot read directory', $stderr);
        } finally {
            chmod($path, 0700);
        }
    }

    public function testSharesVariablesWithClosureUseAndArrowFunction(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\\RabbitStream\\Client\\Connection;',
                '$c = Connection::create();',
                '$f = function () use ($c) { $c->first(); };',
                '$g = fn () => $c->second();',
            ],
            'Connection::first()',
            'Connection::second()'
        );
    }

    public function testIndexBeforeAssignmentIsNotDestructuring(): void
    {
        $this->assertPhpFenceFails(
            [
                'use CrazyGoat\\RabbitStream\\Client\\Connection;',
                '$c = Connection::create();',
                '$map[$c->close()] = 1;',
                '$c->nope();',
            ],
            'guide/example.md:5: unknown method'
        );
    }

    public function testClassWithMagicCallAcceptsEveryMethod(): void
    {
        require_once dirname(__DIR__, 2) . '/bin/lib/DocsFenceChecker.php';
        $magic = new class {
            /** @param array<mixed> $arguments */
            public function __call(string $name, array $arguments): mixed
            {
                return $this->hidden();
            }

            private function hidden(): int
            {
                return 1;
            }
        };

        $checker = new DocsFenceChecker(
            '$m = new Magic(); $m->anything(); $m->hidden(); Magic::nope();',
            1,
            'page.md',
            ['magic' => $magic::class],
            [],
            [$magic::class],
            'CrazyGoat\\RabbitStream'
        );

        $errors = $checker->check();

        $this->assertCount(1, $errors, implode("\n", $errors));
        $this->assertStringContainsString('::nope()', $errors[0]);
    }

    private function composerFile(): string
    {
        return dirname(__DIR__, 2) . '/composer.json';
    }

    /** @param list<string> $code */
    private function assertPhpFenceFails(array $code, string ...$messages): void
    {
        [$exit, , $stderr] = $this->runGate($this->makeFence($code));

        $this->assertSame(1, $exit, $stderr);
        foreach ($messages as $message) {
            $this->assertStringContainsString($message, $stderr);
        }
    }

    /** @param list<string> $code */
    private function assertPhpFencePasses(array $code): void
    {
        [$exit, , $stderr] = $this->runGate($this->makeFence($code));

        $this->assertSame(0, $exit, $stderr);
    }

    /** @param list<string> $code */
    private function makeFence(array $code): string
    {
        return $this->makeDocs(['guide/example.md' => "```php\n" . implode("\n", $code) . "\n```\n"]);
    }

    private function makeUnreadable(string $path): void
    {
        chmod($path, 0);
        if (is_readable($path)) {
            $this->markTestSkipped('File permissions are not enforced (running as root?)');
        }
    }

    /** @return array{int, string, string} */
    private function runGate(string $docs, ?string $composer = null, ?string $project = null): array
    {
        $script = dirname(__DIR__, 2) . '/bin/check-docs-symbols.php';
        $command = [PHP_BINARY, $script, $docs];
        if ($composer !== null) {
            $command[] = $composer;
        }
        if ($project !== null) {
            $command[] = $project;
        }
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->fail('Could not start bin/check-docs-symbols.php');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function makeComposer(string $contents): string
    {
        return $this->makeDocs(['composer.json' => $contents]) . '/composer.json';
    }

    /**
     * @param array<string, string> $files
     */
    private function makeDocs(array $files): string
    {
        $dir = sys_get_temp_dir() . '/rabbit-stream-docs-symbols-' . bin2hex(random_bytes(8));
        foreach ($files as $path => $contents) {
            $fullPath = $dir . '/' . $path;
            if (!is_dir(dirname($fullPath))) {
                mkdir(dirname($fullPath), 0777, true);
            }
            file_put_contents($fullPath, $contents);
        }

        $realPath = realpath($dir);
        if ($realPath === false) {
            $this->fail('Could not create temporary docs');
        }
        $this->tempDirs[] = $realPath;

        return $realPath;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }
}
