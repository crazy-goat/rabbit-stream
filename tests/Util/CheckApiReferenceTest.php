<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Util;

use PHPUnit\Framework\TestCase;

class CheckApiReferenceTest extends TestCase
{
    private string $docs;

    protected function setUp(): void
    {
        $this->docs = sys_get_temp_dir() . '/rabbit-stream-api-reference-' . bin2hex(random_bytes(8));
        mkdir($this->docs);
        foreach (glob(dirname(__DIR__, 2) . '/docs/en/api-reference/*.md') ?: [] as $page) {
            copy($page, $this->docs . '/' . basename($page));
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->docs . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->docs);
    }

    public function testCurrentPagesPass(): void
    {
        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(0, $exit, $stderr);
    }

    public function testFailsOnDocumentedMethodThatDoesNotExist(): void
    {
        $this->append('connection.md', "\n## Methods\n\n### doesNotExist()\n");

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression(
            '/connection\.md:\d+: documented method '
            . 'CrazyGoat\\\\RabbitStream\\\\Client\\\\Connection::doesNotExist\(\)/',
            $stderr
        );
    }

    public function testFailsOnDocumentedSignatureWithWrongParameterOrder(): void
    {
        $page = (string) file_get_contents($this->docs . '/consumer.md');
        $swapped = str_replace(
            "        int \$initialCredit = 10,\n        int \$maxBufferSize = 1000,\n",
            "        int \$maxBufferSize = 1000,\n        int \$initialCredit = 10,\n",
            $page,
            $count
        );
        $this->assertSame(1, $count);
        file_put_contents($this->docs . '/consumer.md', $swapped);

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'Consumer::__construct() has parameters in the wrong order: $maxBufferSize',
            $stderr
        );
    }

    public function testFailsOnDocumentedSignatureWithMissingParameter(): void
    {
        $page = (string) file_get_contents($this->docs . '/consumer.md');
        $without = str_replace(
            "        ?callable \$postFilter = null,\n",
            '',
            $page,
            $count
        );
        $this->assertSame(1, $count);
        file_put_contents($this->docs . '/consumer.md', $without);

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(
            'Consumer::__construct() is missing parameter $postFilter',
            $stderr
        );
    }

    public function testFailsOnDocumentedSignatureThatRepeatsAParameter(): void
    {
        $page = (string) file_get_contents($this->docs . '/consumer.md');
        $repeated = str_replace(
            "        ?callable \$postFilter = null,\n",
            "        ?callable \$postFilter = null,\n        ?callable \$postFilter = null,\n",
            $page,
            $count
        );
        $this->assertSame(1, $count);
        file_put_contents($this->docs . '/consumer.md', $repeated);

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Consumer::__construct() repeats a parameter', $stderr);
        $this->assertStringNotContainsString('Warning', $stderr);
    }

    public function testFailsOnMissingMethodUnderAnotherClassSectionAndInOverview(): void
    {
        $this->append('producer.md', "\n## ConfirmationStatus Class\n\n#### send()\n");
        $this->append('consumer.md', "\n## Overview\n");
        $page = (string) file_get_contents($this->docs . '/super-stream-producer.md');
        file_put_contents(
            $this->docs . '/super-stream-producer.md',
            str_replace('public function close(): void;', 'public function vanish(): void;', $page)
        );

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ConfirmationStatus::send()', $stderr);
        $this->assertStringContainsString('SuperStreamProducer::vanish()', $stderr);
    }

    public function testFailsOnUnmappedPage(): void
    {
        file_put_contents($this->docs . '/brand-new.md', "# New\n");

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('brand-new.md: page is not mapped to a class', $stderr);
    }

    public function testFailsWhenPageCannotBeRead(): void
    {
        $path = $this->docs . '/connection.md';
        chmod($path, 0);
        if (is_readable($path)) {
            $this->markTestSkipped('File permissions are not enforced (running as root?)');
        }

        [$exit, , $stderr] = $this->runGate();

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Cannot read API reference page: ' . $path, $stderr);
        $this->assertStringNotContainsString('Warning', $stderr);
    }

    public function testFailsWhenSubdirectoryCannotBeRead(): void
    {
        $path = $this->docs . '/sub';
        mkdir($path, 0);

        try {
            if (is_readable($path)) {
                $this->markTestSkipped('File permissions are not enforced (running as root?)');
            }

            [$exit, , $stderr] = $this->runGate();

            $this->assertSame(2, $exit, $stderr);
            $this->assertStringContainsString('Cannot read API reference directory', $stderr);
        } finally {
            rmdir($path);
        }
    }

    private function append(string $page, string $text): void
    {
        file_put_contents($this->docs . '/' . $page, $text, FILE_APPEND);
    }

    /** @return array{int, string, string} */
    private function runGate(): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/check-api-reference.php', $this->docs],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->fail('Could not start bin/check-api-reference.php');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
