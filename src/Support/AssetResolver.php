<?php

namespace NativePdf\Support;

use NativePdf\Exceptions\AssetDeniedException;

/**
 * Confines every file the renderer may read to configured directories.
 * The native binary repeats the same check after canonicalising paths, so a
 * symlink swapped in between cannot escape either.
 */
final class AssetResolver
{
    /** @var list<string> */
    private array $roots;

    /** @param list<string> $allowedPaths */
    public function __construct(array $allowedPaths, private readonly ?string $basePath)
    {
        $roots = [];
        foreach ($allowedPaths as $p) {
            $real = realpath($p);
            if ($real !== false && is_dir($real)) {
                $roots[] = rtrim($real, DIRECTORY_SEPARATOR);
            }
        }
        $this->roots = array_values(array_unique($roots));
    }

    /** @return list<string> existing, canonical allowed directories */
    public function roots(): array
    {
        return $this->roots;
    }

    /** Canonical base directory for relative URLs, or null when local assets are disabled. */
    public function basePath(?string $override = null): ?string
    {
        $candidate = $override ?? $this->basePath;
        if ($candidate === null || $candidate === '') {
            return null;
        }
        $real = realpath($candidate);
        if ($real === false || ! is_dir($real)) {
            throw new AssetDeniedException("Asset base path {$candidate} does not exist.", 'asset_denied');
        }
        if ($override !== null) {
            $this->assertAllowed($real, 'asset base path');
        }

        return $real;
    }

    /** Resolve a file and ensure it lives inside an allowed directory. */
    public function file(string $path, string $what = 'file'): string
    {
        $real = realpath($path);
        if ($real === false || ! is_file($real)) {
            throw new AssetDeniedException("The {$what} {$path} does not exist or is not a file.", 'asset_denied');
        }
        $this->assertAllowed($real, $what);

        return $real;
    }

    private function assertAllowed(string $real, string $what): void
    {
        foreach ($this->roots as $root) {
            if ($real === $root || str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
                return;
            }
        }
        throw new AssetDeniedException(
            "The {$what} {$real} is outside native-pdf.assets.allowed_paths.",
            'asset_denied'
        );
    }
}
