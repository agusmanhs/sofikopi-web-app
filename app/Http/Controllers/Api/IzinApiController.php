<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IzinService;
use App\Helpers\ResponseHelper;
use App\Models\JenisIzin;
use Illuminate\Http\Request;

class IzinApiController extends Controller
{
    public function __construct(protected IzinService $service) {}

    /**
     * Daftar jenis izin aktif (untuk dropdown pengajuan)
     */
    public function jenisIzin()
    {
        $jenis = JenisIzin::where('is_aktif', true)
            ->orderBy('nama')
            ->get()
            ->map(fn($j) => [
                'id' => $j->id,
                'nama' => $j->nama,
                'kode' => $j->kode,
                'butuh_surat' => (bool) $j->butuh_surat,
                'max_hari' => $j->max_hari,
            ]);

        return ResponseHelper::success($jenis, 'Daftar jenis izin');
    }

    /**
     * Riwayat izin milik pegawai yang sedang login
     */
    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user->pegawai) {
            return ResponseHelper::error('User belum terdaftar sebagai pegawai', 400);
        }

        $izins = $this->service->getByPegawai($user->pegawai->id)->map(function ($izin) {
            return [
                'id' => $izin->id,
                'jenis_izin' => $izin->jenisIzin?->nama,
                'tgl_mulai' => $izin->tgl_mulai->format('Y-m-d'),
                'tgl_selesai' => $izin->tgl_selesai->format('Y-m-d'),
                'jumlah_hari' => $izin->jumlah_hari,
                'alasan' => $izin->alasan,
                'file_surat_url' => $izin->file_surat_url,
                'status' => $izin->status_approval,
                'catatan_admin' => $izin->catatan_admin,
                'created_at' => $izin->created_at->format('Y-m-d H:i'),
            ];
        });

        return ResponseHelper::success($izins, 'Riwayat izin berhasil diambil');
    }

    /**
     * Ajukan izin baru
     */
    public function store(Request $request)
    {
        $user = $request->user();
        if (!$user->pegawai) {
            return ResponseHelper::error('User belum terdaftar sebagai pegawai', 400);
        }

        $request->validate([
            'jenis_izin_id' => 'required|exists:jenis_izins,id',
            'tgl_mulai' => 'required|date',
            'tgl_selesai' => 'required|date',
            'alasan' => 'required|string|max:1000',
            'file_surat' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        try {
            $izin = $this->service->ajukanIzin($user->pegawai->id, [
                'jenis_izin_id' => $request->jenis_izin_id,
                'tgl_mulai' => $request->tgl_mulai,
                'tgl_selesai' => $request->tgl_selesai,
                'alasan' => $request->alasan,
                'file_surat' => $request->file('file_surat'),
            ]);

            return ResponseHelper::success([
                'id' => $izin->id,
                'status' => $izin->status_approval,
            ], 'Pengajuan izin berhasil dikirim');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }

    /**
     * [ADMIN] Daftar semua izin — bisa filter by status
     */
    public function adminIndex(Request $request)
    {
        $status = $request->input('status', 'Pending'); // Pending | Approved | Rejected | all

        $query = \App\Models\Izin::with(['pegawai.divisi', 'jenisIzin', 'approver'])
            ->orderBy('created_at', 'desc');

        if ($status !== 'all') {
            $query->where('status_approval', $status);
        }

        $izins = $query->get()->map(function ($izin) {
            return [
                'id' => $izin->id,
                'pegawai' => [
                    'id' => $izin->pegawai?->id,
                    'nama' => $izin->pegawai?->nama_lengkap,
                    'jabatan' => $izin->pegawai?->jabatan,
                    'divisi' => $izin->pegawai?->divisi?->nama,
                    'foto_url' => $izin->pegawai?->foto_url,
                ],
                'jenis_izin' => $izin->jenisIzin?->nama,
                'tgl_mulai' => $izin->tgl_mulai->format('Y-m-d'),
                'tgl_selesai' => $izin->tgl_selesai->format('Y-m-d'),
                'jumlah_hari' => $izin->jumlah_hari,
                'alasan' => $izin->alasan,
                'file_surat_url' => $izin->file_surat_url,
                'status' => $izin->status_approval,
                'catatan_admin' => $izin->catatan_admin,
                'approved_by' => $izin->approver?->name,
                'created_at' => $izin->created_at->format('Y-m-d H:i'),
            ];
        });

        return ResponseHelper::success($izins, 'Data izin berhasil diambil');
    }

    /**
     * [ADMIN] Approve izin
     */
    public function approve(Request $request, $id)
    {
        $catatan = $request->input('catatan');
        try {
            $this->service->approveIzin($id, $catatan);
            return ResponseHelper::success(null, 'Izin berhasil disetujui');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }

    /**
     * [ADMIN] Reject izin
     */
    public function reject(Request $request, $id)
    {
        $request->validate(['catatan' => 'required|string|max:500']);
        try {
            $this->service->rejectIzin($id, $request->catatan);
            return ResponseHelper::success(null, 'Izin berhasil ditolak');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }

    /**
     * Batalkan izin (hanya yang masih Pending)
     */
    public function cancel(Request $request, $id)
    {
        $user = $request->user();
        if (!$user->pegawai) {
            return ResponseHelper::error('User belum terdaftar sebagai pegawai', 400);
        }

        try {
            $this->service->cancelIzin($id, $user->pegawai->id);
            return ResponseHelper::success(null, 'Izin berhasil dibatalkan');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }
}
