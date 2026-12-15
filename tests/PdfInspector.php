<?php

namespace NativePdf\Tests;

use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser;

/**
 * PDF assertions backed by smalot/pdfparser, an implementation independent
 * from the renderer under test.
 */
final class PdfInspector
{
    private ?Document $doc = null;

    public function __construct(private readonly string $pdf) {}

    public static function file(string $path): self
    {
        return new self((string) file_get_contents($path));
    }

    public function isPdf(): bool
    {
        return str_starts_with($this->pdf, '%PDF-') && str_contains(substr($this->pdf, -64), '%%EOF');
    }

    public function pageCount(): int
    {
        return count($this->doc()->getPages());
    }

    public function text(): string
    {
        return $this->doc()->getText();
    }

    /** @return list<string> */
    public function pageTexts(): array
    {
        return array_map(fn ($p) => $p->getText(), array_values($this->doc()->getPages()));
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return $this->doc()->getDetails();
    }

    private function doc(): Document
    {
        return $this->doc ??= (new Parser)->parseContent($this->pdf);
    }
}
