<?php

namespace Tests\Feature;

use App\Models\Divisi;
use App\Models\HariLibur;
use App\Models\Kantor;
use App\Models\Pegawai;
use App\Models\Role;
use App\Models\Shift;
use App\Models\User;
use App\Services\AbsensiService;
use App\Services\TelegramService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class HariLiburDivisiTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = '-5.147665';

    private const LNG = '119.432732';

    private Divisi $divisiA;

    private Divisi $divisiB;

    private Pegawai $pegawaiA;

    private Pegawai $pegawaiB;

    private Shift $shiftA;

    private Shift $shiftB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00'));

        $telegram = Mockery::mock(TelegramService::class);
        foreach (['notify', 'notifyAbsenMasuk', 'notifyAbsenPulang', 'notifyIzinCreated', 'notifyIzinStatus', 'notifyDeliveryCompleted'] as $method) {
            $telegram->shouldReceive($method)->andReturnNull()->byDefault();
        }
        $this->app->instance(TelegramService::class, $telegram);
        config(['services.telegram.backup_chat_id' => '']);

        $role = Role::firstOrCreate(['slug' => 'pegawai'], ['name' => 'Pegawai']);
        $kantor = Kantor::create([
            'nama' => 'Kantor Pusat',
            'titik_lokasi' => self::LAT.','.self::LNG,
            'radius_meter' => 100,
            'is_aktif' => true,
        ]);

        $this->divisiA = Divisi::create(['nama' => 'Divisi A', 'is_aktif' => true]);
        $this->divisiB = Divisi::create(['nama' => 'Divisi B', 'is_aktif' => true]);

        $this->shiftA = $this->makeShift($this->divisiA);
        $this->shiftB = $this->makeShift($this->divisiB);
        $this->pegawaiA = $this->makePegawai($role, $this->divisiA, $this->shiftA, $kantor, 'Pegawai A');
        $this->pegawaiB = $this->makePegawai($role, $this->divisiB, $this->shiftB, $kantor, 'Pegawai B');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeShift(Divisi $divisi): Shift
    {
        return Shift::create([
            'divisi_id' => $divisi->id,
            'nama' => 'Reguler',
            'jam_masuk' => '10:00:00',
            'jam_pulang' => '18:00:00',
            'is_aktif' => true,
            'ikut_libur' => true,
            'hari_kerja' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'is_cross_day' => false,
        ]);
    }

    private function makePegawai(Role $role, Divisi $divisi, Shift $shift, Kantor $kantor, string $nama): Pegawai
    {
        return Pegawai::create([
            'user_id' => User::factory()->create(['role_id' => $role->id])->id,
            'divisi_id' => $divisi->id,
            'kantor_id' => $kantor->id,
            'shift_id' => $shift->id,
            'nama_lengkap' => $nama,
            'gender' => 'L',
            'status_aktif' => true,
        ]);
    }

    private function makeLibur(string $nama, bool $semuaDivisi, array $divisiIds = []): HariLibur
    {
        return HariLibur::create([
            'tanggal' => '2026-12-25',
            'nama' => $nama,
            'is_nasional' => true,
            'is_cuti_bersama' => false,
            'is_all_divisi' => $semuaDivisi,
            'divisi_ids' => $divisiIds,
        ]);
    }

    private function absenData(Shift $shift): array
    {
        return [
            'shift_id' => $shift->id,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'device' => 'PHPUnit',
        ];
    }

    private function absenMasuk(Pegawai $pegawai, Shift $shift): void
    {
        $this->app->make(AbsensiService::class)->absenMasuk($pegawai, $this->absenData($shift));
    }

    public function test_dashboard_divisi_di_luar_libur_tidak_melihat_status_libur(): void
    {
        $this->makeLibur('Libur Khusus B', false, [$this->divisiB->id]);

        $response = $this->actingAs($this->pegawaiA->user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('Libur Nasional');
        $response->assertDontSee('btn-danger">Libur<', false);
    }

    public function test_dashboard_divisi_yang_dipilih_melihat_status_libur(): void
    {
        $this->makeLibur('Libur Khusus B', false, [$this->divisiB->id]);

        $response = $this->actingAs($this->pegawaiB->user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('Libur Nasional');
    }

    public function test_absen_masuk_divisi_di_luar_libur_tidak_ditolak_karena_libur(): void
    {
        $this->makeLibur('Libur Khusus B', false, [$this->divisiB->id]);

        try {
            $this->absenMasuk($this->pegawaiA, $this->shiftA);
        } catch (\Exception $e) {
            $this->assertStringNotContainsString('Hari ini libur', $e->getMessage());
        }

        $this->assertTrue(true);
    }

    public function test_absen_masuk_divisi_yang_dipilih_ditolak_karena_libur(): void
    {
        $this->makeLibur('Libur Khusus B', false, [$this->divisiB->id]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Hari ini libur');

        $this->absenMasuk($this->pegawaiB, $this->shiftB);
    }
}
