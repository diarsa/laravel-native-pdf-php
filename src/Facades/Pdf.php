<?php

namespace NativePdf\Facades;

use Illuminate\Support\Facades\Facade;
use NativePdf\PdfManager;

/**
 * @method static \NativePdf\HtmlPdf loadView(string $view, array<string, mixed> $data = [], array<string, mixed> $mergeData = [])
 * @method static \NativePdf\HtmlPdf loadHtml(string $html)
 * @method static \NativePdf\HtmlPdf loadFile(string $path)
 * @method static \NativePdf\TablePdf table()
 *
 * @see PdfManager
 */
class Pdf extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PdfManager::class;
    }
}
