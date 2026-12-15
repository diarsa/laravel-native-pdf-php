<?php

namespace NativePdf\Binary;

use NativePdf\Exceptions\BinaryNotFoundException;
use NativePdf\Exceptions\IntegrityException;
use NativePdf\Exceptions\NativePdfException;

/**
 * Locates, installs and verifies the native binary.
 *
 * Trust model: resources/binaries.json is part of this Composer package and
 * pins the expected SHA-256 of every release asset. A downloaded binary is
 * only installed if its hash matches, so a compromised download host or a
 * man-in-the-middle cannot substitute a different executable without also
 * compromising the Composer package itself.
 */
final class BinaryManager
{
    /** @var array{version: string, binaries: array<string, array{sha256: string}>}|null */
    private ?array $manifest = null;

    public function __construct(
        private readonly ?string $configuredBinary,
        private readonly string $installPath,
        private readonly string $downloadUrl,
        private readonly string $manifestPath,
        private readonly Platform $platform,
    ) {}

    public function platform(): Platform
    {
        return $this->platform;
    }

    /** Version of the native binary this package release expects. */
    public function expectedVersion(): string
    {
        return $this->manifest()['version'];
    }

    public function expectedChecksum(): ?string
    {
        $sha = $this->manifest()['binaries'][$this->platform->id()]['sha256'] ?? '';

        return preg_match('/^[0-9a-f]{64}$/', $sha) === 1 ? $sha : null;
    }

    /** Where native-pdf:install puts the binary for this platform and version. */
    public function installedPath(): string
    {
        return rtrim($this->installPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
            .$this->platform->assetName().'-'.$this->expectedVersion();
    }

    /**
     * Absolute path of the binary to execute.
     *
     * @throws BinaryNotFoundException
     */
    public function path(): string
    {
        $candidate = $this->configuredBinary ?: $this->installedPath();
        if (! is_file($candidate) || ! is_executable($candidate)) {
            throw BinaryNotFoundException::forPath($candidate, $this->platform->id());
        }

        return $candidate;
    }

    public function downloadUrl(): string
    {
        return strtr($this->downloadUrl, [
            '{version}' => $this->expectedVersion(),
            '{asset}' => $this->platform->assetName(),
        ]);
    }

    /**
     * Download (or copy from $source) and install the binary after checksum
     * verification. Returns the installed path.
     *
     * @param  bool  $allowUnverified  only for binaries built locally from source
     */
    public function install(?string $source = null, bool $allowUnverified = false): string
    {
        $this->platform->assertSupported();
        $expected = $this->expectedChecksum();
        if ($expected === null && ! $allowUnverified) {
            throw new IntegrityException(
                "resources/binaries.json has no checksum for {$this->platform->id()} in version {$this->expectedVersion()}. "
                .'Refusing to install an unverified binary. Build from source and pass --from-file with --allow-unverified.'
            );
        }

        $dir = dirname($this->installedPath());
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new NativePdfException("Cannot create {$dir}.");
        }
        $tmp = $dir.DIRECTORY_SEPARATOR.'.download-'.bin2hex(random_bytes(8));
        try {
            if ($source !== null) {
                if (! @copy($source, $tmp)) {
                    throw new NativePdfException("Cannot copy {$source}.");
                }
            } else {
                $this->download($this->downloadUrl(), $tmp);
            }
            $actual = hash_file('sha256', $tmp);
            if ($expected !== null && ! hash_equals($expected, (string) $actual)) {
                throw new IntegrityException(
                    "Checksum mismatch for {$this->platform->assetName()}: expected {$expected}, got {$actual}. The binary was not installed."
                );
            }
            chmod($tmp, 0755);
            if (! @rename($tmp, $this->installedPath())) {
                throw new NativePdfException("Cannot move binary into {$this->installedPath()}.");
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }

        return $this->installedPath();
    }

    /**
     * Verify the binary that will be executed against the manifest checksum.
     * Returns null when no checksum is pinned for this platform (dev builds).
     */
    public function verify(): ?bool
    {
        $expected = $this->expectedChecksum();
        if ($expected === null) {
            return null;
        }

        return hash_equals($expected, (string) hash_file('sha256', $this->path()));
    }

    private function download(string $url, string $target): void
    {
        if (! str_starts_with($url, 'https://')) {
            throw new NativePdfException("Refusing to download the binary over a non-HTTPS URL: {$url}");
        }
        $context = stream_context_create([
            'http' => ['follow_location' => 1, 'max_redirects' => 5, 'timeout' => 60, 'user_agent' => 'laravel-native-pdf-installer'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            throw new NativePdfException("Download failed: {$url}. Check network access or install with --from-file.");
        }
        $out = fopen($target, 'xb');
        if ($out === false) {
            fclose($in);
            throw new NativePdfException("Cannot write {$target}.");
        }
        $bytes = stream_copy_to_stream($in, $out, 256 * 1024 * 1024);
        fclose($in);
        fclose($out);
        if ($bytes === false || $bytes === 0) {
            throw new NativePdfException("Download from {$url} returned no data.");
        }
    }

    /** @return array{version: string, binaries: array<string, array{sha256: string}>} */
    private function manifest(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }
        $data = json_decode((string) @file_get_contents($this->manifestPath), true);
        if (! is_array($data) || ! isset($data['version']) || ! is_string($data['version'])) {
            throw new NativePdfException("Invalid binary manifest {$this->manifestPath}.");
        }
        $binaries = [];
        foreach ((array) ($data['binaries'] ?? []) as $platform => $entry) {
            $binaries[(string) $platform] = ['sha256' => is_array($entry) ? (string) ($entry['sha256'] ?? '') : ''];
        }

        return $this->manifest = ['version' => $data['version'], 'binaries' => $binaries];
    }
}
