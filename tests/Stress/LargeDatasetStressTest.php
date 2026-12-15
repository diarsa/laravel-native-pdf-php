<?php

namespace NativePdf\Tests\Stress;

use NativePdf\Facades\Pdf;
use NativePdf\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Heavy tests: run with `vendor/bin/phpunit --group stress`.
 * Excluded from the default suite (several seconds and ~10k-page PDFs).
 */
#[Group('stress')]
class LargeDatasetStressTest extends TestCase
{
    /**
     * 200,000 rows / ~5,000 pages from a generator: PHP memory must stay flat
     * (rows are streamed, never collected) and every row must be in the PDF.
     */
    public function test_200k_rows_stream_with_flat_php_memory_and_no_lost_rows(): void
    {
        $this->requireBinary();
        $rows = 200_000;
        $generator = function () use ($rows) {
            for ($i = 1; $i <= $rows; $i++) {
                yield [sprintf('INV-%07d', $i), "Customer {$i} Ünïcødé", number_format($i * 1.37, 2), $i % 3 ? 'paid' : 'open'];
            }
        };

        gc_collect_cycles();
        $before = memory_get_usage();
        $peakBefore = memory_get_peak_usage();

        $result = Pdf::table()
            ->columns(['Invoice', ['label' => 'Customer', 'width' => 2], ['label' => 'Amount', 'align' => 'right'], 'Status'])
            ->rows($generator())
            ->footer(right: 'Page {page}')
            ->save($this->work.'/big.pdf');

        $phpGrowth = memory_get_peak_usage() - max($before, $peakBefore);
        $this->assertSame($rows, $result->rows);
        $this->assertGreaterThan(4_000, $result->pages);
        $this->assertLessThan(16 * 1024 * 1024, $phpGrowth, 'PHP peak memory grew by '.round($phpGrowth / 1048576, 1).' MB while streaming');
        $this->assertLessThan(256 * 1024 * 1024, $result->nativePeakRssBytes, 'native renderer RSS');

        $this->assertAllRowsPresent($this->work.'/big.pdf', $rows);
    }

    /**
     * Parallel workers (FPM/Octane/queue) against a host-wide limit of 2:
     * every render succeeds and no more than 2 native processes run at once.
     */
    #[RequiresPhpExtension('pcntl')]
    public function test_parallel_renders_respect_concurrency_limit(): void
    {
        $this->requireBinary();
        config()->set('native-pdf.concurrency.max_processes', 2);
        config()->set('native-pdf.concurrency.wait_timeout', 120);
        $this->refreshManager();

        $workers = 6;
        $pids = [];
        for ($w = 0; $w < $workers; $w++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $code = 1;
                try {
                    $result = Pdf::table()->columns(['n', 'text'])
                        ->rows((function () use ($w) {
                            for ($i = 0; $i < 20_000; $i++) {
                                yield [$i, "worker {$w} row {$i}"];
                            }
                        })())
                        ->save($this->work."/w{$w}.pdf");
                    $code = $result->rows === 20_000 ? 0 : 2;
                } catch (\Throwable $e) {
                    file_put_contents($this->work."/w{$w}.err", $e->getMessage());
                }
                // Skip PHPUnit/Testbench shutdown handlers in the child.
                posix_kill(posix_getpid(), $code === 0 ? SIGTERM : SIGKILL);
            }
            $pids[$w] = $pid;
        }

        $maxSeen = 0;
        $running = $pids;
        while ($running) {
            $maxSeen = max($maxSeen, $this->countNativeChildren());
            foreach ($running as $w => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                    $this->assertTrue(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGTERM,
                        "worker {$w} failed: ".(@file_get_contents($this->work."/w{$w}.err") ?: 'wrong row count'));
                    unset($running[$w]);
                }
            }
            usleep(20_000);
        }

        for ($w = 0; $w < $workers; $w++) {
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($this->work."/w{$w}.pdf", length: 5));
        }
        $this->assertLessThanOrEqual(2, $maxSeen, 'more native processes ran at once than concurrency.max_processes');
        $this->assertGreaterThanOrEqual(1, $maxSeen);
    }

    private function countNativeChildren(): int
    {
        $out = (string) shell_exec('ps -A -o command= 2>/dev/null');
        $binary = static::binary();

        return substr_count($out, $binary.' table');
    }

    /** Text-extract with pdftotext (poppler) when available; otherwise rely on the renderer's row count. */
    private function assertAllRowsPresent(string $pdf, int $rows): void
    {
        $pdftotext = trim((string) shell_exec('command -v pdftotext'));
        if ($pdftotext === '') {
            $this->addToAssertionCount(1);
            fwrite(STDERR, "\n[stress] pdftotext not found: row completeness verified via renderer row count only\n");

            return;
        }
        $txt = $this->work.'/big.txt';
        exec(escapeshellarg($pdftotext).' -enc UTF-8 '.escapeshellarg($pdf).' '.escapeshellarg($txt), result_code: $code);
        $this->assertSame(0, $code);
        preg_match_all('/INV-(\d{7})/', (string) file_get_contents($txt), $m);
        $ids = array_map('intval', $m[1]);
        $this->assertCount($rows, $ids, 'row ids extracted');
        $this->assertCount($rows, array_unique($ids), 'duplicated rows');
        $this->assertSame(range(1, $rows), $ids, 'rows missing or out of order');
    }
}
