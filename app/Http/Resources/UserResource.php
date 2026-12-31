<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Super-admin mendapat semua permission
        $isSuperAdmin = $this->role?->slug === 'super-admin';

        // Kumpulkan slug menu yang boleh di-read oleh role ini
        $permissions = $isSuperAdmin
            ? ['*'] // wildcard: akses semua
            : ($this->role
                ? $this->role->menus()
                    ->wherePivot('can_read', true)
                    ->pluck('slug')
                    ->values()
                    ->toArray()
                : []);

        // Jumlah izin pending — hanya untuk yang punya akses izin.admin
        $canManageIzin = $isSuperAdmin || in_array('izin.admin', $permissions);
        $pendingIzinCount = $canManageIzin
            ? \App\Models\Izin::where('status_approval', 'Pending')->count()
            : 0;

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role ? $this->role->name : null,
            'role_slug' => $this->role ? $this->role->slug : null,
            'permissions' => $permissions,
            'pending_izin_count' => $pendingIzinCount,
            'pegawai' => null,
            'absensi_history' => [],
        ];

        if ($this->pegawai) {
            $data['pegawai'] = [
                'id' => $this->pegawai->id,
                'nip' => $this->pegawai->nip,
                'nama_lengkap' => $this->pegawai->nama_lengkap,
                'jabatan' => $this->pegawai->jabatan,
                'divisi' => $this->pegawai->divisi ? $this->pegawai->divisi->nama : null,
                'kantor' => $this->pegawai->kantor ? $this->pegawai->kantor->nama : null,
                'no_hp' => $this->pegawai->no_telp,
                'alamat' => $this->pegawai->alamat,
                'foto_url' => $this->pegawai->foto_url,
                'shift' => $this->pegawai->divisi->shifts->where('is_aktif', true)->count() ? [
                    'id' => $this->pegawai->divisi->shifts->where('is_aktif', true)->first()->id,
                    'nama' => $this->pegawai->divisi->shifts->where('is_aktif', true)->first()->nama,
                    'jam_masuk' => $this->pegawai->divisi->shifts->where('is_aktif', true)->first()->jam_masuk->format('H:i'),
                    'jam_pulang' => $this->pegawai->divisi->shifts->where('is_aktif', true)->first()->jam_pulang->format('H:i'),
                ] : null,
            ];

            // Get last 5 attendance history (summary)
            $data['absensi_history'] = $this->pegawai->absensis()
                ->with(['shift'])
                ->latest('tanggal')
                ->take(5)
                ->get()
                ->map(function ($absen) {
                    return [
                        'id' => $absen->id,
                        'tanggal' => $absen->tanggal->format('Y-m-d'),
                        'jam_masuk' => $absen->jam_masuk ? $absen->jam_masuk->format('H:i') : null,
                        'jam_pulang' => $absen->jam_pulang ? $absen->jam_pulang->format('H:i') : null,
                        'status' => $absen->status,
                        'durasi_kerja' => $absen->durasi_kerja,
                        'foto_masuk_url' => $absen->foto_masuk_url,
                        'foto_pulang_url' => $absen->foto_pulang_url,
                    ];
                });
        }

        return $data;
    }
}
