<?php

namespace NativePdf\Support;

/**
 * Discovers font files in the configured font directories.
 */
final class FontManager
{
    private const EXTENSIONS = ['ttf', 'otf', 'ttc', 'woff2'];

    /** @var list<string>|null */
    private ?array $cache = null;

    /**
     * @param  list<string>  $directories
     */
    public function __construct(private readonly array $directories, private readonly AssetResolver $assets) {}

    /**
     * Font files for HTML renders: every supported file in the font directories.
     * Results are cached per instance (fonts rarely change at runtime).
     *
     * @return list<string>
     */
    public function htmlFonts(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $fonts = [];
        foreach ($this->directories as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (scandir($dir) ?: [] as $entry) {
                $path = $dir.DIRECTORY_SEPARATOR.$entry;
                if (is_file($path) && in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                    $fonts[] = $this->assets->file($path, 'font');
                }
            }
        }
        sort($fonts);

        return $this->cache = $fonts;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function resolve(array $paths): array
    {
        return array_map(fn (string $p) => $this->assets->file($p, 'font'), $paths);
    }
}
