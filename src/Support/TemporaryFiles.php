<?php

namespace NativePdf\Support;

use NativePdf\Exceptions\NativePdfException;

/**
 * Hands out unique, not-yet-existing paths for render output and cleans them
 * up. The native process creates the file with O_EXCL, so a path cannot be
 * pre-planted by another local user.
 *
 * Paths are tracked per instance and removed by cleanup(); files abandoned by
 * crashed workers are swept once they are older than the stale threshold.
 */
final class TemporaryFiles
{
    /** @var array<string, true> */
    private array $tracked = [];

    private ?int $lastSweep = null;

    public function __construct(
        private readonly string $directory,
        private readonly int $staleAfterSeconds = 3600,
    ) {}

    public function directory(): string
    {
        $this->ensureDirectory();

        return $this->directory;
    }

    /** A fresh path such as storage/native-pdf/tmp/npdf-<random>.pdf that does not exist yet. */
    public function path(string $extension = 'pdf'): string
    {
        $this->ensureDirectory();
        $this->sweepOccasionally();
        $path = $this->directory.DIRECTORY_SEPARATOR.'npdf-'.bin2hex(random_bytes(16)).'.'.$extension;
        $this->tracked[$path] = true;

        return $path;
    }

    public function forget(string $path): void
    {
        unset($this->tracked[$path]);
    }

    public function delete(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
        unset($this->tracked[$path]);
    }

    /** Delete every file this instance handed out that still exists. */
    public function cleanup(): void
    {
        foreach (array_keys($this->tracked) as $path) {
            $this->delete($path);
        }
    }

    /** Remove npdf-* files older than the stale threshold. Returns the number removed. */
    public function sweep(): int
    {
        $removed = 0;
        $cutoff = time() - $this->staleAfterSeconds;
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'npdf-*') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function sweepOccasionally(): void
    {
        $now = time();
        if ($this->lastSweep === null || $now - $this->lastSweep > 300) {
            $this->lastSweep = $now;
            $this->sweep();
        }
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new NativePdfException("Cannot create temporary directory {$this->directory}. Check native-pdf.temp_path.");
        }
        if (! is_writable($this->directory)) {
            throw new NativePdfException("Temporary directory {$this->directory} is not writable. Check native-pdf.temp_path.");
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }
}
