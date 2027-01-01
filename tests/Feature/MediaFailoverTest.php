<?php

namespace Tests\Feature;

use App\Models\MediaPending;
use App\Services\MediaPendingService;
use App\Services\TelegramService;
use App\Support\MediaUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class MediaFailoverTest extends TestCase
{
    use RefreshDatabase;

    private function useFailover(): void
    {
        config(['filesystems.disks.public' => [
            'driver' => 'failover',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'auto',
            'bucket' => 'test-bucket',
            'endpoint' => 'http://127.0.0.1:9',
            'visibility' => 'private',
            'throw' => false,
            'use_path_style_endpoint' => true,
            'retries' => 0,
            'http' => ['connect_timeout' => 1, 'timeout' => 1],
            'fallback' => 'local-public',
        ]]);
        Storage::forgetDisk('public');
        Storage::fake('local-public');
    }

    private function useHealthyRemote(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        $this->useFailover();
        $remote = Storage::fake('r2-test');
        $service = Mockery::mock(MediaPendingService::class)->makePartial();
        $service->shouldReceive('remoteDisk')->andReturn($remote);
        $this->app->instance(MediaPendingService::class, $service);
        Storage::forgetDisk('public');

        return $remote;
    }

    private function mockTelegram(int $times, ?\Throwable $throw = null): void
    {
        $this->mock(TelegramService::class, function ($mock) use ($times, $throw) {
            $expectation = $mock->shouldReceive('notify')->times($times);
            if ($throw) {
                $expectation->andThrow($throw);
            }
        });
    }

    private function service(): MediaPendingService
    {
        return app(MediaPendingService::class);
    }

    private function loadFilesystemsConfig(?string $driver): array
    {
        $previous = getenv('MEDIA_DRIVER');
        $driver === null ? putenv('MEDIA_DRIVER') : putenv('MEDIA_DRIVER='.$driver);

        try {
            return require config_path('filesystems.php');
        } finally {
            $previous === false ? putenv('MEDIA_DRIVER') : putenv('MEDIA_DRIVER='.$previous);
        }
    }

    public function test_should_create_media_pending_table_with_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('media_pending'));
        $this->assertTrue(Schema::hasColumns('media_pending', ['path', 'created_at', 'attempts', 'last_error']));
    }

    public function test_should_default_attempts_to_zero_when_pending_is_recorded(): void
    {
        $this->service()->record('absensi/masuk/x.jpg');

        $row = MediaPending::where('path', 'absensi/masuk/x.jpg')->first();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->attempts);
    }

    public function test_should_not_duplicate_row_when_same_path_is_recorded_twice(): void
    {
        $this->service()->record('absensi/masuk/x.jpg');
        $this->service()->record('absensi/masuk/x.jpg', 'timeout');

        $this->assertSame(1, MediaPending::where('path', 'absensi/masuk/x.jpg')->count());
    }

    public function test_should_report_pending_after_record_and_not_after_resolve(): void
    {
        $this->assertFalse($this->service()->isPending('a/b.jpg'));

        $this->service()->record('a/b.jpg');
        $this->assertTrue($this->service()->isPending('a/b.jpg'));

        $this->service()->resolve('a/b.jpg');
        $this->assertFalse($this->service()->isPending('a/b.jpg'));
        $this->assertSame(0, MediaPending::count());
    }

    public function test_should_rebuild_pending_state_from_database_when_cache_is_cleared(): void
    {
        $this->service()->record('a/b.jpg');
        Cache::flush();

        $fresh = new MediaPendingService;

        $this->assertTrue($fresh->isPending('a/b.jpg'));
        $this->assertFalse($fresh->isPending('a/other.jpg'));
    }

    public function test_should_not_query_database_on_repeated_is_pending_calls(): void
    {
        $this->service()->record('a/b.jpg');
        $this->service()->isPending('a/b.jpg');

        DB::enableQueryLog();
        $this->service()->isPending('a/b.jpg');
        $this->service()->isPending('a/b.jpg');
        $this->service()->isPending('a/c.jpg');

        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_should_increment_attempts_and_store_error_when_mark_failed_repeatedly(): void
    {
        $this->service()->record('a/b.jpg');

        $this->service()->markFailed('a/b.jpg', 'first');
        $this->service()->markFailed('a/b.jpg', 'second');
        $this->service()->markFailed('a/b.jpg', 'third');

        $row = MediaPending::where('path', 'a/b.jpg')->first();
        $this->assertSame(3, (int) $row->attempts);
        $this->assertSame('third', $row->last_error);
    }

    public function test_should_send_telegram_alert_only_once_within_an_hour(): void
    {
        Cache::forget('media-fallback-alert');
        $this->mockTelegram(1);

        $this->service()->alertOnce('a/b.jpg', 'boom');
        $this->service()->alertOnce('a/c.jpg', 'boom');

        $this->assertTrue(Cache::has('media-fallback-alert'));
    }

    public function test_should_send_telegram_alert_again_when_throttle_cache_is_cleared(): void
    {
        Cache::forget('media-fallback-alert');
        $this->mockTelegram(2);

        $this->service()->alertOnce('a/b.jpg', 'boom');
        Cache::forget('media-fallback-alert');
        $this->service()->alertOnce('a/b.jpg', 'boom');

        $this->assertTrue(Cache::has('media-fallback-alert'));
    }

    public function test_should_not_leak_exception_when_telegram_throws_in_alert_once(): void
    {
        Cache::forget('media-fallback-alert');
        $this->mockTelegram(1, new \RuntimeException('telegram down'));

        $this->service()->alertOnce('a/b.jpg', 'boom');

        $this->assertTrue(Cache::has('media-fallback-alert'));
    }

    public function test_should_register_failover_driver_for_public_disk_when_media_driver_is_s3(): void
    {
        $disks = $this->loadFilesystemsConfig('s3')['disks'];

        $this->assertSame('failover', $disks['public']['driver']);
        $this->assertSame('local-public', $disks['public']['fallback']);
        $this->assertSame('private', $disks['public']['visibility']);
        $this->assertSame('local', $disks['local-public']['driver']);
        $this->assertStringEndsWith('app'.DIRECTORY_SEPARATOR.'public', str_replace('/', DIRECTORY_SEPARATOR, $disks['local-public']['root']));
    }

    public function test_should_keep_plain_local_public_disk_when_media_driver_is_empty(): void
    {
        $disks = $this->loadFilesystemsConfig(null)['disks'];

        $this->assertSame('local', $disks['public']['driver']);
        $this->assertArrayHasKey('local-public', $disks);
    }

    public function test_should_write_to_local_and_record_pending_when_primary_is_unreachable(): void
    {
        $this->useFailover();
        Log::spy();
        Cache::forget('media-fallback-alert');
        $this->mockTelegram(1);

        $result = Storage::disk('public')->put('absensi/masuk/x.jpg', 'isi-foto');

        $this->assertNotFalse($result);
        $this->assertNotNull($result);
        Storage::disk('local-public')->assertExists('absensi/masuk/x.jpg');
        $this->assertSame('isi-foto', Storage::disk('local-public')->get('absensi/masuk/x.jpg'));
        $this->assertSame(1, MediaPending::where('path', 'absensi/masuk/x.jpg')->count());
        Log::shouldHaveReceived('error')->atLeast()->once();
    }

    public function test_should_keep_file_locally_when_telegram_throws_during_failover_put(): void
    {
        $this->useFailover();
        Cache::forget('media-fallback-alert');
        $this->mockTelegram(1, new \RuntimeException('telegram down'));

        $result = Storage::disk('public')->put('absensi/masuk/tg.jpg', 'isi');

        $this->assertNotFalse($result);
        Storage::disk('local-public')->assertExists('absensi/masuk/tg.jpg');
        $this->assertTrue(MediaPending::where('path', 'absensi/masuk/tg.jpg')->exists());
    }

    public function test_should_store_non_ascii_path_locally_when_primary_is_unreachable(): void
    {
        $this->useFailover();
        $this->mockTelegram(1);

        Storage::disk('public')->put('izin/surat sakit é 写真.pdf', 'pdf');

        Storage::disk('local-public')->assertExists('izin/surat sakit é 写真.pdf');
        $this->assertTrue(MediaPending::where('path', 'izin/surat sakit é 写真.pdf')->exists());
    }

    public function test_should_protect_put_file_and_put_file_as_and_store_when_primary_is_unreachable(): void
    {
        $this->useFailover();
        $this->mockTelegram(1);
        $file = UploadedFile::fake()->image('foto.jpg');

        $a = Storage::disk('public')->putFile('absensi/masuk', $file);
        $b = Storage::disk('public')->putFileAs('absensi/pulang', $file, 'fixed.jpg');
        $c = $file->store('kunjungan', 'public');

        $this->assertNotFalse($a);
        $this->assertSame('absensi/pulang/fixed.jpg', $b);
        $this->assertNotFalse($c);
        Storage::disk('local-public')->assertExists($a);
        Storage::disk('local-public')->assertExists('absensi/pulang/fixed.jpg');
        Storage::disk('local-public')->assertExists($c);
        $this->assertSame(3, MediaPending::count());
    }

    public function test_should_not_record_pending_when_primary_succeeds(): void
    {
        $remote = $this->useHealthyRemote();

        $result = Storage::disk('public')->put('absensi/masuk/ok.jpg', 'isi');

        $this->assertNotFalse($result);
        $remote->assertExists('absensi/masuk/ok.jpg');
        Storage::disk('local-public')->assertMissing('absensi/masuk/ok.jpg');
        $this->assertSame(0, MediaPending::count());
    }

    public function test_should_resolve_pending_and_remove_local_copy_when_primary_overwrites_pending_path(): void
    {
        $remote = $this->useHealthyRemote();
        Storage::disk('local-public')->put('a/b.jpg', 'lama');
        $this->service()->record('a/b.jpg');

        Storage::disk('public')->put('a/b.jpg', 'baru');

        $remote->assertExists('a/b.jpg');
        Storage::disk('local-public')->assertMissing('a/b.jpg');
        $this->assertFalse(MediaPending::where('path', 'a/b.jpg')->exists());
    }

    public function test_should_delete_local_copy_and_row_when_deleting_pending_path(): void
    {
        $this->useHealthyRemote();
        Storage::disk('local-public')->put('a/b.jpg', 'isi');
        $this->service()->record('a/b.jpg');

        Storage::disk('public')->delete('a/b.jpg');

        Storage::disk('local-public')->assertMissing('a/b.jpg');
        $this->assertFalse(MediaPending::where('path', 'a/b.jpg')->exists());
    }

    public function test_should_read_exists_get_and_size_from_local_when_path_is_pending(): void
    {
        $this->useHealthyRemote();
        Storage::disk('local-public')->put('a/b.jpg', '12345');
        $this->service()->record('a/b.jpg');

        $this->assertTrue(Storage::disk('public')->exists('a/b.jpg'));
        $this->assertSame('12345', Storage::disk('public')->get('a/b.jpg'));
        $this->assertSame(5, Storage::disk('public')->size('a/b.jpg'));
    }

    public function test_should_write_directly_to_local_without_pending_when_media_driver_is_empty(): void
    {
        Storage::fake('public');

        Storage::disk('public')->put('absensi/masuk/x.jpg', 'isi');

        Storage::disk('public')->assertExists('absensi/masuk/x.jpg');
        $this->assertSame(0, MediaPending::count());
    }

    public function test_should_treat_failover_driver_as_remote(): void
    {
        $this->useFailover();

        $this->assertTrue(MediaUrl::isRemote());
    }

    public function test_should_return_local_url_when_driver_is_failover_and_path_is_pending(): void
    {
        $this->useFailover();
        $this->service()->record('absensi/masuk/x.jpg');

        $url = MediaUrl::url('absensi/masuk/x.jpg', 'public');

        $this->assertSame(Storage::disk('local-public')->url('absensi/masuk/x.jpg'), $url);
        $this->assertStringNotContainsString('X-Amz-Signature', $url);
    }

    public function test_should_return_signed_url_when_driver_is_failover_and_path_is_not_pending(): void
    {
        $this->useFailover();

        $url = MediaUrl::url('absensi/masuk/x.jpg', 'public');

        $this->assertNotNull($url);
        $this->assertStringContainsString('X-Amz-Signature', $url);
    }

    public function test_should_return_null_when_path_is_empty_and_driver_is_failover(): void
    {
        $this->useFailover();

        $this->assertNull(MediaUrl::url(null, 'public'));
        $this->assertNull(MediaUrl::url('', 'public'));
    }
}
