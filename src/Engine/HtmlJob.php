<?php

namespace NativePdf\Engine;

final class HtmlJob
{
    /**
     * @param  list<string>  $fonts  canonical font file paths
     * @param  list<string>  $stylesheets  canonical CSS file paths
     */
    public function __construct(
        public readonly string $html,
        public readonly PageOptions $page,
        public readonly ?string $basePath = null,
        public readonly array $fonts = [],
        public readonly array $stylesheets = [],
    ) {}
}
