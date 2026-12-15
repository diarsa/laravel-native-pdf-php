<?php

namespace NativePdf\Engine;

use Closure;
use Generator;
use NativePdf\Binary\BinaryManager;
use NativePdf\Contracts\Renderer;
use NativePdf\Exceptions\LimitExceededException;
use NativePdf\Exceptions\RenderException;
use NativePdf\Process\ConcurrencyLimiter;
use NativePdf\Process\ProcessResult;
use NativePdf\Process\ProcessRunner;
use NativePdf\RenderResult;
use NativePdf\Support\Config;
use Psr\Log\LoggerInterface;

/**
 * Drives the native CLI: builds argv, streams input, enforces limits and maps
 * the JSON report / error back into PHP objects.
 */
final class NativeBinaryRenderer implements Renderer
{
    public function __construct(
        private readonly BinaryManager $binary,
        private readonly ProcessRunner $runner,
        private readonly ConcurrencyLimiter $limiter,
        private readonly Config $config,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function renderHtml(HtmlJob $job, string $outputPath, ?Closure $cancelled = null): RenderResult
    {
        $argv = [$this->binary->path(), 'html', '--input', '-'];
        $argv = [...$argv, ...$this->commonArgs($job->page, $outputPath, $this->config->int('limits.max_html_bytes', 20 << 20))];
        if ($job->basePath !== null) {
            $argv[] = '--base-dir';
            $argv[] = $job->basePath;
        }
        foreach ($this->config->list('assets.allowed_paths') as $dir) {
            if (is_dir($dir)) {
                $argv[] = '--allow-dir';
                $argv[] = $dir;
            }
        }
        foreach ($job->fonts as $font) {
            $argv[] = '--font';
            $argv[] = $font;
        }
        foreach ($job->stylesheets as $css) {
            $argv[] = '--css';
            $argv[] = $css;
        }
        if ($this->config->bool('fonts.system_fonts')) {
            $argv[] = '--system-fonts';
        }
        foreach ($this->config->list('assets.local_url_prefixes') as $prefix) {
            if (preg_match('#^https?://#i', $prefix) === 1) {
                $argv[] = '--local-url-prefix';
                $argv[] = rtrim($prefix, '/');
            }
        }
        foreach (['--max-image-bytes' => 'limits.max_image_bytes', '--max-image-pixels' => 'limits.max_image_pixels'] as $flag => $key) {
            if (($v = $this->config->nullableInt($key)) !== null && $v > 0) {
                $argv[] = $flag;
                $argv[] = (string) $v;
            }
        }

        return $this->execute('html', $argv, $this->chunk($job->html), $outputPath, $cancelled);
    }

    public function renderTable(TableJob $job, string $outputPath, ?Closure $cancelled = null): RenderResult
    {
        $argv = [$this->binary->path(), 'table'];
        $argv = [...$argv, ...$this->commonArgs($job->page, $outputPath, $this->config->int('limits.max_table_input_bytes', 4 << 30))];
        foreach ($job->fonts as $font) {
            $argv[] = '--font';
            $argv[] = $font;
        }
        if ($job->boldFont !== null) {
            $argv[] = '--bold-font';
            $argv[] = $job->boldFont;
        }

        return $this->execute('table', $argv, $this->tableStream($job), $outputPath, $cancelled);
    }

    /** @return list<string> */
    private function commonArgs(PageOptions $page, string $outputPath, int $maxInput): array
    {
        $args = [
            '--output', $outputPath,
            '--paper', $page->paper,
            '--margin', $page->marginMm,
            '--max-input-bytes', (string) $maxInput,
            '--timeout-seconds', (string) max(1, $this->config->int('timeout', 120)),
        ];
        if ($page->landscape) {
            $args[] = '--landscape';
        }
        foreach (['title' => $page->title, 'author' => $page->author] as $flag => $value) {
            if ($value !== null && $value !== '') {
                $args[] = "--{$flag}";
                $args[] = $value;
            }
        }
        $limits = [
            '--max-pages' => $this->config->nullableInt('limits.max_pages'),
            '--max-output-bytes' => $this->config->nullableInt('limits.max_output_bytes'),
            '--max-memory-mb' => $this->config->nullableInt('max_memory_mb'),
            '--max-cpu-seconds' => $this->config->nullableInt('max_cpu_seconds'),
        ];
        foreach ($limits as $flag => $value) {
            if ($value !== null && $value > 0) {
                $args[] = $flag;
                $args[] = (string) $value;
            }
        }

        return $args;
    }

    /**
     * @param  list<string>  $argv
     * @param  iterable<string>  $input
     */
    private function execute(string $mode, array $argv, iterable $input, string $outputPath, ?Closure $cancelled): RenderResult
    {
        $timeout = (float) max(1, $this->config->int('timeout', 120)) + 5.0; // native side times out first
        $env = [];
        $threads = $this->config->nullableInt('threads');
        if ($threads !== null && $threads > 0) {
            $env['RAYON_NUM_THREADS'] = (string) $threads;
        }

        $result = $this->limiter->run(fn () => $this->runner->run($argv, $input, $timeout, $env, $cancelled));

        if (! $result->successful()) {
            if (is_file($outputPath)) {
                @unlink($outputPath);
            }
            throw $this->failure($result);
        }
        $report = $this->lastJsonLine($result->stdout);
        if ($report === null || ($report['ok'] ?? false) !== true || ! is_file($outputPath)) {
            throw new RenderException('native-pdf exited successfully but produced no report or file. stdout: '.substr($result->stdout, 0, 500));
        }
        $rendered = RenderResult::fromReport($outputPath, $report);
        $this->log($mode, $rendered);

        return $rendered;
    }

    private function failure(ProcessResult $result): RenderException
    {
        $error = $this->lastJsonLine($result->stderr);
        if ($error !== null && isset($error['code'], $error['message'])) {
            return RenderException::fromNative((string) $error['code'], (string) $error['message'], $result->exitCode, $result->stderr);
        }
        if (str_contains($result->stderr, 'memory allocation of')) {
            return new LimitExceededException(
                'native-pdf ran out of memory (native-pdf.max_memory_mb = '.($this->config->nullableInt('max_memory_mb') ?? 'unlimited').' MB). '
                .'Raise max_memory_mb, split the document, or use Pdf::table() for large tables.',
                'memory_limit',
                $result->exitCode,
                $result->stderr,
            );
        }
        $hint = match (true) {
            $result->exitCode === 137 => ' The process was killed (SIGKILL), usually by the OOM killer or a container memory limit.',
            $result->exitCode === 152 || $result->exitCode === 24 => ' CPU time limit reached (native-pdf.max_cpu_seconds).',
            default => '',
        };

        return new RenderException(
            "native-pdf failed with exit code {$result->exitCode}.{$hint} stderr: ".substr(trim($result->stderr), 0, 1000),
            'process_failed',
            $result->exitCode,
            $result->stderr,
        );
    }

    /** @return array<string, mixed>|null */
    private function lastJsonLine(string $text): ?array
    {
        $lines = preg_split('/\R/', trim($text)) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $decoded = json_decode($lines[$i], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Yield the HTML in 64 KiB slices: the child starts parsing while we write
     * and no second full copy of the string is made.
     *
     * @return Generator<int, string>
     */
    private function chunk(string $html): Generator
    {
        $length = strlen($html);
        for ($offset = 0; $offset < $length; $offset += 65536) {
            yield substr($html, $offset, 65536);
        }
    }

    /**
     * Spec line, then rows batched into ~64 KiB writes.
     *
     * @return Generator<int, string>
     */
    private function tableStream(TableJob $job): Generator
    {
        yield json_encode($job->spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $buffer = '';
        foreach ($job->lines as $line) {
            $buffer .= $line;
            if (strlen($buffer) >= 65536) {
                yield $buffer;
                $buffer = '';
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    private function log(string $mode, RenderResult $r): void
    {
        $this->logger?->debug('native-pdf render', [
            'mode' => $mode,
            'pages' => $r->pages,
            'bytes' => $r->bytes,
            'rows' => $r->rows,
            'elapsed_ms' => $r->elapsedMs,
            'native_peak_rss_mb' => round($r->nativePeakRssBytes / 1048576, 1),
            'php_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
        foreach ($r->warnings as $w) {
            // The RLIMIT notice repeats on every macOS render; keep it out of warning logs.
            str_starts_with($w, '--max-memory-mb')
                ? $this->logger?->debug("native-pdf: {$w}")
                : $this->logger?->warning("native-pdf: {$w}");
        }
    }
}
