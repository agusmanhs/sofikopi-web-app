<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPegawaiStatus;
use App\Http\Middleware\CheckPermission;
use App\Models\Absensi;
use App\Models\Divisi;
use App\Models\Pegawai;
use App\Models\Shift;
use App\Models\User;
use App\Services\AbsensiService;
use App\Services\RekapTahunanService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Februari 2026: Minggu 1, 8, 15, 22. Senin-Sabtu = 24 hari.
 */
class RekapShiftMingguTest extends TestCase
{
    use RefreshDatabase;

    private const SENIN = ['2026-02-02', '2026-02-09', '2026-02-16', '2026-02-23'];

    private const SENIN_SABTU = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-01 12:00:00');
        $this->seed(SettingSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function makePegawai(bool $tujuhHari, bool $shiftTerdaftar = false): Pegawai
    {
        $divisi = Divisi::create(['nama' => 'Divisi '.uniqid(), 'is_aktif' => true]);
        $shift = Shift::create([
            'divisi_id' => $divisi->id,
            'nama' => 'Shift Pagi',
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '16:00:00',
            'is_aktif' => true,
            'ikut_libur' => false,
            'hari_kerja' => $tujuhHari ? [...self::SENIN_SABTU, 'Sunday'] : self::SENIN_SABTU,
            'is_cross_day' => false,
        ]);

        return Pegawai::create([
            'user_id' => User::factory()->create()->id,
            'divisi_id' => $divisi->id,
            'shift_id' => $shiftTerdaftar ? $shift->id : null,
            'nama_lengkap' => 'Pegawai Shift',
            'gender' => 'L',
            'status_aktif' => true,
        ]);
    }

    protected function absen(Pegawai $pegawai, string $tanggal, string $status = 'Tepat Waktu'): void
    {
        $hadir = in_array($status, ['Tepat Waktu', 'Terlambat']);

        Absensi::create([
            'pegawai_id' => $pegawai->id,
            'tanggal' => $tanggal,
            'status' => $status,
            'jam_masuk' => $hadir ? '08:00:00' : null,
            'jam_pulang' => $hadir ? '16:00:00' : null,
        ]);
    }

    protected function masuk(Pegawai $pegawai, array $kecuali = [], string $dari = '2026-02-01'): void
    {
        for ($hari = Carbon::parse($dari); $hari->lte(Carbon::parse('2026-02-28')); $hari->addDay()) {
            if (! in_array($hari->toDateString(), $kecuali)) {
                $this->absen($pegawai, $hari->toDateString());
            }
        }
    }

    protected function bulanan(Pegawai $pegawai): array
    {
        return app(AbsensiService::class)->getStatistikPegawai($pegawai->id, 2, 2026);
    }

    protected function tahunan(Pegawai $pegawai): array
    {
        return app(RekapTahunanService::class)->rekap(2026)->firstWhere('pegawai_id', $pegawai->id);
    }

    public function test_libur_hari_senin_diganti_masuk_hari_minggu()
    {
        $pegawai = $this->makePegawai(true);
        $this->masuk($pegawai, self::SENIN);

        $this->assertSame(0, $this->bulanan($pegawai)['alfa']);
        $this->assertSame([], $this->bulanan($pegawai)['alpha_dates']);

        $baris = $this->tahunan($pegawai);
        $this->assertSame([24, 24, 0, 0, 100], [$baris['hari_kerja'], $baris['hadir'], $baris['izin'], $baris['alfa'], $baris['skor']]);
    }

    public function test_hari_minggu_yang_kurang_tetap_menyisakan_alfa()
    {
        $pegawai = $this->makePegawai(true);
        $this->masuk($pegawai, [...self::SENIN, '2026-02-15', '2026-02-22']);

        $this->assertSame(2, $this->bulanan($pegawai)['alfa']);
        $this->assertCount(2, $this->bulanan($pegawai)['alpha_dates']);
        $this->assertSame([22, 2], [$this->tahunan($pegawai)['hadir'], $this->tahunan($pegawai)['alfa']]);
    }

    public function test_hadir_tidak_melebihi_target()
    {
        $pegawai = $this->makePegawai(true);
        $this->masuk($pegawai);

        $baris = $this->tahunan($pegawai);
        $this->assertSame([24, 24, 0], [$baris['hari_kerja'], $baris['hadir'], $baris['alfa']]);
    }

    public function test_shift_tujuh_hari_yang_terdaftar_juga_bertarget_senin_sabtu()
    {
        $pegawai = $this->makePegawai(true, true);
        $this->masuk($pegawai, self::SENIN);

        $this->assertSame(0, $this->bulanan($pegawai)['alfa']);
        $this->assertSame(24, $this->tahunan($pegawai)['hari_kerja']);
    }

    public function test_divisi_senin_sabtu_tidak_berubah()
    {
        $pegawai = $this->makePegawai(false);
        $this->masuk($pegawai, self::SENIN);

        $this->assertSame(4, $this->bulanan($pegawai)['alfa']);
        $this->assertSame([20, 4], [$this->tahunan($pegawai)['hadir'], $this->tahunan($pegawai)['alfa']]);
    }

    public function test_terlambat_di_hari_minggu_ikut_dihitung()
    {
        $pegawai = $this->makePegawai(true);
        $this->masuk($pegawai, [...self::SENIN, '2026-02-08']);
        $this->absen($pegawai, '2026-02-08', 'Terlambat');

        $this->assertSame(1, $this->tahunan($pegawai)['terlambat']);
    }

    public function test_cuti_di_hari_minggu_bukan_pengganti()
    {
        $pegawai = $this->makePegawai(true);
        $this->masuk($pegawai, ['2026-02-02', '2026-02-08']);
        $this->absen($pegawai, '2026-02-08', 'Cuti');

        $this->assertSame(0, $this->bulanan($pegawai)['alfa']);
        // Minggu 1, 15, 22 dikerjakan, jadi Senin 02 tergantikan; cuti Minggu 08 tidak dihitung
        $this->assertSame(0, $this->tahunan($pegawai)['izin']);
    }

    public function test_pengganti_tidak_terpakai_untuk_tanggal_sebelum_pegawai_aktif()
    {
        $pegawai = $this->makePegawai(true);
        $this->masuk($pegawai, ['2026-02-16', '2026-02-23'], '2026-02-10');

        $baris = $this->tahunan($pegawai);
        $this->assertSame([17, 17, 0], [$baris['hari_kerja'], $baris['hadir'], $baris['alfa']]);
    }

    public function test_periode_bulan_tampil_di_rekap_tahunan()
    {
        $pegawai = $this->makePegawai(true);
        $this->absen($pegawai, '2026-01-29');
        $this->masuk($pegawai);

        $this->assertSame('Januari - Februari 2026', $this->tahunan($pegawai)['periode']);

        $this->withoutMiddleware([CheckPermission::class, CheckPegawaiStatus::class])
            ->actingAs($pegawai->user)
            ->get(route('absensi.rekap-tahunan', ['tahun' => 2026]))
            ->assertOk()
            ->assertSee('Periode data: Januari - Februari 2026');
    }

    public function test_bulan_tanpa_absen_sama_sekali_tidak_error()
    {
        $pegawai = $this->makePegawai(true);

        $this->assertSame(24, $this->bulanan($pegawai)['alfa']);
        $this->assertSame([], $this->bulanan($pegawai)['hari_pengganti']);
    }
}
