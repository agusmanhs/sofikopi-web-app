<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPegawaiStatus;
use App\Http\Middleware\CheckPermission;
use App\Models\Divisi;
use App\Models\Pegawai;
use App\Models\User;
use App\Services\PegawaiService;
use App\Services\RekapTahunanService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class RekapKecualiPegawaiTest extends TestCase
{
    use RefreshDatabase;

    private Pegawai $asli;

    private Pegawai $testing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SettingSeeder::class);
        $this->asli = $this->makePegawai('Pegawai Asli');
        $this->testing = $this->makePegawai('Coba Absensi');
        $this->withoutMiddleware([CheckPermission::class, CheckPegawaiStatus::class])->actingAs($this->asli->user);
    }

    protected function makePegawai(string $nama): Pegawai
    {
        return Pegawai::create([
            'user_id' => User::factory()->create()->id,
            'divisi_id' => Divisi::firstOrCreate(['nama' => 'Store'], ['is_aktif' => true])->id,
            'nama_lengkap' => $nama,
            'gender' => 'L',
            'status_aktif' => true,
        ]);
    }

    public function test_service_mengeluarkan_pegawai_yang_dipilih()
    {
        $bulan = (int) now()->month;
        $tahun = (int) now()->year;
        $kecuali = [$this->testing->id];
        $service = app(PegawaiService::class);

        $this->assertSame([$this->asli->id], app(RekapTahunanService::class)->rekap($tahun, $kecuali)->pluck('pegawai_id')->all());
        $this->assertSame([$this->asli->id], $service->rekapAll($bulan, $tahun, $kecuali)->pluck('id')->all());
        $this->assertSame([$this->asli->id], $service->rekapPaginate($bulan, $tahun, 100, $kecuali)->pluck('id')->all());
        $this->assertCount(2, $service->rekapAll($bulan, $tahun));
    }

    public function test_halaman_rekap_tahunan_dan_bulanan_menerapkan_pilihan()
    {
        foreach (['absensi.rekap-tahunan' => 'rekap', 'absensi.rekap' => 'data'] as $route => $variabel) {
            $response = $this->get(route($route, ['kecuali' => [$this->testing->id]]))->assertOk();

            $this->assertCount(1, $response->viewData($variabel));
            // nama tetap ada di daftar pilihan agar bisa dicentang ulang
            $response->assertSee('name="kecuali[]"', false)->assertSee('Coba Absensi');
        }
    }

    public function test_tombol_export_tahunan_mengirim_form_beserta_pilihan()
    {
        $this->get(route('absensi.rekap-tahunan'))
            ->assertSee('formaction="'.route('absensi.rekap-tahunan.export').'"', false);
    }

    public function test_ketiga_export_menerapkan_pilihan()
    {
        Excel::fake();
        $query = ['bulan' => 1, 'tahun' => 2026, 'kecuali' => [$this->testing->id]];

        foreach (['absensi.rekap.export', 'absensi.rekap.export-pegawai', 'absensi.rekap-tahunan.export'] as $route) {
            $this->get(route($route, $query))->assertOk();
        }

        Excel::assertDownloaded('Rekap_Absensi_1_2026.xlsx', fn ($export) => ! str_contains($export->view()->render(), 'Coba Absensi'));
        Excel::assertDownloaded('Rekap_Absensi_Per_Pegawai_1_2026.xlsx', fn ($export) => count($export->sheets()) === 1);
        Excel::assertDownloaded('Rekap_Tahunan_Presensi_2026.xlsx', fn ($export) => ! str_contains($export->sheets()[0]->view()->render(), 'Coba Absensi'));
    }
}
