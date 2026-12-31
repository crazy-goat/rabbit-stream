<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Support;

/**
 * Runs a probe script in its own process with a raised open file limit, so that the limit and
 * the held descriptors do not leak into the rest of the test run.
 */
trait RunsHighDescriptorProbe
{
    /**
     * @param list<string> $arguments
     * @return array{string, string} stdout and stderr of a probe that exited with 0
     */
    private function runHighDescriptorProbe(string $probe, array $arguments = []): array
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open() is required to run the high-descriptor probe.');
        }

        // ulimit runs in the shell, so the child inherits the raised soft limit.
        // The shell exits 77 when the limit cannot be raised, and the probe exits 78
        // when it cannot open 1100 descriptors.
        $command = [
            '/bin/sh',
            '-c',
            'ulimit -n 4096 || exit 77; exec "$0" "$@"',
            PHP_BINARY,
            $probe,
            ...$arguments,
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            self::fail('proc_open() failed to start the probe.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode === 77) {
            self::markTestSkipped('The open file limit cannot be raised to 4096 on this system.');
        }
        if ($exitCode === 78) {
            self::markTestSkipped('The probe cannot open 1100 descriptors on this system.');
        }
        self::assertSame(0, $exitCode, "The probe failed. stdout: $stdout stderr: $stderr");

        return [$stdout, $stderr];
    }
}
