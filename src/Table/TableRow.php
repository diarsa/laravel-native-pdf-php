<?php

namespace NativePdf\Table;

/**
 * Special rows for Pdf::table() streams: yield these from your row iterable
 * alongside plain arrays.
 *
 *     yield TableRow::section('Region: EMEA');
 *     yield [...];                                   // data rows
 *     yield TableRow::styled([...], bold: true, background: '#eef2f7');
 *     yield TableRow::pageBreak();
 */
final class TableRow
{
    /** @param array<string, mixed> $payload */
    private function __construct(public readonly array $payload) {}

    /** A full-width group heading. */
    public static function section(string $text): self
    {
        return new self(['section' => $text]);
    }

    /**
     * A data row with styling, e.g. subtotals.
     *
     * @param  array<array-key, mixed>  $cells
     */
    public static function styled(array $cells, bool $bold = false, ?string $background = null): self
    {
        $payload = ['cells' => $cells, 'bold' => $bold];
        if ($background !== null) {
            $payload['background'] = $background;
        }

        return new self($payload);
    }

    public static function pageBreak(): self
    {
        return new self(['page_break' => true]);
    }
}
