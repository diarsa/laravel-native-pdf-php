<?php

namespace NativePdf\Tests\Feature;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use NativePdf\Facades\Pdf;
use NativePdf\PdfManager;
use NativePdf\Tests\TestCase;

/**
 * Octane and queue workers reuse one PHP process for many renders. These
 * tests simulate that: repeated renders through the same container must not
 * leak memory, temp files, slots or state between "requests".
 */
class LongRunningWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireBinary();
    }

    public function test_repeated_renders_do_not_leak_memory_files_or_state(): void
    {
        $manager = $this->app->make(PdfManager::class);
        $memory = [];
        for ($i = 0; $i < 60; $i++) {
            $pdf = $i % 2
                ? Pdf::loadHtml("<p>request {$i}</p>")->setPaper('letter', 'landscape')
                : Pdf::table()->columns(['A'])->rows([[(string) $i]]);
            $bytes = $pdf->output();
            $this->assertStringStartsWith('%PDF-', $bytes);
            $this->assertSame($manager, $this->app->make(PdfManager::class));
            gc_collect_cycles();
            $memory[] = memory_get_usage();
        }
        // Builders carry per-request options; the shared manager stays clean.
        $fresh = Pdf::loadHtml('<p>x</p>');
        $this->assertSame('a4', (fn () => $this->paper)->call($fresh));
        $this->assertFalse((fn () => $this->landscape)->call($fresh));

        $this->assertLessThan(1024 * 1024, $memory[59] - $memory[10], 'memory growth across 50 renders');
        $this->assertSame([], glob($this->work.'/tmp/npdf-*') ?: [], 'no temp files left behind');
    }

    public function test_queued_job_renders_through_the_queue(): void
    {
        config()->set('queue.default', 'sync');
        $target = $this->work.'/queued.pdf';
        $job = new RenderReportJob($target);
        // The job must survive serialization like it would on Redis.
        $job = unserialize(serialize($job));
        dispatch($job);
        $this->assertFileExists($target);
    }
}

class RenderReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $target) {}

    public function handle(): void
    {
        Pdf::table()
            ->columns(['N'])
            ->rows((function () {
                foreach (range(1, 1000) as $i) {
                    yield [$i];
                }
            })())
            ->save($this->target);
    }
}
