<?php

namespace Tests\Feature;

use App\Models\Divisi;
use App\Models\Izin;
use App\Models\JenisIzin;
use App\Models\Kantor;
use App\Models\Pegawai;
use App\Models\Role;
use App\Models\User;
use App\Services\TelegramService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SisaCutiTest extends TestCase
{
    use RefreshDatabase;

    private Pegawai $pegawai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Carbon::setTestNow('2026-10-14 12:00:00');

        $telegram = Mockery::mock(TelegramService::class);
        $this->app->instance(TelegramService::class, $telegram);

        $this->seed(SettingSeeder::class);

        $role = Role::firstOrCreate(['slug' => 'pegawai'], ['name' => 'Pegawai']);
        $divisi = Divisi::create(['nama' => 'Divisi Uji', 'is_aktif' => true]);
        $kantor = Kantor::create([
            'nama' => 'Kantor Pusat',
            'titik_lokasi' => '-5.147665,119.432732',
            'radius_meter' => 100,
            'is_aktif' => true,
        ]);

        $this->pegawai = Pegawai::create([
            'user_id' => User::factory()->create(['role_id' => $role->id])->id,
            'divisi_id' => $divisi->id,
            'kantor_id' => $kantor->id,
            'nama_lengkap' => 'Pegawai Uji',
            'gender' => 'L',
            'status_aktif' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function cuti(?int $kuota = 12): JenisIzin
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

    private function riwayat(JenisIzin $jenis, string $mulai, string $selesai, string $status): void
    {
        Izin::create([
            'pegawai_id' => $this->pegawai->id,
            'jenis_izin_id' => $jenis->id,
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'alasan' => 'Uji',
            'status_approval' => $status,
        ]);
    }

    public function test_dashboard_menampilkan_sisa_cuti_dan_hari_menunggu(): void
    {
        $cuti = $this->cuti();
        $this->riwayat($cuti, '2026-03-01', '2026-03-03', Izin::STATUS_APPROVED);
        $this->riwayat($cuti, '2026-11-01', '2026-11-02', Izin::STATUS_PENDING);
        $this->riwayat($cuti, '2026-05-01', '2026-05-04', Izin::STATUS_REJECTED);

        $response = $this->actingAs($this->pegawai->user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSeeText('Sisa cuti 2026: 7 dari 12 hari');
        $response->assertSeeText('2 menunggu');
        $response->assertSee(route('izin.create'));
    }

    public function test_dashboard_tanpa_pengajuan_menunggu_tidak_menyebut_menunggu(): void
    {
        $this->cuti();

        $response = $this->actingAs($this->pegawai->user)->get(route('dashboard'));

        $response->assertSeeText('Sisa cuti 2026: 12 dari 12 hari');
        $response->assertDontSeeText('menunggu');
    }

    public function test_dashboard_menyembunyikan_label_bila_cuti_tidak_berkuota(): void
    {
        $this->cuti(null);

        $response = $this->actingAs($this->pegawai->user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSeeText('Sisa cuti');
    }

    public function test_api_memakai_hitungan_yang_sama_dengan_web(): void
    {
        $cuti = $this->cuti(10);
        $this->riwayat($cuti, '2025-12-30', '2026-01-02', Izin::STATUS_APPROVED);
        $this->riwayat($cuti, '2026-11-01', '2026-11-02', Izin::STATUS_PENDING);

        Sanctum::actingAs($this->pegawai->user);
        $response = $this->getJson('/api/absensi/statistik');

        $response->assertOk();
        $response->assertJsonPath('data.kuota_cuti', 10);
        $response->assertJsonPath('data.cuti_terpakai', 4);
        $response->assertJsonPath('data.sisa_cuti', 6);
    }

    public function test_api_mengirim_null_bila_cuti_tidak_berkuota(): void
    {
        $this->cuti(null);

        Sanctum::actingAs($this->pegawai->user);
        $response = $this->getJson('/api/absensi/statistik');

        $response->assertOk();
        $response->assertJsonPath('data.kuota_cuti', null);
        $response->assertJsonPath('data.sisa_cuti', null);
    }
}
