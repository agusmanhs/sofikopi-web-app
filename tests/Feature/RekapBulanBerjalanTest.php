<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\Divisi;
use App\Models\Pegawai;
use App\Models\User;
use App\Services\RekapTahunanService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Hari ini 10 Maret 2026: bulan berjalan dihitung 1-9 Maret (7 hari kerja).
 */
class RekapBulanBerjalanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-10 12:00:00');
        $this->seed(SettingSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function makePegawai(): Pegawai
    {
        return Pegawai::create([
            'user_id' => User::factory()->create()->id,
            'divisi_id' => Divisi::create(['nama' => 'Store', 'is_aktif' => true])->id,
            'nama_lengkap' => 'Pegawai Uji',
            'gender' => 'L',
            'status_aktif' => true,
        ]);
    }

    protected function hadir(Pegawai $pegawai, string $dari, string $sampai, array $kecuali = [], string $status = 'Tepat Waktu'): void
    {
        for ($hari = Carbon::parse($dari); $hari->lte(Carbon::parse($sampai)); $hari->addDay()) {
            if (! $hari->isSunday() && ! in_array($hari->toDateString(), $kecuali)) {
                Absensi::create([
                    'pegawai_id' => $pegawai->id,
                    'tanggal' => $hari->toDateString(),
                    'status' => $status,
                    'jam_masuk' => '09:00:00',
                    'jam_pulang' => '17:00:00',
                ]);
            }
        }
    }

    protected function baris(Pegawai $pegawai): array
    {
        return app(RekapTahunanService::class)->rekap(2026)->firstWhere('pegawai_id', $pegawai->id);
    }

    public function test_bulan_berjalan_dihitung_sampai_kemarin()
    {
        $pegawai = $this->makePegawai();
        $this->hadir($pegawai, '2026-02-02', '2026-02-28');
        $this->hadir($pegawai, '2026-03-02', '2026-03-09', ['2026-03-05']);
        $this->hadir($pegawai, '2026-03-10', '2026-03-10', [], 'Terlambat'); // hari ini, belum dihitung

        $baris = $this->baris($pegawai);

        $this->assertSame([2, 3], array_column($baris['bulanan'], 'bulan'));
        $this->assertSame([31, 30, 0, 1], [$baris['hari_kerja'], $baris['hadir'], $baris['terlambat'], $baris['alfa']]);
        $this->assertSame('Februari - 9 Maret 2026', $baris['periode']);
    }

    public function test_pegawai_yang_baru_mulai_bulan_ini()
    {
        $pegawai = $this->makePegawai();
        $this->hadir($pegawai, '2026-03-02', '2026-03-09');

        $baris = $this->baris($pegawai);

        $this->assertSame([7, 7, 0], [$baris['hari_kerja'], $baris['hadir'], $baris['alfa']]);
        $this->assertSame('1 - 9 Maret 2026', $baris['periode']);
    }

    public function test_tanggal_satu_bulan_berjalan_belum_ikut()
    {
        Carbon::setTestNow('2026-03-01 12:00:00');
        $pegawai = $this->makePegawai();
        $this->hadir($pegawai, '2026-02-02', '2026-02-28');

        $this->assertSame('Februari 2026', $this->baris($pegawai)['periode']);
    }
}
