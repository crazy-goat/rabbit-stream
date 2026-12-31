<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Repro;

use CrazyGoat\RabbitStream\Internal\StreamTransport;
use CrazyGoat\RabbitStream\Tests\Support\PollingScenario;
use CrazyGoat\RabbitStream\Tests\Support\RunsHighDescriptorProbe;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for GitHub #938: a socket whose descriptor number is at or above
 * FD_SETSIZE cannot be waited on by select(2). A socket is then polled (#1061); where a
 * select still fails with that warning, the message names the descriptor limit.
 */
final class Issue938Test extends TestCase
{
    use RunsHighDescriptorProbe;

    /** Warning text that PHP 8.5 emits for a stream_select() on a descriptor at or above FD_SETSIZE. */
    private const FD_SETSIZE_WARNING = "stream_select(): You MUST recompile PHP with a larger value of FD_SETSIZE.\n"
        . "It is set to 1024, but you have descriptors numbered at least as high as 1104.\n"
        . " --enable-fd-setsize=2048 is recommended, but you may want to set it\n"
        . "to equal the maximum number of open files supported by your system,\n"
        . "in order to avoid seeing this error again at a later date.";

    private const SUMMARY = 'stream_select failed while writing';

    public function testFailureMessageNamesDescriptorLimitForFdSetsizeWarning(): void
    {
        $message = $this->buildFailureMessage(self::FD_SETSIZE_WARNING, self::SUMMARY);

        self::assertStringStartsWith(self::SUMMARY . ': the socket descriptor is at or above FD_SETSIZE', $message);
        self::assertStringContainsString('(select(2) limit, usually 1024)', $message);
        self::assertStringContainsString('lower the number of open descriptors in the process', $message);
        self::assertStringContainsString('PHP warning: stream_select(): You MUST recompile PHP', $message);
        self::assertStringNotContainsString("\n", $message);
    }

    public function testFailureMessageAppendsWarningTextForOtherFailures(): void
    {
        $warning = 'stream_select(): Unable to select [9]: Bad file descriptor (max_fd=7)';

        $message = $this->buildFailureMessage($warning, self::SUMMARY);

        self::assertSame(self::SUMMARY . '. PHP warning: ' . $warning, $message);
        self::assertStringNotContainsString('FD_SETSIZE', $message);
    }

    public function testFailureMessageIsSummaryOnlyWhenNoWarningWasRecorded(): void
    {
        self::assertSame(self::SUMMARY, $this->buildFailureMessage(null, self::SUMMARY));
    }

    public function testSocketAboveFdSetsizeIsPolledInsteadOfFailing(): void
    {
        // Since #1061 the socket is polled, so the probe reads and writes on it.
        [$stdout] = $this->runHighDescriptorProbe(__DIR__ . '/../Support/HighDescriptorProbe.php');

        self::assertSame(PollingScenario::EXPECTED, json_decode($stdout, true));
    }

    /**
     * Build the failure message through the private helper, with the given recorded warning.
     */
    private function buildFailureMessage(?string $recordedWarning, string $summary): string
    {
        return StreamTransport::selectFailureMessage($summary, $recordedWarning);
    }
}
