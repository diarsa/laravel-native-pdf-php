<?php

namespace NativePdf;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use NativePdf\Binary\BinaryManager;
use NativePdf\Binary\Platform;
use NativePdf\Commands\BenchmarkCommand;
use NativePdf\Commands\DoctorCommand;
use NativePdf\Commands\InstallCommand;
use NativePdf\Contracts\Renderer;
use NativePdf\Engine\NativeBinaryRenderer;
use NativePdf\Exceptions\NativePdfException;
use NativePdf\Process\ConcurrencyLimiter;
use NativePdf\Process\ProcessRunner;
use NativePdf\Support\AssetResolver;
use NativePdf\Support\Config;
use NativePdf\Support\FontManager;
use NativePdf\Support\TemporaryFiles;

class NativePdfServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/native-pdf.php', 'native-pdf');

        $this->app->singleton(Config::class, fn (Application $app) => Config::fromRepository($app->make('config')));

        $this->app->singleton(TemporaryFiles::class, function (Application $app) {
            $c = $app->make(Config::class);

            return new TemporaryFiles($c->string('temp_path', sys_get_temp_dir()), $c->int('temp_stale_after', 3600));
        });

        $this->app->singleton(AssetResolver::class, function (Application $app) {
            $c = $app->make(Config::class);

            return new AssetResolver($c->list('assets.allowed_paths'), $c->nullableString('assets.base_path'));
        });

        $this->app->singleton(FontManager::class, fn (Application $app) => new FontManager(
            $app->make(Config::class)->list('fonts.directories'),
            $app->make(AssetResolver::class),
        ));

        $this->app->singleton(BinaryManager::class, function (Application $app) {
            $c = $app->make(Config::class);

            return new BinaryManager(
                $c->nullableString('binary'),
                $c->string('install_path', storage_path('native-pdf/bin')),
                $c->string('download_url'),
                __DIR__.'/../resources/binaries.json',
                Platform::current(),
            );
        });

        $this->app->singleton(ConcurrencyLimiter::class, function (Application $app) {
            $c = $app->make(Config::class);

            return new ConcurrencyLimiter(
                $c->string('concurrency.lock_path', storage_path('native-pdf/locks')),
                $c->int('concurrency.max_processes', 4),
                $c->int('concurrency.wait_timeout', 60),
            );
        });

        $this->app->singleton(Renderer::class, function (Application $app) {
            $c = $app->make(Config::class);
            $engine = $c->string('engine', 'native');
            if ($engine !== 'native') {
                throw new NativePdfException("Unknown native-pdf engine '{$engine}'. Bind NativePdf\\Contracts\\Renderer to use a custom engine.");
            }
            $channel = $c->nullableString('log_channel');

            return new NativeBinaryRenderer(
                $app->make(BinaryManager::class),
                new ProcessRunner($app->make(TemporaryFiles::class)->directory()),
                $app->make(ConcurrencyLimiter::class),
                $c,
                $channel !== null ? $app->make('log')->channel($channel) : null,
            );
        });

        $this->app->singleton(PdfManager::class, fn (Application $app) => new PdfManager(
            $app,
            $app->make(Config::class),
            $app->make(TemporaryFiles::class),
            $app->make(AssetResolver::class),
            $app->make(FontManager::class),
        ));
        $this->app->alias(PdfManager::class, 'native-pdf');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/native-pdf.php' => config_path('native-pdf.php')], 'native-pdf-config');
            $this->commands([InstallCommand::class, DoctorCommand::class, BenchmarkCommand::class]);
        }
    }
}
