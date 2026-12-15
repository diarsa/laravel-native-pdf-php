<?php

namespace NativePdf\Process;

use Closure;
use NativePdf\Exceptions\NativePdfException;
use NativePdf\Exceptions\RenderCancelledException;
use NativePdf\Exceptions\RenderTimeoutException;

/**
 * Runs the native binary safely and streams input to it.
 *
 * Why proc_open rather than Symfony Process: table mode feeds rows from a
 * PHP generator. Symfony's InputStream buffers writes in PHP memory when the
 * child reads slower than PHP produces, which is unbounded for large reports.
 * Here stdin is non-blocking and every write waits (stream_select) for the
 * pipe to drain, so PHP never holds more than one chunk.
 *
 * Safety:
 * - argv is passed as an array: no shell, no quoting, no injection.
 * - The child gets a minimal environment (no APP_KEY, DB passwords, ...).
 * - stdout/stderr go to temp files, so a chatty child can never deadlock us.
 * - Timeouts, cancellation and PHP shutdown all kill the child (SIGTERM, then
 *   SIGKILL); the child also exits by itself if its parent disappears.
 */
final class ProcessRunner
{
    private const CHUNK = 65536;

    /** @var array<int, resource> processes still running, killed on shutdown */
    private static array $running = [];

    private static bool $shutdownRegistered = false;

    public function __construct(private readonly string $tempDirectory) {}

    /**
     * @param  list<string>  $argv
     * @param  iterable<string>|string|null  $stdin  bytes, or chunks produced lazily
     * @param  array<string, string>  $env  extra environment variables
     * @param  (Closure(): bool)|null  $cancelled  polled while running
     */
    public function run(array $argv, iterable|string|null $stdin, float $timeout, array $env = [], ?Closure $cancelled = null): ProcessResult
    {
        $this->registerShutdown();
        $outFile = $this->tempFile('out');
        $errFile = $this->tempFile('err');
        $deadline = microtime(true) + $timeout;

        $process = proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            null,
            $this->environment($env),
            ['bypass_shell' => true],
        );
        if (! is_resource($process)) {
            @unlink($outFile);
            @unlink($errFile);
            throw new NativePdfException('Could not start '.$argv[0].'. Is proc_open disabled (disable_functions)?');
        }
        $id = (int) $process;
        self::$running[$id] = $process;
        $exit = null;

        try {
            $stdinPipe = $pipes[0];
            stream_set_blocking($stdinPipe, false);
            $chunks = is_string($stdin) ? [$stdin] : ($stdin ?? []);
            // Coalesce small chunks (one NDJSON row each) into ~64 KB writes.
            // Only one buffer is held: memory stays O(CHUNK), not O(input).
            $alive = true;
            $buffer = '';
            foreach ($chunks as $chunk) {
                $buffer .= $chunk;
                if (strlen($buffer) >= self::CHUNK) {
                    $alive = $this->write($process, $stdinPipe, $buffer, $deadline, $cancelled, $exit);
                    $buffer = '';
                    if (! $alive) {
                        break;
                    }
                }
            }
            if ($alive && $buffer !== '') {
                $this->write($process, $stdinPipe, $buffer, $deadline, $cancelled, $exit);
            }
            unset($buffer);
            if (is_resource($stdinPipe)) {
                fclose($stdinPipe);
            }
            $exit ??= $this->wait($process, $deadline, $cancelled);
        } catch (\Throwable $e) {
            $this->kill($process);
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                @fclose($pipes[0]);
            }
            proc_close($process);
            unset(self::$running[$id]);
            @unlink($outFile);
            @unlink($errFile);
            throw $e;
        }
        proc_close($process);
        unset(self::$running[$id]);

        $stdout = (string) @file_get_contents($outFile, false, null, 0, 1 << 20);
        $stderr = (string) @file_get_contents($errFile, false, null, 0, 1 << 20);
        @unlink($outFile);
        @unlink($errFile);

        return new ProcessResult($exit, $stdout, $stderr);
    }

    /**
     * Write one chunk with backpressure. Returns false when the child exited
     * (it stopped reading, e.g. after rejecting the input); $exit is set then.
     *
     * @param  resource  $process
     * @param  resource  $pipe
     */
    private function write($process, $pipe, string $data, float $deadline, ?Closure $cancelled, ?int &$exit): bool
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $this->checkLimits($deadline, $cancelled);
            $written = @fwrite($pipe, $offset === 0 && $length <= self::CHUNK ? $data : substr($data, $offset, self::CHUNK));
            if ($written === false) {
                $exit = $this->wait($process, $deadline, $cancelled);

                return false;
            }
            if ($written > 0) {
                $offset += $written;

                continue;
            }
            // Pipe full: wait until the child reads, or it exits. A short sleep,
            // not stream_select(): on macOS select() reports a pipe writable
            // late (measured ~100 ms per wake-up, 3x slower renders).
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exit = self::exitCode($status);

                return false;
            }
            usleep(1_000);
        }

        return true;
    }

    /**
     * Exit status in shell convention: 128 + signal number for a child killed
     * by a signal (PHP reports -1 for those, losing SIGKILL/SIGABRT/SIGXCPU).
     *
     * @param  array{signaled: bool, termsig: int, exitcode: int}  $status
     */
    private static function exitCode(array $status): int
    {
        return $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
    }

    /** @param resource $process */
    private function wait($process, float $deadline, ?Closure $cancelled): int
    {
        while (true) {
            $status = proc_get_status($process);
            if (! $status['running']) {
                return self::exitCode($status);
            }
            $this->checkLimits($deadline, $cancelled);
            usleep(5_000);
        }
    }

    private function checkLimits(float $deadline, ?Closure $cancelled): void
    {
        if (microtime(true) > $deadline) {
            throw new RenderTimeoutException('native-pdf: rendering exceeded native-pdf.timeout and was killed.', 'timeout');
        }
        if ($cancelled !== null && $cancelled()) {
            throw new RenderCancelledException('native-pdf: rendering was cancelled.', 'cancelled');
        }
    }

    /** @param resource $process */
    private function kill($process): void
    {
        $status = proc_get_status($process);
        if (! $status['running']) {
            return;
        }
        proc_terminate($process, 15);
        $until = microtime(true) + 2.0;
        while (microtime(true) < $until) {
            if (! proc_get_status($process)['running']) {
                return;
            }
            usleep(10_000);
        }
        proc_terminate($process, 9);
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function environment(array $extra): array
    {
        $env = ['PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'), 'LC_ALL' => 'C.UTF-8'];
        if (($tmp = getenv('TMPDIR')) !== false) {
            $env['TMPDIR'] = $tmp;
        }

        return $env + $extra;
    }

    private function tempFile(string $kind): string
    {
        return $this->tempDirectory.DIRECTORY_SEPARATOR.'npdf-'.bin2hex(random_bytes(8)).'.'.$kind;
    }

    private function registerShutdown(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(static function (): void {
            foreach (self::$running as $process) {
                if (is_resource($process)) {
                    @proc_terminate($process, 9);
                }
            }
        });
    }
}
