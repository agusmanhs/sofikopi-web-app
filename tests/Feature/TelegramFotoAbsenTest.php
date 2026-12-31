<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\Pegawai;
use App\Models\Shift;
use App\Services\TelegramService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramFotoAbsenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        config([
            'services.telegram.token' => 'token-uji',
            'services.telegram.chat_id' => '1',
            'services.telegram.absensi_chat_id' => '2',
        ]);
    }

    public static function jenisAbsen(): array
    {
        return ['masuk' => ['masuk', 'notifyAbsenMasuk'], 'pulang' => ['pulang', 'notifyAbsenPulang']];
    }

    #[DataProvider('jenisAbsen')]
    public function test_foto_absen_dikirim_sebagai_file(string $jenis, string $method): void
    {
        $path = "absensi/{$jenis}/foto.jpg";
        Storage::disk('public')->put($path, 'isi-foto');

        app(TelegramService::class)->{$method}($this->absensi($jenis, $path));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendPhoto')
            && $r->hasFile('photo', 'isi-foto', 'foto.jpg'));
    }

    public function test_memakai_url_jika_file_tidak_ada_di_disk(): void
    {
        config(['filesystems.disks.public.url' => 'https://contoh.test/storage']);
        Storage::fake('public', ['url' => 'https://contoh.test/storage']);

        app(TelegramService::class)->notifyAbsenPulang($this->absensi('pulang', 'absensi/pulang/hilang.jpg'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendPhoto')
            && $r['photo'] === 'https://contoh.test/storage/absensi/pulang/hilang.jpg');
    }

    public function test_tanpa_foto_hanya_mengirim_teks(): void
    {
        app(TelegramService::class)->notifyAbsenPulang($this->absensi('pulang', null));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'));
    }

    public function test_karakter_khusus_di_alasan_pulang_di_escape(): void
    {
        $absensi = $this->absensi('pulang', null);
        $absensi->keterangan = 'Sakit <demam> & pusing';

        app(TelegramService::class)->notifyAbsenPulang($absensi);

        Http::assertSent(fn (Request $r) => str_contains($r['text'], '<b>Keterangan:</b> Sakit &lt;demam&gt; &amp; pusing')
            && str_contains($r['text'], '<b>Waktu Pulang:</b>'));
    }

    private function absensi(string $jenis, ?string $foto): Absensi
    {
        $absensi = new Absensi([
            'tanggal' => '2026-12-30', 'jam_masuk' => '08:00:00', 'jam_pulang' => '16:36:41',
            'status' => 'Hadir', "foto_{$jenis}" => $foto,
        ]);
        $absensi->setRelation('pegawai', (new Pegawai(['nama_lengkap' => 'Pegawai Uji']))->setRelation('divisi', null));
        $absensi->setRelation('shift', new Shift(['nama' => 'Reguler', 'jam_masuk' => '08:00:00', 'jam_pulang' => '17:00:00']));

        return $absensi;
    }
}
