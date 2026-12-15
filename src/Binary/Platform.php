<?php

namespace NativePdf\Binary;

use NativePdf\Exceptions\NativePdfException;

/**
 * Supported targets. Linux binaries are statically linked against musl, so one
 * build runs on glibc distributions (Debian, Ubuntu, RHEL) and on Alpine.
 */
final class Platform
{
    public const SUPPORTED = ['linux-x86_64', 'linux-aarch64', 'darwin-x86_64', 'darwin-aarch64'];

    public function __construct(public readonly string $os, public readonly string $arch) {}

    public static function current(): self
    {
        $os = match (PHP_OS_FAMILY) {
            'Linux' => 'linux',
            'Darwin' => 'darwin',
            default => strtolower(PHP_OS_FAMILY),
        };
        $machine = strtolower(php_uname('m'));
        $arch = match ($machine) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => $machine,
        };

        return new self($os, $arch);
    }

    public function id(): string
    {
        return "{$this->os}-{$this->arch}";
    }

    public function isSupported(): bool
    {
        return in_array($this->id(), self::SUPPORTED, true);
    }

    public function assertSupported(): void
    {
        if (! $this->isSupported()) {
            throw new NativePdfException(
                "No prebuilt native-pdf binary for {$this->id()}. Supported: ".implode(', ', self::SUPPORTED)
                .'. Build it with `cargo build --release` in native/ and set NATIVE_PDF_BINARY.'
            );
        }
    }

    public function assetName(): string
    {
        return "native-pdf-{$this->id()}";
    }
}
