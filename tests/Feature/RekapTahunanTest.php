<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPegawaiStatus;
use App\Http\Middleware\CheckPermission;
use App\Models\Absensi;
use App\Models\Divisi;
use App\Models\Kantor;
use App\Models\Pegawai;
use App\Models\User;
use App\Services\RekapTahunanService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RekapTahunanTest extends TestCase
{
    use RefreshDatabase;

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

    protected function makePegawai(string $nama = 'Pegawai Uji', bool $aktif = true): Pegawai
    {
        $divisi = Divisi::firstOrCreate(['nama' => 'Roastery'], ['is_aktif' => true]);
        $kantor = Kantor::firstOrCreate(
            ['nama' => 'Kantor Pusat'],
            ['titik_lokasi' => '-5.147665,119.432732', 'radius_meter' => 100, 'is_aktif' => true]
        );

        return Pegawai::create([
            'user_id' => User::factory()->create()->id,
            'divisi_id' => $divisi->id,
            'kantor_id' => $kantor->id,
            'nama_lengkap' => $nama,
            'jabatan' => 'Head Roastery',
            'gender' => 'L',
            'status_aktif' => $aktif,
        ]);
    }

    protected function absen(Pegawai $pegawai, string $tanggal, string $status = 'Tepat Waktu', bool $pulang = true): void
    {
        $hadir = in_array($status, ['Tepat Waktu', 'Terlambat']);

        Absensi::create([
            'pegawai_id' => $pegawai->id,
            'tanggal' => $tanggal,
            'status' => $status,
            'jam_masuk' => $hadir ? '09:00:00' : null,
            'jam_pulang' => $hadir && $pulang ? '17:00:00' : null,
        ]);
    }

    protected function hadirRentang(Pegawai $pegawai, string $dari, string $sampai, array $kecuali = []): void
    {
        for ($hari = Carbon::parse($dari); $hari->lte(Carbon::parse($sampai)); $hari->addDay()) {
            if (! $hari->isSunday() && ! in_array($hari->toDateString(), $kecuali)) {
                $this->absen($pegawai, $hari->toDateString());
            }
        }
    }

    protected function baris(Pegawai $pegawai, int $tahun = 2026): array
    {
        return app(RekapTahunanService::class)->rekap($tahun)->firstWhere('pegawai_id', $pegawai->id);
    }

    public static function contohStakeholder(): array
    {
        return [
            'Ishaq' => [15, 2, 60, 80, 62, 'Perlu Pembinaan'],
            'Hardinal' => [24, 0, 96, 100, 96, 'Sangat Baik'],
            'Rachmat' => [25, 0, 100, 100, 100, 'Sangat Baik'],
            'Achmad' => [19, 13, 76, 10, 69, 'Perlu Pembinaan'],
            'Adzan' => [12, 7, 48, 30, 46, 'Perlu Pembinaan'],
        ];
    }

    #[DataProvider('contohStakeholder')]
    public function test_rumus_sama_dengan_contoh($hadir, $telat, $kehadiran, $tepatWaktu, $skor, $predikat)
    {
        $nilai = RekapTahunanService::nilaiBulan(25, $hadir, $telat);

        $this->assertEqualsWithDelta($kehadiran, $nilai['kehadiran'], 0.001);
        $this->assertEqualsWithDelta($tepatWaktu, $nilai['tepat_waktu'], 0.001);
        $this->assertSame($skor, (int) round($nilai['skor']));
        $this->assertSame($predikat, RekapTahunanService::predikat((int) round($nilai['skor'])));
    }

    public function test_batas_predikat()
    {
        $this->assertSame('Sangat Baik', RekapTahunanService::predikat(90));
        $this->assertSame('Baik', RekapTahunanService::predikat(89));
        $this->assertSame('Baik', RekapTahunanService::predikat(75));
        $this->assertSame('Perlu Pembinaan', RekapTahunanService::predikat(74));
    }

    public function test_rata_rata_bulanan_dihitung_sejak_absen_pertama()
    {
        $pegawai = $this->makePegawai();
        $this->hadirRentang($pegawai, '2026-01-28', '2026-01-31');
        // Februari: 24 hari kerja, 1 cuti (09), 1 alfa (10), 1 terlambat (11)
        $this->hadirRentang($pegawai, '2026-02-01', '2026-02-28', ['2026-02-09', '2026-02-10', '2026-02-11']);
        $this->absen($pegawai, '2026-02-08', 'Cuti'); // Minggu, tidak dihitung
        $this->absen($pegawai, '2026-02-09', 'Cuti');
        $this->absen($pegawai, '2026-02-11', 'Terlambat');
        $this->absen($pegawai, '2026-03-02', 'Terlambat'); // belum terjadi, tidak dihitung

        $baris = $this->baris($pegawai);

        $this->assertSame(28, $baris['hari_kerja']);
        $this->assertSame(26, $baris['hadir']);
        $this->assertSame(1, $baris['terlambat']);
        $this->assertSame([0, 0, 1], [$baris['izin'], $baris['sakit'], $baris['cuti']]);
        $this->assertSame(1, $baris['alfa']);
        $this->assertSame(96, $baris['nilai_kehadiran']);
        $this->assertSame(95, $baris['nilai_tepat_waktu']);
        $this->assertSame(96, $baris['skor']);
        $this->assertSame('Sangat Baik', $baris['predikat']);
        $this->assertSame([1, 2], array_column($baris['bulanan'], 'bulan'));
    }

    public function test_izin_sakit_dan_cuti_dihitung_di_kolom_terpisah()
    {
        $pegawai = $this->makePegawai();
        $this->hadirRentang($pegawai, '2026-02-02', '2026-02-28', ['2026-02-09', '2026-02-10', '2026-02-11', '2026-02-12', '2026-02-13', '2026-02-16']);
        $this->absen($pegawai, '2026-02-09', 'Izin');
        $this->absen($pegawai, '2026-02-10', 'Sakit');
        $this->absen($pegawai, '2026-02-11', 'Sakit');
        foreach (['2026-02-12', '2026-02-13', '2026-02-16'] as $tanggal) {
            $this->absen($pegawai, $tanggal, 'Cuti');
        }

        $baris = $this->baris($pegawai);

        $this->assertSame([1, 2, 3, 0], [$baris['izin'], $baris['sakit'], $baris['cuti'], $baris['alfa']]);
        $this->assertSame([1, 2, 3], [$baris['bulanan'][0]['izin'], $baris['bulanan'][0]['sakit'], $baris['bulanan'][0]['cuti']]);
        $this->assertSame($baris['hari_kerja'] - 6, $baris['hadir']);
    }

    public function test_absen_masuk_tanpa_pulang_dihitung_alfa()
    {
        $pegawai = $this->makePegawai();
        $this->hadirRentang($pegawai, '2026-02-02', '2026-02-28', ['2026-02-03']);
        $this->absen($pegawai, '2026-02-03', 'Tepat Waktu', false);

        $this->assertSame(1, $this->baris($pegawai)['alfa']);
    }

    public function test_pegawai_belum_pernah_absen_tanpa_nilai_dan_nonaktif_tidak_tampil()
    {
        $baru = $this->makePegawai('Belum Absen');
        $nonaktif = $this->makePegawai('Nonaktif', false);

        $rekap = app(RekapTahunanService::class)->rekap(2026);

        $this->assertNull($rekap->firstWhere('pegawai_id', $baru->id)['skor']);
        $this->assertNull($rekap->firstWhere('pegawai_id', $nonaktif->id));
    }

    public function test_tahun_sebelum_pegawai_aktif_tanpa_nilai()
    {
        $pegawai = $this->makePegawai();
        $this->hadirRentang($pegawai, '2026-01-28', '2026-01-31');

        $this->assertNull($this->baris($pegawai, 2025)['skor']);
    }

    public function test_halaman_export_dan_tombol_di_rekap_bulanan()
    {
        $pegawai = $this->makePegawai();
        $this->hadirRentang($pegawai, '2026-01-28', '2026-01-31');
        $this->withoutMiddleware([CheckPermission::class, CheckPegawaiStatus::class])->actingAs($pegawai->user);

        $this->get(route('absensi.rekap-tahunan', ['tahun' => 2026]))
            ->assertOk()
            ->assertSeeInOrder(['REKAP PRESENSI', 'PERIODE', 'NAMA KARYAWAN', 'DIVISI', 'JABATAN', 'PREDIKAT'])
            ->assertSee('Head Roastery')
            ->assertSee('KETERANGAN');

        $this->get(route('absensi.rekap-tahunan.export', ['tahun' => 2026]))
            ->assertOk()
            ->assertDownload('Rekap_Tahunan_Presensi_2026.xlsx');

        $this->get(route('absensi.rekap'))
            ->assertOk()
            ->assertSee(route('absensi.rekap-tahunan'), false);
    }
}
