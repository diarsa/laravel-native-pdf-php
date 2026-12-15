<?php

namespace NativePdf\Commands;

use Illuminate\Console\Command;
use NativePdf\Binary\BinaryManager;
use NativePdf\PdfManager;
use NativePdf\Process\ProcessRunner;
use NativePdf\Support\Config;
use NativePdf\Support\FontManager;
use NativePdf\Support\TemporaryFiles;
use Throwable;

class DoctorCommand extends Command
{
    protected $signature = 'native-pdf:doctor {--skip-render : Do not run the smoke renders}';

    protected $description = 'Check that native-pdf is installed and configured correctly';

    private bool $failed = false;

    public function handle(BinaryManager $binaries, Config $config, TemporaryFiles $temp, FontManager $fonts, PdfManager $pdf): int
    {
        $this->check('PHP '.PHP_VERSION, true);
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $this->check('proc_open available', function_exists('proc_open') && ! in_array('proc_open', $disabled, true), 'enable proc_open (disable_functions)');

        $platform = $binaries->platform();
        $this->check("Platform {$platform->id()} supported", $platform->isSupported(), 'build the binary from native/ and set NATIVE_PDF_BINARY');

        $binary = null;
        try {
            $binary = $binaries->path();
            $this->check("Binary {$binary}", true);
        } catch (Throwable $e) {
            $this->check('Binary found', false, $e->getMessage());
        }

        if ($binary !== null) {
            $info = $this->versionInfo($binary, $temp);
            $version = is_array($info) ? (string) ($info['version'] ?? '?') : null;
            $this->check(
                'Binary runs (v'.($version ?? '?').')',
                $version !== null,
                'the binary could not be executed on this system'
            );
            if ($version !== null) {
                $this->check(
                    "Version matches package (v{$binaries->expectedVersion()})",
                    $version === $binaries->expectedVersion(),
                    'run php artisan native-pdf:install --force'
                );
            }
            try {
                $verified = $binaries->verify();
                $verified === null
                    ? $this->warnLine('Checksum: none pinned for this platform (development build)')
                    : $this->check('Checksum matches resources/binaries.json', $verified, 'reinstall with native-pdf:install --force');
            } catch (Throwable $e) {
                $this->check('Checksum', false, $e->getMessage());
            }
        }

        try {
            $temp->directory();
            $this->check("Temp directory {$config->string('temp_path')} writable", true);
        } catch (Throwable $e) {
            $this->check('Temp directory writable', false, $e->getMessage());
        }

        $lock = $config->string('concurrency.lock_path');
        $this->check("Lock directory {$lock}", (is_dir($lock) || @mkdir($lock, 0700, true)) && is_writable($lock), 'make it writable');
        $this->line("  Max concurrent renders: {$config->int('concurrency.max_processes')}, timeout: {$config->int('timeout')}s");

        foreach ($config->list('assets.allowed_paths') as $dir) {
            is_dir($dir) ? $this->check("Allowed asset path {$dir}", true) : $this->warnLine("Allowed asset path {$dir} does not exist (ignored)");
        }
        try {
            $this->check('Fonts: '.count($fonts->htmlFonts()).' custom file(s) + bundled Noto Sans', true);
        } catch (Throwable $e) {
            $this->check('Font directories', false, $e->getMessage());
        }

        $this->memoryReport($config);

        if (! $this->option('skip-render') && $binary !== null) {
            $this->smoke('HTML smoke render', fn () => $pdf->loadHtml('<h1>native-pdf</h1><p>Ünïcødé ✓</p>')->output());
            $this->smoke('Table smoke render', fn () => $pdf->table()->columns(['A', 'B'])->rows([[1, 'x'], [2, 'y']])->output());
        }

        $this->newLine();
        $this->failed
            ? $this->components->error('Some checks failed.')
            : $this->components->info('native-pdf is ready.');

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, mixed>|null */
    private function versionInfo(string $binary, TemporaryFiles $temp): ?array
    {
        try {
            $result = (new ProcessRunner($temp->directory()))->run([$binary, 'version'], null, 10.0);
            $decoded = json_decode(trim($result->stdout), true);

            return $result->successful() && is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function memoryReport(Config $config): void
    {
        $limit = $config->nullableInt('max_memory_mb');
        if (PHP_OS_FAMILY === 'Linux') {
            $this->line('  Native memory limit: '.($limit ? "{$limit} MB (RLIMIT_AS)" : 'none'));
            foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
                if (is_readable($file)) {
                    $v = trim((string) file_get_contents($file));
                    $this->line('  Container memory limit: '.(is_numeric($v) && (int) $v < PHP_INT_MAX / 2 ? round((int) $v / 1048576).' MB' : 'unlimited'));
                    break;
                }
            }
        } else {
            $this->warnLine('Native memory limit is not enforced on '.PHP_OS_FAMILY.' (RLIMIT_AS unsupported); use container limits in production');
        }
    }

    private function smoke(string $label, \Closure $render): void
    {
        $start = microtime(true);
        try {
            $bytes = $render();
            $ms = (int) round((microtime(true) - $start) * 1000);
            $this->check("{$label} ({$ms} ms, ".strlen($bytes).' bytes)', str_starts_with($bytes, '%PDF'), 'output is not a PDF');
        } catch (Throwable $e) {
            $this->check($label, false, $e->getMessage());
        }
    }

    private function check(string $label, bool $ok, string $hint = ''): void
    {
        if ($ok) {
            $this->line("  <info>✔</info> {$label}");

            return;
        }
        $this->failed = true;
        $this->line("  <error>✘</error> {$label}".($hint !== '' ? " — {$hint}" : ''));
    }

    private function warnLine(string $label): void
    {
        $this->line("  <comment>!</comment> {$label}");
    }
}
