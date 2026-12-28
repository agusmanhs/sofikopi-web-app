<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPegawaiStatus;
use App\Http\Middleware\CheckPermission;
use App\Models\Divisi;
use App\Models\Izin;
use App\Models\JenisIzin;
use App\Models\Kantor;
use App\Models\Pegawai;
use App\Models\User;
use App\Services\IzinService;
use App\Services\TelegramService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class KuotaCutiTahunanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-14 12:00:00');

        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('notifyIzinCreated')->andReturnNull();
        $telegram->shouldReceive('notifyIzinStatus')->andReturnNull();
        $this->app->instance(TelegramService::class, $telegram);

        $this->seed(SettingSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function makePegawai(): Pegawai
    {
        $divisi = Divisi::create(['nama' => 'Divisi '.uniqid(), 'is_aktif' => true]);
        $kantor = Kantor::firstOrCreate(
            ['nama' => 'Kantor Pusat'],
            ['titik_lokasi' => '-5.147665,119.432732', 'radius_meter' => 100, 'is_aktif' => true]
        );

        return Pegawai::create([
            'user_id' => User::factory()->create()->id,
            'divisi_id' => $divisi->id,
            'kantor_id' => $kantor->id,
            'nama_lengkap' => 'Pegawai Uji',
            'gender' => 'L',
            'status_aktif' => true,
        ]);
    }

    protected function cuti(?int $kuota = 12): JenisIzin
    {
        return JenisIzin::create([
            'nama' => 'Cuti Tahunan',
            'kode' => 'cuti',
            'butuh_surat' => false,
            'max_hari' => 12,
            'kuota_tahunan' => $kuota,
            'is_aktif' => true,
        ]);
    }

    protected function riwayat(Pegawai $pegawai, JenisIzin $jenis, string $mulai, string $selesai, string $status = Izin::STATUS_APPROVED): Izin
    {
        return Izin::create([
            'pegawai_id' => $pegawai->id,
            'jenis_izin_id' => $jenis->id,
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'alasan' => 'Riwayat',
            'status_approval' => $status,
        ]);
    }

    protected function ajukan(Pegawai $pegawai, JenisIzin $jenis, string $mulai, string $selesai): Izin
    {
        return app(IzinService::class)->ajukanIzin($pegawai->id, [
            'jenis_izin_id' => $jenis->id,
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'alasan' => 'Alasan pengujian',
        ]);
    }

    public function test_pengajuan_yang_membuat_total_melebihi_kuota_ditolak()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-11');

        $this->expectExceptionMessage('tinggal 2 hari');

        $this->ajukan($pegawai, $cuti, '2026-11-02', '2026-11-04');
    }

    public function test_pengajuan_pas_menghabiskan_kuota_diterima()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-11');

        $this->assertNotNull($this->ajukan($pegawai, $cuti, '2026-11-02', '2026-11-03')->id);
    }

    public function test_pengajuan_pending_ikut_dihitung()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-11-02', '2026-11-13', Izin::STATUS_PENDING);

        $this->expectExceptionMessage('tinggal 0 hari');

        $this->ajukan($pegawai, $cuti, '2026-12-01', '2026-12-01');
    }

    public function test_pengajuan_ditolak_tidak_dihitung()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-13', Izin::STATUS_REJECTED);

        $this->assertNotNull($this->ajukan($pegawai, $cuti, '2026-11-02', '2026-11-13')->id);
    }

    public function test_kuota_dihitung_per_tahun_kalender()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-13');

        $this->assertNotNull($this->ajukan($pegawai, $cuti, '2027-01-04', '2027-01-15')->id);
    }

    public function test_riwayat_lintas_tahun_hanya_dihitung_bagian_tahunnya()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2025-12-29', '2026-01-02');

        $this->assertSame(10, app(IzinService::class)->sisaKuota($pegawai->id, $cuti, 2026));
    }

    public function test_pengajuan_lintas_tahun_dicek_di_kedua_tahun()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2027-03-01', '2027-03-11');

        $this->expectExceptionMessage('tahun 2027');

        $this->ajukan($pegawai, $cuti, '2026-12-30', '2027-01-02');
    }

    public function test_kuota_pegawai_lain_dan_jenis_lain_tidak_ikut_dihitung()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $lain = JenisIzin::create(['nama' => 'Cuti Melahirkan', 'kode' => 'melahirkan', 'is_aktif' => true]);
        $this->riwayat($this->makePegawai(), $cuti, '2026-03-02', '2026-03-13');
        $this->riwayat($pegawai, $lain, '2026-04-01', '2026-04-30');

        $this->assertNotNull($this->ajukan($pegawai, $cuti, '2026-11-02', '2026-11-13')->id);
    }

    public function test_jenis_tanpa_kuota_tidak_dibatasi()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti(null);
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-13');

        $this->assertNotNull($this->ajukan($pegawai, $cuti, '2026-11-02', '2026-11-13')->id);
        $this->assertNull(app(IzinService::class)->sisaKuota($pegawai->id, $cuti, 2026));
    }

    public function test_approve_ditolak_bila_melampaui_kuota()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-13');
        $pending = $this->riwayat($pegawai, $cuti, '2026-11-02', '2026-11-02', Izin::STATUS_PENDING);

        try {
            app(IzinService::class)->approveIzin($pending->id);
            $this->fail('Approve seharusnya ditolak.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('tinggal 0 hari', $e->getMessage());
        }

        $this->assertSame(Izin::STATUS_PENDING, $pending->fresh()->status_approval);
    }

    public function test_approve_tidak_terhalang_pengajuan_pending_lain()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $pertama = $this->riwayat($pegawai, $cuti, '2026-11-02', '2026-11-09', Izin::STATUS_PENDING);
        $this->riwayat($pegawai, $cuti, '2026-12-01', '2026-12-08', Izin::STATUS_PENDING);

        $hasil = app(IzinService::class)->approveIzin($pertama->id);

        $this->assertSame(Izin::STATUS_APPROVED, $hasil->status_approval);
    }

    public function test_migrasi_mengisi_kuota_12_untuk_cuti_tahunan_yang_sudah_ada()
    {
        $cuti = $this->cuti(null);
        $lain = JenisIzin::create(['nama' => 'Izin Pribadi', 'kode' => 'izin pribadi', 'is_aktif' => true]);
        $migrasi = require database_path('migrations/2026_12_19_000001_add_kuota_tahunan_to_jenis_izins_table.php');

        $migrasi->down();
        $migrasi->up();

        $this->assertSame(12, $cuti->fresh()->kuota_tahunan);
        $this->assertNull($lain->fresh()->kuota_tahunan);
    }

    public function test_form_pengajuan_menampilkan_sisa_kuota()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-11');

        $this->withoutMiddleware([CheckPermission::class, CheckPegawaiStatus::class])
            ->actingAs($pegawai->user)
            ->get(route('izin.create'))
            ->assertOk()
            ->assertSee('sisa 2026: 2 dari 12 hari');
    }

    public function test_halaman_approval_menampilkan_sisa_kuota()
    {
        $pegawai = $this->makePegawai();
        $cuti = $this->cuti();
        $this->riwayat($pegawai, $cuti, '2026-03-02', '2026-03-11');
        $this->riwayat($pegawai, $cuti, '2026-11-02', '2026-11-02', Izin::STATUS_PENDING);

        $this->withoutMiddleware([CheckPermission::class, CheckPegawaiStatus::class])
            ->actingAs($pegawai->user)
            ->get(route('izin.admin.pending'))
            ->assertOk()
            ->assertSee('Sisa kuota 2026: 2 dari 12 hari');
    }

    public function test_admin_bisa_menyimpan_kuota_tahunan_jenis_izin()
    {
        $cuti = $this->cuti();

        $this->withoutMiddleware([CheckPermission::class, CheckPegawaiStatus::class])
            ->actingAs($this->makePegawai()->user)
            ->put(route('jenis-izin.update', $cuti->id), [
                'nama' => 'Cuti Tahunan',
                'kode' => 'cuti',
                'max_hari' => 12,
                'kuota_tahunan' => 15,
                'is_aktif' => 1,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(15, $cuti->fresh()->kuota_tahunan);
    }
}
