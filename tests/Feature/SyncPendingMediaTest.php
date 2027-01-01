<?php

namespace Tests\Feature;

use App\Models\MediaPending;
use App\Services\MediaPendingService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class SyncPendingMediaTest extends TestCase
{
    use RefreshDatabase;

    private function bindRemote(Filesystem $remote): MediaPendingService
    {
        Storage::fake('local-public');
        $service = Mockery::mock(MediaPendingService::class)->makePartial();
        $service->shouldReceive('remoteDisk')->andReturn($remote);
        $this->app->instance(MediaPendingService::class, $service);

        return $service;
    }

    private function pending(MediaPendingService $service, string $path, string $content = 'isi'): void
    {
        Storage::disk('local-public')->put($path, $content);
        $service->record($path);
    }

    private function brokenRemote(): Filesystem
    {
        $remote = Mockery::mock(Filesystem::class);
        $remote->shouldReceive('put')->andThrow(new \RuntimeException('r2 down'));
        $remote->shouldReceive('exists')->andReturn(false);

        return $remote;
    }

    public function test_should_exit_zero_when_nothing_is_pending(): void
    {
        $this->bindRemote(Storage::fake('r2-test'));

        $this->artisan('media:sync-pending')->assertExitCode(0);
    }

    public function test_should_upload_verify_and_clean_up_when_remote_is_healthy(): void
    {
        $remote = Storage::fake('r2-test');
        $service = $this->bindRemote($remote);
        $this->pending($service, 'absensi/masuk/x.jpg', 'isi-foto');

        $this->artisan('media:sync-pending')->assertExitCode(0);

        $remote->assertExists('absensi/masuk/x.jpg');
        $this->assertSame('isi-foto', $remote->get('absensi/masuk/x.jpg'));
        Storage::disk('local-public')->assertMissing('absensi/masuk/x.jpg');
        $this->assertSame(0, MediaPending::count());
    }

    public function test_should_sync_large_file_with_non_ascii_name(): void
    {
        $remote = Storage::fake('r2-test');
        $service = $this->bindRemote($remote);
        $content = str_repeat('x', 5 * 1024 * 1024);
        $path = 'izin/surat sakit é 写真.pdf';
        $this->pending($service, $path, $content);

        $this->artisan('media:sync-pending');

        $this->assertSame(strlen($content), $remote->size($path));
        Storage::disk('local-public')->assertMissing($path);
        $this->assertSame(0, MediaPending::count());
    }

    public function test_should_keep_file_and_row_and_mark_failed_when_remote_put_throws(): void
    {
        $service = $this->bindRemote($this->brokenRemote());
        $this->pending($service, 'a/b.jpg', 'isi');

        $this->artisan('media:sync-pending');

        Storage::disk('local-public')->assertExists('a/b.jpg');
        $row = MediaPending::where('path', 'a/b.jpg')->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotEmpty($row->last_error);
    }

    public function test_should_increase_attempts_each_run_when_remote_keeps_failing(): void
    {
        $service = $this->bindRemote($this->brokenRemote());
        $this->pending($service, 'a/b.jpg', 'isi');

        $this->artisan('media:sync-pending');
        $this->artisan('media:sync-pending');
        $this->artisan('media:sync-pending');

        $this->assertSame(3, (int) MediaPending::where('path', 'a/b.jpg')->value('attempts'));
        Storage::disk('local-public')->assertExists('a/b.jpg');
    }

    public function test_should_keep_local_file_when_remote_exists_check_fails_after_put(): void
    {
        $remote = Mockery::mock(Filesystem::class);
        $remote->shouldReceive('put')->andReturn(true);
        $remote->shouldReceive('exists')->andReturn(false);
        $remote->shouldReceive('size')->andReturn(0);
        $service = $this->bindRemote($remote);
        $this->pending($service, 'a/b.jpg', 'isi');

        $this->artisan('media:sync-pending');

        Storage::disk('local-public')->assertExists('a/b.jpg');
        $this->assertSame(1, (int) MediaPending::where('path', 'a/b.jpg')->value('attempts'));
    }

    public function test_should_keep_local_file_when_remote_size_differs(): void
    {
        $remote = Mockery::mock(Filesystem::class);
        $remote->shouldReceive('put')->andReturn(true);
        $remote->shouldReceive('exists')->andReturn(true);
        $remote->shouldReceive('size')->andReturn(1);
        $service = $this->bindRemote($remote);
        $this->pending($service, 'a/b.jpg', 'isi-lebih-panjang');

        $this->artisan('media:sync-pending');

        Storage::disk('local-public')->assertExists('a/b.jpg');
        $this->assertTrue(MediaPending::where('path', 'a/b.jpg')->exists());
        $this->assertSame(1, (int) MediaPending::where('path', 'a/b.jpg')->value('attempts'));
    }

    public function test_should_mark_failed_without_crash_when_local_file_is_missing(): void
    {
        $remote = Storage::fake('r2-test');
        $service = $this->bindRemote($remote);
        $service->record('hilang/x.jpg');

        $this->artisan('media:sync-pending');

        $row = MediaPending::where('path', 'hilang/x.jpg')->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->attempts);
        $remote->assertMissing('hilang/x.jpg');
    }

    public function test_should_continue_with_other_rows_when_one_row_fails(): void
    {
        $remote = Storage::fake('r2-test');
        $service = $this->bindRemote($remote);
        $service->record('hilang/x.jpg');
        $this->pending($service, 'ada/y.jpg', 'isi');

        $this->artisan('media:sync-pending');

        $remote->assertExists('ada/y.jpg');
        $this->assertSame(['hilang/x.jpg'], MediaPending::pluck('path')->all());
    }

    public function test_should_be_idempotent_when_run_twice(): void
    {
        $remote = Storage::fake('r2-test');
        $service = $this->bindRemote($remote);
        $this->pending($service, 'a/b.jpg', 'isi');

        $this->artisan('media:sync-pending')->assertExitCode(0);
        $this->artisan('media:sync-pending')->assertExitCode(0);

        $this->assertSame('isi', $remote->get('a/b.jpg'));
        $this->assertSame(0, MediaPending::count());
    }

    public function test_should_schedule_sync_command_every_ten_minutes(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('media:sync-pending', $output);
        $this->assertMatchesRegularExpression('/\*\/10 \* \* \* \*\s+php artisan media:sync-pending/', $output);
    }
}
