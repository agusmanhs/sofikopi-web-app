<?php

namespace Tests\Feature;

use App\Models\Divisi;
use App\Models\Kantor;
use App\Models\Menu;
use App\Models\Pegawai;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserPostTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(bool $canCreate): User
    {
        $role = Role::firstOrCreate(['slug' => 'hrd'], ['name' => 'Hrd']);
        $menu = Menu::firstOrCreate(['slug' => 'user.index'], [
            'name' => 'User',
            'path' => '/user',
            'order_no' => 1,
            'is_active' => true,
        ]);

        DB::table('role_menu')->insert([
            'role_id' => $role->id,
            'menu_id' => $menu->id,
            'can_create' => $canCreate,
            'can_read' => true,
            'can_update' => false,
            'can_delete' => false,
        ]);

        $user = User::factory()->create(['role_id' => $role->id]);
        $divisi = Divisi::create(['nama' => 'Operasional', 'is_aktif' => true]);
        $kantor = Kantor::create([
            'nama' => 'Kantor Pusat',
            'titik_lokasi' => '-5.147665,119.432732',
            'radius_meter' => 100,
            'is_aktif' => true,
        ]);
        Pegawai::create([
            'user_id' => $user->id,
            'divisi_id' => $divisi->id,
            'kantor_id' => $kantor->id,
            'nama_lengkap' => 'Pegawai Hrd',
            'gender' => 'L',
            'status_aktif' => true,
        ]);

        return $user;
    }

    private function payload(): array
    {
        return [
            'name' => 'Pengguna Baru',
            'email' => 'baru@example.test',
            'password' => 'rahasia123',
            'role_id' => Role::firstOrCreate(['slug' => 'user'], ['name' => 'User'])->id,
        ];
    }

    public function test_tamu_dialihkan_ke_login_tanpa_membuat_user(): void
    {
        $this->post('/user', $this->payload())->assertRedirect(route('login'));

        $this->assertDatabaseMissing('users', ['email' => 'baru@example.test']);
    }

    public function test_pengguna_berizin_membuat_user(): void
    {
        $this->actingAs($this->makeUser(true))
            ->post('/user', $this->payload())
            ->assertRedirect(route('user.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['email' => 'baru@example.test', 'name' => 'PENGGUNA BARU']);
    }

    public function test_pengguna_tanpa_izin_buat_mendapat_403(): void
    {
        $this->actingAs($this->makeUser(false))
            ->post('/user', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'baru@example.test']);
    }
}
