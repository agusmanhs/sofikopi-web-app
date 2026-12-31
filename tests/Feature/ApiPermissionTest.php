<?php

namespace Tests\Feature;

use App\Models\Divisi;
use App\Models\Izin;
use App\Models\JenisIzin;
use App\Models\Kantor;
use App\Models\Menu;
use App\Models\Pegawai;
use App\Models\Role;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ApiPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('notifyIzinStatus')->andReturnNull();
        $this->app->instance(TelegramService::class, $telegram);
    }

    /** @param array<string, array<string, bool>> $menus slug => kolom pivot */
    private function makeUser(string $roleSlug, array $menus = []): User
    {
        $role = Role::firstOrCreate(['slug' => $roleSlug], ['name' => $roleSlug]);

        foreach ($menus as $slug => $pivot) {
            $menu = Menu::firstOrCreate(['slug' => $slug], [
                'name' => $slug, 'path' => '/'.$slug, 'order_no' => 1, 'is_active' => true,
            ]);
            $role->menus()->attach($menu->id, $pivot + [
                'can_create' => false, 'can_read' => false, 'can_update' => false, 'can_delete' => false,
            ]);
        }

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function makeIzin(User $user): Izin
    {
        $divisi = Divisi::create(['nama' => 'Operasional', 'is_aktif' => true]);
        $kantor = Kantor::create([
            'nama' => 'Kantor Pusat', 'titik_lokasi' => '-5.147665,119.432732',
            'radius_meter' => 100, 'is_aktif' => true,
        ]);
        $pegawai = Pegawai::create([
            'user_id' => $user->id, 'divisi_id' => $divisi->id, 'kantor_id' => $kantor->id,
            'nama_lengkap' => 'Pegawai Uji', 'gender' => 'L', 'status_aktif' => true,
        ]);
        $jenis = JenisIzin::create([
            'nama' => 'Izin Pribadi', 'kode' => 'izin', 'butuh_surat' => false, 'is_aktif' => true,
        ]);

        return Izin::create([
            'pegawai_id' => $pegawai->id, 'jenis_izin_id' => $jenis->id,
            'tgl_mulai' => today()->addDay()->toDateString(), 'tgl_selesai' => today()->addDay()->toDateString(),
            'alasan' => 'Uji', 'status_approval' => Izin::STATUS_PENDING,
        ]);
    }

    public function test_pegawai_biasa_tidak_bisa_memproses_izin(): void
    {
        $user = $this->makeUser('user');
        $izin = $this->makeIzin($user);
        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/izin/admin/list')->assertForbidden();
        $this->postJson("/api/izin/admin/{$izin->id}/approve")->assertForbidden();
        $this->postJson("/api/izin/admin/{$izin->id}/reject", ['catatan' => 'x'])->assertForbidden();

        $this->assertSame(Izin::STATUS_PENDING, $izin->fresh()->status_approval);
        $this->getJson('/api/izin')->assertOk();
    }

    public function test_hak_baca_saja_tidak_cukup_untuk_menyetujui(): void
    {
        $izin = $this->makeIzin($this->makeUser('user'));
        $this->actingAs($this->makeUser('pembaca', ['izin.admin' => ['can_read' => true]]), 'sanctum');

        $this->getJson('/api/izin/admin/list')->assertOk();
        $this->postJson("/api/izin/admin/{$izin->id}/approve")->assertForbidden();
        $this->postJson("/api/izin/admin/{$izin->id}/reject", ['catatan' => 'x'])->assertForbidden();
    }

    public function test_admin_dengan_hak_update_bisa_menyetujui(): void
    {
        $izin = $this->makeIzin($this->makeUser('user'));
        $this->actingAs($this->makeUser('admin', ['izin.admin' => ['can_read' => true, 'can_update' => true]]), 'sanctum');

        $this->postJson("/api/izin/admin/{$izin->id}/approve")->assertOk();

        $this->assertSame(Izin::STATUS_APPROVED, $izin->fresh()->status_approval);
    }

    public function test_data_user_hanya_untuk_yang_punya_hak(): void
    {
        $biasa = $this->makeUser('user');
        $this->actingAs($biasa, 'sanctum');
        $this->getJson('/api/users')->assertForbidden();
        $this->getJson("/api/users/{$biasa->id}")->assertForbidden();

        $this->actingAs($this->makeUser('admin', ['user.index' => ['can_read' => true]]), 'sanctum');
        $this->getJson('/api/users')->assertOk();
        $this->getJson("/api/users/{$biasa->id}")->assertOk();
    }
}
