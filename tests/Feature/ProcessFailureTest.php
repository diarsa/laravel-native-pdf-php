<?php

namespace NativePdf\Tests\Feature;

use NativePdf\Exceptions\LimitExceededException;
use NativePdf\Exceptions\RenderException;
use NativePdf\Facades\Pdf;
use NativePdf\Tests\TestCase;

/**
 * How abnormal renderer exits reach the application. Uses stand-in binaries
 * that die exactly like native-pdf does (an allocation failure under
 * RLIMIT_AS aborts with SIGABRT; the OOM killer sends SIGKILL).
 */
class ProcessFailureTest extends TestCase
{
    public function test_allocation_failure_becomes_actionable_limit_exception(): void
    {
        $this->useFakeBinary('echo "memory allocation of 396361728 bytes failed" >&2; kill -ABRT $$');

        try {
            Pdf::loadHtml('<p>x</p>')->output();
            $this->fail('expected LimitExceededException');
        } catch (LimitExceededException $e) {
            $this->assertSame(134, $e->exitCode, '128 + SIGABRT');
            $this->assertSame('memory_limit', $e->errorCode);
            $this->assertStringContainsString('max_memory_mb', $e->getMessage());
        }
    }

    public function test_sigkill_is_reported_with_its_signal_and_a_hint(): void
    {
        $this->useFakeBinary('kill -KILL $$');

        try {
            Pdf::loadHtml('<p>x</p>')->output();
            $this->fail('expected RenderException');
        } catch (RenderException $e) {
            $this->assertNotInstanceOf(LimitExceededException::class, $e);
            $this->assertSame(137, $e->exitCode);
            $this->assertStringContainsString('OOM killer', $e->getMessage());
        }
        $this->assertSame([], glob($this->work.'/tmp/*.pdf') ?: [], 'no partial output left behind');
    }

    private function useFakeBinary(string $body): void
    {
        $path = $this->work.'/fake-native-pdf';
        file_put_contents($path, "#!/bin/sh\ncat > /dev/null\n{$body}\n");
        chmod($path, 0755);
        config()->set('native-pdf.binary', $path);
        $this->refreshManager();
    }
}
