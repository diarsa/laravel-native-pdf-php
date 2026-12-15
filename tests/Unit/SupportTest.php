<?php

namespace NativePdf\Tests\Unit;

use NativePdf\Exceptions\AssetDeniedException;
use NativePdf\Exceptions\ConcurrencyLimitException;
use NativePdf\Exceptions\InputTooLargeException;
use NativePdf\Exceptions\LimitExceededException;
use NativePdf\Exceptions\RenderException;
use NativePdf\Exceptions\RenderTimeoutException;
use NativePdf\Process\ConcurrencyLimiter;
use NativePdf\Support\AssetResolver;
use NativePdf\Support\TemporaryFiles;
use PHPUnit\Framework\TestCase;

class SupportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/npdf-unit-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/allowed/sub', 0777, true);
        mkdir($this->dir.'/outside');
        file_put_contents($this->dir.'/allowed/sub/a.css', 'x');
        file_put_contents($this->dir.'/outside/b.css', 'x');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_asset_resolver_confines_files(): void
    {
        $r = new AssetResolver([$this->dir.'/allowed', $this->dir.'/missing'], $this->dir.'/allowed');
        $this->assertSame([realpath($this->dir.'/allowed')], $r->roots());
        $this->assertSame(realpath($this->dir.'/allowed/sub/a.css'), $r->file($this->dir.'/allowed/sub/../sub/a.css'));

        foreach ([$this->dir.'/allowed/../outside/b.css', $this->dir.'/outside/b.css', '/etc/passwd'] as $bad) {
            try {
                $r->file($bad);
                $this->fail("{$bad} should be denied");
            } catch (AssetDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_asset_resolver_rejects_symlink_escape_and_prefix_tricks(): void
    {
        symlink($this->dir.'/outside/b.css', $this->dir.'/allowed/link.css');
        mkdir($this->dir.'/allowed-evil');
        file_put_contents($this->dir.'/allowed-evil/c.css', 'x');
        $r = new AssetResolver([$this->dir.'/allowed'], null);
        foreach ([$this->dir.'/allowed/link.css', $this->dir.'/allowed-evil/c.css'] as $bad) {
            try {
                $r->file($bad);
                $this->fail("{$bad} should be denied");
            } catch (AssetDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($r->basePath());
    }

    public function test_temporary_files_are_unique_tracked_and_swept(): void
    {
        $t = new TemporaryFiles($this->dir.'/tmp', 60);
        $a = $t->path();
        $b = $t->path();
        $this->assertNotSame($a, $b);
        $this->assertFileDoesNotExist($a);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->dir.'/tmp')), -4));

        file_put_contents($a, 'x');
        file_put_contents($b, 'x');
        $t->forget($b);
        $t->cleanup();
        $this->assertFileDoesNotExist($a);
        $this->assertFileExists($b);

        touch($b, time() - 120);
        $this->assertSame(1, $t->sweep());
        $this->assertFileDoesNotExist($b);
    }

    public function test_concurrency_limiter_blocks_when_slots_are_taken(): void
    {
        $a = new ConcurrencyLimiter($this->dir.'/locks', 1, 0);
        $b = new ConcurrencyLimiter($this->dir.'/locks', 1, 0);
        $a->run(function () use ($b) {
            $this->expectException(ConcurrencyLimitException::class);
            $b->run(fn () => null);
        });
    }

    public function test_concurrency_limiter_releases_slot(): void
    {
        $a = new ConcurrencyLimiter($this->dir.'/locks', 1, 0);
        $this->assertSame(1, $a->run(fn () => 1));
        $this->assertSame(2, $a->run(fn () => 2));
        try {
            $a->run(fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }
        $this->assertSame(3, $a->run(fn () => 3), 'slot released after an exception');
    }

    public function test_native_error_codes_map_to_exceptions(): void
    {
        $this->assertInstanceOf(InputTooLargeException::class, RenderException::fromNative('input_too_large', 'm', 3, ''));
        $this->assertInstanceOf(LimitExceededException::class, RenderException::fromNative('limit_exceeded', 'm', 5, ''));
        $this->assertInstanceOf(RenderTimeoutException::class, RenderException::fromNative('timeout', 'm', 9, ''));
        $this->assertInstanceOf(AssetDeniedException::class, RenderException::fromNative('asset_denied', 'm', 6, ''));
        $e = RenderException::fromNative('render_failed', 'boom', 7, 'err');
        $this->assertSame('render_failed', $e->errorCode);
        $this->assertSame(7, $e->exitCode);
    }
}
