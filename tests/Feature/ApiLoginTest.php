<?php

namespace Tests\Feature;

use App\Models\Divisi;
use App\Models\Pegawai;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_pesan_login_menyapa_nama_pegawai(): void
    {
        $user = User::factory()->create(['name' => 'budi', 'password' => bcrypt('rahasia123')]);
        Pegawai::create([
            'user_id' => $user->id,
            'divisi_id' => Divisi::create(['nama' => 'Store', 'is_aktif' => true])->id,
            'nama_lengkap' => 'Budi Santoso', 'gender' => 'L', 'status_aktif' => true,
        ]);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'rahasia123'])
            ->assertOk()
            ->assertJsonPath('data.msg', 'Selamat datang, Budi Santoso!');
    }

    public function test_pesan_login_memakai_nama_akun_jika_bukan_pegawai(): void
    {
        $user = User::factory()->create(['name' => 'Admin', 'password' => bcrypt('rahasia123')]);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'rahasia123'])
            ->assertOk()
            ->assertJsonPath('data.msg', 'Selamat datang, Admin!');
    }
}
