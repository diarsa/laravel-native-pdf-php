<?php

namespace NativePdf\Exceptions;

class BinaryNotFoundException extends NativePdfException
{
    public static function forPath(?string $path, string $platform): self
    {
        $where = $path !== null ? " at {$path}" : '';

        return new self(
            "The native-pdf binary for {$platform} was not found{$where}. "
            .'Run `php artisan native-pdf:install`, or set NATIVE_PDF_BINARY to a binary you built '
            .'(`cargo build --release` in the package\'s native/ directory).'
        );
    }
}
