<?php

namespace NativePdf\Process;

use Closure;
use NativePdf\Exceptions\ConcurrencyLimitException;
use NativePdf\Exceptions\NativePdfException;

/**
 * Host-wide cap on concurrent native renders, shared by all PHP processes
 * (FPM, Octane, queue workers) through flock()ed slot files.
 *
 * flock locks are released by the kernel when the holding process dies, so a
 * crashed worker can never leak a slot. No Redis or cache store is needed.
 */
final class ConcurrencyLimiter
{
    public function __construct(
        private readonly string $directory,
        private readonly int $maxProcesses,
        private readonly int $waitSeconds,
    ) {}

    /**
     * Run $callback while holding a slot.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Closure $callback): mixed
    {
        if ($this->maxProcesses <= 0) {
            return $callback();
        }
        $handle = $this->acquire();
        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return resource */
    private function acquire()
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new NativePdfException("Cannot create lock directory {$this->directory} (native-pdf.concurrency.lock_path).");
        }
        $deadline = microtime(true) + max(0, $this->waitSeconds);
        $start = random_int(0, $this->maxProcesses - 1);
        do {
            for ($i = 0; $i < $this->maxProcesses; $i++) {
                $slot = ($start + $i) % $this->maxProcesses;
                $handle = @fopen($this->directory.DIRECTORY_SEPARATOR."slot-{$slot}.lock", 'c');
                if ($handle === false) {
                    throw new NativePdfException("Cannot open lock file in {$this->directory}.");
                }
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    return $handle;
                }
                fclose($handle);
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new ConcurrencyLimitException(
            "All {$this->maxProcesses} native-pdf render slots stayed busy for {$this->waitSeconds}s. "
            .'Raise native-pdf.concurrency.max_processes or move PDF generation to a queue.'
        );
    }
}
