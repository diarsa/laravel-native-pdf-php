<?php

namespace NativePdf;

/** Outcome of one render, as reported by the native process. */
final class RenderResult
{
    public function __construct(
        public readonly string $path,
        public readonly int $pages,
        public readonly int $bytes,
        public readonly ?int $rows,
        public readonly int $elapsedMs,
        /** Peak resident memory of the native process. */
        public readonly int $nativePeakRssBytes,
        /** @var list<string> */
        public readonly array $warnings = [],
    ) {}

    /** @param array<string, mixed> $report */
    public static function fromReport(string $path, array $report): self
    {
        return new self(
            path: $path,
            pages: (int) ($report['pages'] ?? 0),
            bytes: (int) ($report['bytes'] ?? 0),
            rows: isset($report['rows']) ? (int) $report['rows'] : null,
            elapsedMs: (int) ($report['elapsed_ms'] ?? 0),
            nativePeakRssBytes: (int) ($report['peak_rss_bytes'] ?? 0),
            warnings: array_values(array_map('strval', (array) ($report['warnings'] ?? []))),
        );
    }

    public function withPath(string $path): self
    {
        return new self($path, $this->pages, $this->bytes, $this->rows, $this->elapsedMs, $this->nativePeakRssBytes, $this->warnings);
    }
}
