<?php

namespace NativePdf\Engine;

final class PageOptions
{
    public function __construct(
        public readonly string $paper = 'a4',
        public readonly bool $landscape = false,
        /** CSS-style shorthand in mm, e.g. "15" or "10 15". */
        public readonly string $marginMm = '15',
        public readonly ?string $title = null,
        public readonly ?string $author = null,
    ) {}
}
