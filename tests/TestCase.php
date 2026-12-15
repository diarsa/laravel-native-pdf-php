<?php

namespace NativePdf\Tests;

use NativePdf\Contracts\Renderer;
use NativePdf\Facades\Pdf;
use NativePdf\NativePdfServiceProvider;
use NativePdf\PdfManager;
use NativePdf\Process\ConcurrencyLimiter;
use NativePdf\Support\AssetResolver;
use NativePdf\Support\Config;
use NativePdf\Support\FontManager;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir().'/npdf-tests-'.bin2hex(random_bytes(4));
        mkdir($this->work, 0700, true);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removeDir($this->work);
    }

    protected function getPackageProviders($app): array
    {
        return [NativePdfServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Pdf' => Pdf::class];
    }

    protected function defineEnvironment($app): void
    {
        $fixtures = realpath(__DIR__.'/Fixtures');
        $app['config']->set('native-pdf.binary', static::binary());
        $app['config']->set('native-pdf.temp_path', $this->work.'/tmp');
        $app['config']->set('native-pdf.concurrency.lock_path', $this->work.'/locks');
        $app['config']->set('native-pdf.assets.base_path', $fixtures.'/assets');
        $app['config']->set('native-pdf.assets.allowed_paths', [$fixtures.'/assets']);
        $app['config']->set('native-pdf.fonts.directories', []);
        $app['config']->set('native-pdf.max_memory_mb', null);
        $app['view']->addLocation(__DIR__.'/Fixtures/views');
    }

    public static function binary(): string
    {
        return getenv('NATIVE_PDF_TEST_BINARY') ?: dirname(__DIR__).'/native/target/release/native-pdf';
    }

    protected function requireBinary(): void
    {
        if (! is_executable(static::binary())) {
            $this->markTestSkipped('native binary not built: run `cargo build --release` in native/ or set NATIVE_PDF_TEST_BINARY');
        }
    }

    /** Re-resolve config-dependent singletons after changing config in a test. */
    protected function refreshManager(): void
    {
        foreach ([Config::class, AssetResolver::class, Renderer::class, PdfManager::class, FontManager::class, ConcurrencyLimiter::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        Pdf::clearResolvedInstances();
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            ($f->isDir() && ! $f->isLink()) ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
