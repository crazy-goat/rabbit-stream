<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Util;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class CheckDocsExamplesTest extends TestCase
{
    private const MARKER = "<!-- docs-lint: example examples/demo.php -->\n";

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

    public function testAcceptsMatchingFenceAndIgnoresUnmarkedFences(): void
    {
        $project = $this->makeProject([
            'examples/demo.php' => "<?php\n\necho 1;\n",
            'docs/en/demo.md' => "# Demo\n\n" . self::MARKER . "```php\n<?php\n\necho 1;\n```\n\n"
                . "```php\necho 'not a copy';\n```\n",
        ]);

        [$exit, $stdout, $stderr] = $this->runGate($project);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('All 1 example fence(s)', $stdout);
    }

    public function testReportsTheFirstLineThatDiffers(): void
    {
        $project = $this->makeProject([
            'examples/demo.php' => "<?php\n\necho 1;\n",
            'docs/en/demo.md' => "# Demo\n\n" . self::MARKER . "```php\n<?php\n\necho 2;\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($project);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('docs/en/demo.md:7: differs from examples/demo.php:3', $stderr);
    }

    public function testReportsLineMissingFromTheEndOfTheFence(): void
    {
        $project = $this->makeProject([
            'examples/demo.php' => "<?php\n\necho 1;\necho 2;\n",
            'docs/en/demo.md' => self::MARKER . "```php\n<?php\n\necho 1;\n```\n",
        ]);

        [$exit, , $stderr] = $this->runGate($project);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('differs from examples/demo.php:4', $stderr);
    }

    public function testFixCopiesTheFileAndKeepsTheRestOfThePage(): void
    {
        $project = $this->makeProject([
            'examples/demo.php' => "<?php\n\necho 1;\necho 2;\n",
            'docs/en/demo.md' => "# Demo\n\n" . self::MARKER . "```php\n<?php\n\necho 3;\n```\n\n"
                . "After.\n\n```php\necho 'not a copy';\n```\n",
        ]);

        [$exit, $stdout, $stderr] = $this->runGate($project, '--fix');

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('1 of 1 example fence(s)', $stdout);
        $this->assertSame(
            "# Demo\n\n" . self::MARKER . "```php\n<?php\n\necho 1;\necho 2;\n```\n\n"
                . "After.\n\n```php\necho 'not a copy';\n```\n",
            file_get_contents($project . '/docs/en/demo.md')
        );
        $this->assertSame(0, $this->runGate($project)[0]);
    }

    public function testReportsBrokenMarkers(): void
    {
        $project = $this->makeProject([
            'examples/demo.php' => "<?php\n",
            'docs/en/missing.md' => "<!-- docs-lint: example examples/gone.php -->\n```php\n<?php\n```\n",
            'docs/en/no-fence.md' => self::MARKER . "\n```php\n<?php\n```\n",
            'docs/en/open.md' => self::MARKER . "```php\n<?php\n",
        ]);

        [$exit, , $stderr] = $this->runGate($project);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('missing.md:1: examples/gone.php is missing or empty', $stderr);
        $this->assertStringContainsString('no-fence.md:1: no php fence on the line after the marker', $stderr);
        $this->assertStringContainsString('open.md:1: the php fence is not closed', $stderr);
    }

    public function testMissingDocsRootIsAUsageError(): void
    {
        [$exit, , $stderr] = $this->runGate($this->makeProject(['examples/demo.php' => "<?php\n"]));

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Usage:', $stderr);
    }

    /** @return array{int, string, string} */
    private function runGate(string $project, string ...$arguments): array
    {
        $script = dirname(__DIR__, 2) . '/bin/check-docs-examples.php';
        $process = proc_open(
            [PHP_BINARY, $script, ...array_values($arguments)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $project
        );
        if (!is_resource($process)) {
            $this->fail('Could not start bin/check-docs-examples.php');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /**
     * @param array<string, string> $files
     */
    private function makeProject(array $files): string
    {
        $dir = sys_get_temp_dir() . '/rabbit-stream-docs-examples-' . bin2hex(random_bytes(8));
        foreach ($files as $path => $contents) {
            $fullPath = $dir . '/' . $path;
            if (!is_dir(dirname($fullPath))) {
                mkdir(dirname($fullPath), 0777, true);
            }
            file_put_contents($fullPath, $contents);
        }

        $realPath = realpath($dir);
        if ($realPath === false) {
            $this->fail('Could not create temporary project');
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
