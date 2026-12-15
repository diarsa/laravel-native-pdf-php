<?php

namespace NativePdf\Commands;

use Illuminate\Console\Command;
use NativePdf\Binary\BinaryManager;
use NativePdf\Exceptions\NativePdfException;

class InstallCommand extends Command
{
    protected $signature = 'native-pdf:install
        {--from-file= : Install a binary from a local file instead of downloading}
        {--allow-unverified : Accept a binary whose checksum is not pinned (local source builds only)}
        {--force : Reinstall even if a verified binary is present}';

    protected $description = 'Download and verify the native-pdf binary for this platform';

    public function handle(BinaryManager $binaries): int
    {
        $platform = $binaries->platform();
        $this->components->info("Platform: {$platform->id()} — expected native-pdf v{$binaries->expectedVersion()}");

        try {
            $platform->assertSupported();
            if (! $this->option('force') && is_file($binaries->installedPath()) && $binaries->expectedChecksum() !== null
                && hash_equals((string) $binaries->expectedChecksum(), (string) hash_file('sha256', $binaries->installedPath()))) {
                $this->components->info("Already installed and verified: {$binaries->installedPath()}");

                return self::SUCCESS;
            }

            $from = $this->option('from-file');
            $source = is_string($from) && $from !== '' ? $from : null;
            $this->components->task(
                $source !== null ? "Installing from {$source}" : "Downloading {$binaries->downloadUrl()}",
                fn () => $binaries->install($source, (bool) $this->option('allow-unverified')) !== ''
            );
        } catch (NativePdfException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $verified = $binaries->expectedChecksum() !== null ? 'SHA-256 verified' : 'UNVERIFIED (no pinned checksum)';
        $this->components->info("Installed {$binaries->installedPath()} ({$verified}).");
        $this->line('  Run <comment>php artisan native-pdf:doctor</comment> to check the setup.');

        return self::SUCCESS;
    }
}
