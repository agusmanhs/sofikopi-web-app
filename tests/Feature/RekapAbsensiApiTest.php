<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\Divisi;
use App\Models\Menu;
use App\Models\Pegawai;
use App\Models\Role;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hari ini Sabtu 10 Oktober 2026. Hari kerja 1-10 Oktober tanpa Minggu (tgl 4) = 9 hari.
 */
class RekapAbsensiApiTest extends TestCase
{
    use RefreshDatabase;

    private Pegawai $pegawai;

    private User $hrd;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 07:00:00');
        $this->seed(SettingSeeder::class);

        $divisi = Divisi::create(['nama' => 'Store', 'is_aktif' => true]);
        $shift = Shift::create([
            'divisi_id' => $divisi->id, 'nama' => 'Pagi', 'jam_masuk' => '08:00:00', 'jam_pulang' => '16:00:00',
            'is_aktif' => true, 'ikut_libur' => true, 'is_cross_day' => false,
            'hari_kerja' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
        ]);
        $this->pegawai = Pegawai::create([
            'user_id' => User::factory()->create()->id, 'divisi_id' => $divisi->id, 'shift_id' => $shift->id,
            'nama_lengkap' => 'Budi Santoso', 'gender' => 'L', 'status_aktif' => true,
        ]);

        // 1 tepat waktu, 2 terlambat, 3 izin, 5 lupa absen pulang (alpha), sisanya kosong (alpha)
        foreach ([
            ['2026-10-01', 'Tepat Waktu', '08:00:00', '16:00:00'],
            ['2026-10-02', 'Terlambat', '08:30:00', '16:00:00'],
            ['2026-10-03', 'Izin', null, null],
            ['2026-10-05', 'Tepat Waktu', '08:00:00', null],
        ] as [$tanggal, $status, $masuk, $pulang]) {
            Absensi::create([
                'pegawai_id' => $this->pegawai->id, 'shift_id' => $shift->id, 'tanggal' => $tanggal,
                'status' => $status, 'jam_masuk' => $masuk, 'jam_pulang' => $pulang,
            ]);
        }

        $menu = Menu::firstOrCreate(['slug' => 'absensi.rekap'], [
            'name' => 'Rekap', 'path' => '/absensi/rekap', 'order_no' => 1, 'is_active' => true,
        ]);
        $role = Role::create(['name' => 'HRD', 'slug' => 'hrd-uji']);
        $role->menus()->attach($menu->id, [
            'can_create' => false, 'can_read' => true, 'can_update' => false, 'can_delete' => false,
        ]);
        $this->hrd = User::factory()->create(['role_id' => $role->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_tanpa_hak_rekap_ditolak(): void
    {
        $this->getJson('/api/absensi/rekap')->assertUnauthorized();

        $this->actingAs($this->pegawai->user, 'sanctum');
        $this->getJson('/api/absensi/rekap')->assertForbidden();
        $this->getJson("/api/absensi/rekap/{$this->pegawai->id}")->assertForbidden();
    }

    public function test_ringkasan_sama_dengan_halaman_web(): void
    {
        $this->actingAs($this->hrd, 'sanctum');
        $baris = $this->getJson('/api/absensi/rekap?bulan=10&tahun=2026')
            ->assertOk()->assertJsonCount(1, 'data.pegawai')->json('data.pegawai.0');

        $this->assertSame(
            ['Budi Santoso', 2, 1, 1, 5, 9],
            [$baris['nama'], $baris['hadir'], $baris['terlambat'], $baris['izin'], $baris['alfa'], $baris['total_hari_kerja']]
        );
        $this->assertEquals(44.4, $baris['persentase']);

        $web = $this->actingAs($this->hrd)->get(route('absensi.rekap', ['bulan' => 10, 'tahun' => 2026]))->assertOk();
        $pegawaiWeb = $web->viewData('data')->first();
        foreach (['hadir', 'terlambat', 'izin', 'alfa', 'total_hari_kerja'] as $kolom) {
            $this->assertSame($pegawaiWeb->statistik[$kolom], $baris[$kolom], $kolom);
        }
        $this->assertSame((int) $pegawaiWeb->absensis->sum('durasi_kerja_menit'), $baris['total_menit_kerja']);
        $web->assertSee('44.4%');
    }

    public function test_rincian_harian_memuat_semua_hari_alpha(): void
    {
        $this->actingAs($this->hrd, 'sanctum');
        $data = $this->getJson("/api/absensi/rekap/{$this->pegawai->id}?bulan=10&tahun=2026")->assertOk()->json('data');

        $harian = collect($data['harian']);
        $this->assertSame(
            ['2026-10-09', '2026-10-08', '2026-10-07', '2026-10-06', '2026-10-05', '2026-10-03', '2026-10-02', '2026-10-01'],
            $harian->pluck('tanggal')->all()
        );
        $this->assertSame($data['pegawai']['alfa'], $harian->where('dihitung_alpha', true)->count());
        $this->assertSame(['Tepat Waktu', '08:00', null, true], array_values(collect($harian->firstWhere('tanggal', '2026-10-05'))
            ->only(['status', 'jam_masuk', 'jam_pulang', 'dihitung_alpha'])->all()));
        $this->assertSame('Alpha', $harian->firstWhere('tanggal', '2026-10-06')['status']);
    }

    public function test_input_tidak_valid_dan_pegawai_tidak_ada(): void
    {
        $this->actingAs($this->hrd, 'sanctum');

        $this->getJson('/api/absensi/rekap?bulan=13')->assertUnprocessable();
        $this->getJson('/api/absensi/rekap/999999')->assertNotFound();
    }

    public function test_jumlah_query_tidak_bertambah_per_pegawai(): void
    {
        $this->actingAs($this->hrd, 'sanctum');
        $hitung = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/absensi/rekap?bulan=10&tahun=2026')->assertOk();

            return count(DB::getQueryLog());
        };

        $hitung(); // panaskan cache
        $satu = $hitung();
        for ($i = 0; $i < 10; $i++) {
            Pegawai::create([
                'user_id' => User::factory()->create()->id, 'divisi_id' => $this->pegawai->divisi_id,
                'shift_id' => $this->pegawai->shift_id, 'nama_lengkap' => "Pegawai $i", 'gender' => 'P', 'status_aktif' => true,
            ]);
        }

        $this->assertLessThanOrEqual($satu + 1, $hitung());
    }
}
