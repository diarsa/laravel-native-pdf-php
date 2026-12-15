<?php

namespace NativePdf\Engine;

final class TableJob
{
    /**
     * @param  array<string, mixed>  $spec  first NDJSON line (columns, title, styles)
     * @param  iterable<string>  $lines  NDJSON row lines, produced lazily
     * @param  list<string>  $fonts  primary font then fallbacks (canonical paths)
     */
    public function __construct(
        public readonly array $spec,
        public readonly iterable $lines,
        public readonly PageOptions $page,
        public readonly array $fonts = [],
        public readonly ?string $boldFont = null,
    ) {}
}
