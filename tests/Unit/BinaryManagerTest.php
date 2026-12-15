<?php

namespace NativePdf\Tests\Unit;

use NativePdf\Binary\BinaryManager;
use NativePdf\Binary\Platform;
use NativePdf\Exceptions\BinaryNotFoundException;
use NativePdf\Exceptions\IntegrityException;
use NativePdf\Exceptions\NativePdfException;
use PHPUnit\Framework\TestCase;

class BinaryManagerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/npdf-bin-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function manager(?string $sha, ?string $configured = null, string $url = 'https://example.invalid/{version}/{asset}'): BinaryManager
    {
        file_put_contents($this->dir.'/manifest.json', json_encode([
            'version' => '9.9.9',
            'binaries' => ['linux-x86_64' => ['sha256' => $sha ?? '']],
        ]));

        return new BinaryManager($configured, $this->dir.'/bin', $url, $this->dir.'/manifest.json', new Platform('linux', 'x86_64'));
    }

    public function test_installs_from_file_when_checksum_matches(): void
    {
        file_put_contents($this->dir.'/candidate', 'binary-bytes');
        $m = $this->manager(hash('sha256', 'binary-bytes'));
        $path = $m->install($this->dir.'/candidate');
        $this->assertSame($this->dir.'/bin/native-pdf-linux-x86_64-9.9.9', $path);
        $this->assertTrue(is_executable($path));
        $this->assertSame($path, $m->path());
        $this->assertTrue($m->verify());
    }

    public function test_refuses_checksum_mismatch_and_leaves_nothing(): void
    {
        file_put_contents($this->dir.'/candidate', 'tampered');
        $m = $this->manager(hash('sha256', 'original'));
        try {
            $m->install($this->dir.'/candidate');
            $this->fail('expected IntegrityException');
        } catch (IntegrityException $e) {
            $this->assertStringContainsString('Checksum mismatch', $e->getMessage());
        }
        $this->assertSame([], glob($this->dir.'/bin/*') ?: []);
        $this->assertSame([], glob($this->dir.'/bin/.download-*') ?: []);
    }

    public function test_refuses_unpinned_binary_unless_explicitly_allowed(): void
    {
        file_put_contents($this->dir.'/candidate', 'dev-build');
        $m = $this->manager(null);
        try {
            $m->install($this->dir.'/candidate');
            $this->fail('expected IntegrityException');
        } catch (IntegrityException) {
        }
        $this->assertNotSame('', $m->install($this->dir.'/candidate', allowUnverified: true));
        $this->assertNull($m->verify());
    }

    public function test_refuses_plain_http_downloads(): void
    {
        $m = $this->manager(str_repeat('a', 64), null, 'http://example.invalid/{asset}');
        $this->expectException(NativePdfException::class);
        $this->expectExceptionMessage('non-HTTPS');
        $m->install();
    }

    public function test_download_url_template(): void
    {
        $this->assertSame('https://example.invalid/9.9.9/native-pdf-linux-x86_64', $this->manager(null)->downloadUrl());
    }

    public function test_missing_binary_has_actionable_message(): void
    {
        $this->expectException(BinaryNotFoundException::class);
        $this->expectExceptionMessage('native-pdf:install');
        $this->manager(null, $this->dir.'/nope')->path();
    }

    public function test_platform_detection(): void
    {
        $p = Platform::current();
        $this->assertContains($p->os, ['linux', 'darwin', strtolower(PHP_OS_FAMILY)]);
        $this->assertFalse((new Platform('windows', 'x86_64'))->isSupported());
        $this->assertTrue((new Platform('darwin', 'aarch64'))->isSupported());
    }
}
