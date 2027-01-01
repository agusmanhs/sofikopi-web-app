<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramNotification;
use App\Models\Absensi;
use App\Models\Informasi;
use App\Models\Izin;
use App\Models\Kunjungan;
use App\Models\Media;
use App\Models\Mitra;
use App\Models\Pegawai;
use App\Models\Products;
use App\Services\TelegramService;
use App\Support\MediaUrl;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaUrlTest extends TestCase
{
    private function useS3(): void
    {
        config(['filesystems.disks.public' => [
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'auto',
            'bucket' => 'test-bucket',
            'endpoint' => 'https://acct.r2.cloudflarestorage.com',
            'visibility' => 'private',
            'throw' => false,
            'use_path_style_endpoint' => true,
        ]]);
        Storage::forgetDisk('public');
    }

    private function assertSigned(?string $url, string $path): void
    {
        $this->assertNotNull($url);
        $this->assertStringContainsString('X-Amz-Signature', $url);
        $this->assertStringContainsString($path, $url);
    }

    public static function accessorProvider(): array
    {
        $path = 'media/sample.jpg';

        return [
            'absensi foto_masuk_url' => [fn () => new Absensi(['foto_masuk' => $path]), 'foto_masuk_url', $path],
            'absensi foto_pulang_url' => [fn () => new Absensi(['foto_pulang' => $path]), 'foto_pulang_url', $path],
            'kunjungan foto_url' => [fn () => new Kunjungan(['foto_kunjungan' => $path]), 'foto_url', $path],
            'media url' => [fn () => new Media(['disk' => 'public', 'path' => $path]), 'url', $path],
            'products cover_url' => [fn () => new Products(['cover' => $path]), 'cover_url', $path],
            'pegawai foto_url' => [fn () => new Pegawai(['foto' => $path]), 'foto_url', $path],
            'izin file_surat_url' => [fn () => new Izin(['file_surat' => $path]), 'file_surat_url', $path],
            'informasi gambar_url' => [fn () => new Informasi(['gambar' => $path]), 'gambar_url', $path],
            'mitra logo_url' => [fn () => new Mitra(['logo' => $path]), 'logo_url', $path],
        ];
    }

    public static function localExpectedProvider(): array
    {
        $path = 'media/sample.jpg';

        return [
            'absensi foto_masuk_url' => [fn () => new Absensi(['foto_masuk' => $path]), 'foto_masuk_url', fn () => Storage::disk('public')->url($path)],
            'absensi foto_pulang_url' => [fn () => new Absensi(['foto_pulang' => $path]), 'foto_pulang_url', fn () => Storage::disk('public')->url($path)],
            'kunjungan foto_url' => [fn () => new Kunjungan(['foto_kunjungan' => $path]), 'foto_url', fn () => asset('storage/'.$path)],
            'media url' => [fn () => new Media(['disk' => 'public', 'path' => $path]), 'url', fn () => Storage::disk('public')->url($path)],
            'products cover_url' => [fn () => new Products(['cover' => $path]), 'cover_url', fn () => Storage::disk('public')->url($path)],
            'pegawai foto_url' => [fn () => new Pegawai(['foto' => $path]), 'foto_url', fn () => Storage::url($path)],
            'izin file_surat_url' => [fn () => new Izin(['file_surat' => $path]), 'file_surat_url', fn () => Storage::url($path)],
            'informasi gambar_url' => [fn () => new Informasi(['gambar' => $path]), 'gambar_url', fn () => Storage::url($path)],
            'mitra logo_url' => [fn () => new Mitra(['logo' => $path]), 'logo_url', fn () => Storage::url($path)],
        ];
    }

    /**
     * @dataProvider accessorProvider
     */
    public function test_should_return_signed_url_when_public_disk_is_s3(callable $make, string $accessor, string $path): void
    {
        $this->useS3();

        $this->assertSigned($make()->{$accessor}, $path);
    }

    /**
     * @dataProvider localExpectedProvider
     */
    public function test_should_keep_legacy_url_when_public_disk_is_local(callable $make, string $accessor, callable $expected): void
    {
        $this->assertSame($expected(), $make()->{$accessor});
    }

    public static function nullPathProvider(): array
    {
        return [
            'absensi foto_masuk_url' => [fn () => new Absensi, 'foto_masuk_url', null],
            'absensi foto_pulang_url' => [fn () => new Absensi, 'foto_pulang_url', null],
            'kunjungan foto_url' => [fn () => new Kunjungan, 'foto_url', null],
            'izin file_surat_url' => [fn () => new Izin, 'file_surat_url', null],
            'mitra logo_url' => [fn () => new Mitra, 'logo_url', null],
            'products cover_url' => [fn () => new Products, 'cover_url', fn () => asset('images/sofikopi-store.png')],
            'informasi gambar_url' => [fn () => new Informasi, 'gambar_url', fn () => asset('assets/img/elements/18.png')],
            'pegawai foto_url' => [fn () => new Pegawai(['gender' => 'L']), 'foto_url', fn () => asset('assets/img/avatars/1.png')],
        ];
    }

    /**
     * @dataProvider nullPathProvider
     */
    public function test_should_return_null_or_fallback_when_path_is_null_on_local_disk(callable $make, string $accessor, mixed $expected): void
    {
        $expected = is_callable($expected) ? $expected() : $expected;

        $this->assertSame($expected, $make()->{$accessor});
    }

    /**
     * @dataProvider nullPathProvider
     */
    public function test_should_return_null_or_fallback_when_path_is_null_on_s3_disk(callable $make, string $accessor, mixed $expected): void
    {
        $this->useS3();
        $expected = is_callable($expected) ? $expected() : $expected;

        $this->assertSame($expected, $make()->{$accessor});
    }

    public function test_should_return_null_from_media_url_when_path_is_null_or_empty(): void
    {
        $this->assertNull(MediaUrl::url(null));
        $this->assertNull(MediaUrl::url(''));

        $this->useS3();

        $this->assertNull(MediaUrl::url(null));
        $this->assertNull(MediaUrl::url(''));
    }

    public function test_should_return_signed_url_from_media_url_when_public_disk_is_s3(): void
    {
        $this->useS3();

        $this->assertSigned(MediaUrl::url('absensi/masuk/a.jpg'), 'absensi/masuk/a.jpg');
    }

    public function test_should_return_signed_url_for_unicode_and_spaced_path_when_public_disk_is_s3(): void
    {
        $this->useS3();

        $url = MediaUrl::url('izin/surat sakit é.pdf');

        $this->assertNotNull($url);
        $this->assertStringContainsString('X-Amz-Signature', $url);
    }

    public function test_should_use_default_public_disk_url_from_media_url_when_disk_is_null_on_local(): void
    {
        $this->assertSame(Storage::url('a/b.jpg'), MediaUrl::url('a/b.jpg'));
    }

    public function test_should_use_given_disk_url_from_media_url_when_disk_is_provided_on_local(): void
    {
        $this->assertSame(Storage::disk('local')->url('a/b.jpg'), MediaUrl::url('a/b.jpg', 'local'));
        $this->assertSame(Storage::disk('public')->url('a/b.jpg'), MediaUrl::url('a/b.jpg', 'public'));
    }

    private function fakeAbsensi(): object
    {
        $shift = (object) [
            'nama' => 'Pagi',
            'jam_masuk' => Carbon::parse('08:00:00'),
            'jam_pulang' => Carbon::parse('16:00:00'),
        ];

        return (object) [
            'pegawai' => (object) ['nama_lengkap' => 'Budi', 'divisi' => (object) ['nama' => 'Barista']],
            'shift' => $shift,
            'jam_masuk' => '08:01:00',
            'jam_pulang' => '16:01:00',
            'status' => 'Hadir',
            'keterangan' => null,
            'lokasi_masuk' => 'Kantor',
            'lokasi_pulang' => 'Kantor',
            'foto_masuk' => 'absensi/masuk/a.jpg',
            'foto_pulang' => 'absensi/pulang/b.jpg',
        ];
    }

    private function fakeDeliveryOrder(): object
    {
        return (object) [
            'salesOrder' => (object) ['customer_name' => 'Toko A'],
            'assignedTo' => (object) ['name' => 'Kurir'],
            'received_by_name' => 'Ani',
            'do_number' => 'DO-001',
            'delivered_at' => null,
            'proof_photo' => 'proofs/do-1.jpg',
        ];
    }

    private function dispatchedPhoto(): ?string
    {
        $photo = null;
        Queue::assertPushed(SendTelegramNotification::class, function ($job) use (&$photo) {
            $photo = $job->photoPath;

            return true;
        });

        return $photo;
    }

    public function test_should_dispatch_signed_url_for_absen_masuk_when_public_disk_is_s3(): void
    {
        $this->useS3();
        Queue::fake();

        (new TelegramService)->notifyAbsenMasuk($this->fakeAbsensi());

        $this->assertSigned($this->dispatchedPhoto(), 'absensi/masuk/a.jpg');
    }

    public function test_should_dispatch_signed_url_for_absen_pulang_when_public_disk_is_s3(): void
    {
        $this->useS3();
        Queue::fake();

        (new TelegramService)->notifyAbsenPulang($this->fakeAbsensi());

        $this->assertSigned($this->dispatchedPhoto(), 'absensi/pulang/b.jpg');
    }

    public function test_should_dispatch_signed_url_for_delivery_proof_when_public_disk_is_s3(): void
    {
        $this->useS3();
        Queue::fake();

        (new TelegramService)->notifyDeliveryCompleted($this->fakeDeliveryOrder());

        $this->assertSigned($this->dispatchedPhoto(), 'proofs/do-1.jpg');
    }

    public function test_should_dispatch_legacy_urls_and_local_path_when_public_disk_is_local(): void
    {
        Queue::fake();
        $service = new TelegramService;

        $service->notifyAbsenMasuk($this->fakeAbsensi());
        $service->notifyAbsenPulang($this->fakeAbsensi());
        $service->notifyDeliveryCompleted($this->fakeDeliveryOrder());

        $photos = [];
        Queue::assertPushed(SendTelegramNotification::class, function ($job) use (&$photos) {
            $photos[$job->title] = $job->photoPath;

            return true;
        });

        $this->assertSame(Storage::disk('public')->url('absensi/masuk/a.jpg'), $photos['ABSEN MASUK']);
        $this->assertSame(Storage::disk('public')->url('absensi/pulang/b.jpg'), $photos['ABSEN PULANG']);
        $this->assertSame(Storage::disk('public')->path('proofs/do-1.jpg'), $photos['DELIVERY ORDER SELESAI']);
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

    public function test_should_make_public_disk_private_s3_when_media_driver_is_s3(): void
    {
        $disk = $this->loadFilesystemsConfig('s3')['disks']['public'];

        $this->assertSame('failover', $disk['driver']);
        $this->assertSame('private', $disk['visibility']);
    }

    public function test_should_keep_public_disk_local_when_media_driver_is_empty(): void
    {
        $disk = $this->loadFilesystemsConfig(null)['disks']['public'];

        $this->assertSame('local', $disk['driver']);
    }

    public static function bladeViewProvider(): array
    {
        return [
            'delivery order show' => ['resources/views/pages/penjualan/delivery-order/show.blade.php'],
            'products edit' => ['resources/views/pages/products/edit.blade.php'],
        ];
    }

    /**
     * @dataProvider bladeViewProvider
     */
    public function test_should_not_call_storage_public_url_directly_when_view_renders_media(string $relativePath): void
    {
        // Fallback: render view berat (layout, auth, banyak relasi), jadi isi file blade dibaca.
        $source = file_get_contents(base_path($relativePath));

        $this->assertStringNotContainsString(
            "Storage::disk('public')->url(",
            $source,
            "$relativePath masih memakai Storage::disk('public')->url() sehingga URL R2 tanpa X-Amz-Signature"
        );
    }

    /**
     * @dataProvider bladeViewProvider
     */
    public function test_should_use_media_url_helper_when_view_renders_media(string $relativePath): void
    {
        // Fallback: render view berat (layout, auth, banyak relasi), jadi isi file blade dibaca.
        $source = file_get_contents(base_path($relativePath));

        $this->assertStringContainsString(
            'MediaUrl::url(',
            $source,
            "$relativePath belum memakai MediaUrl::url() sehingga src gambar tidak bertanda tangan"
        );
    }
}
