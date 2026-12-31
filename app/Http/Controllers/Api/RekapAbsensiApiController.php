<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Models\Pegawai;
use App\Services\AbsensiService;
use App\Services\PegawaiService;
use Illuminate\Http\Request;

/**
 * Rekap absensi bulanan untuk aplikasi mobile. Angkanya dihitung oleh service
 * yang sama dengan halaman web (absensi.rekap), jadi keduanya selalu cocok.
 */
class RekapAbsensiApiController extends Controller
{
    public function __construct(
        protected AbsensiService $absensiService,
        protected PegawaiService $pegawaiService
    ) {}

    /**
     * Ringkasan semua pegawai aktif dalam satu bulan
     */
    public function index(Request $request)
    {
        [$bulan, $tahun] = $this->periode($request);

        $pegawais = $this->pegawaiService->rekapAll($bulan, $tahun)
            ->sortBy('nama_lengkap', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn ($pegawai) => $this->ringkasan(
                $pegawai,
                $this->absensiService->getStatistikPegawai($pegawai->id, $bulan, $tahun, $pegawai, $pegawai->absensis),
                $pegawai->absensis
            ))
            ->values();

        return ResponseHelper::success([
            'bulan' => $bulan,
            'tahun' => $tahun,
            'pegawai' => $pegawais,
        ], 'Rekap absensi berhasil diambil');
    }

    /**
     * Rincian harian satu pegawai, termasuk hari alpha yang tidak punya catatan absen
     */
    public function show(Request $request, $pegawaiId)
    {
        [$bulan, $tahun] = $this->periode($request);

        $pegawai = Pegawai::with(['divisi', 'shift'])->find($pegawaiId);
        if (! $pegawai) {
            return ResponseHelper::error('Pegawai tidak ditemukan', 404);
        }

        $absensis = $this->absensiService->getByPegawaiBulan($pegawai->id, $bulan, $tahun);
        $statistik = $this->absensiService->getStatistikPegawai($pegawai->id, $bulan, $tahun, $pegawai, $absensis);

        $harian = $absensis->toBase()->map(fn ($absen) => [
            'tanggal' => $absen->tanggal->format('Y-m-d'),
            'status' => $absen->status,
            'jam_masuk' => $absen->jam_masuk?->format('H:i'),
            'jam_pulang' => $absen->jam_pulang?->format('H:i'),
            'durasi_kerja' => trim($absen->durasi_kerja),
            // Misalnya absen masuk tanpa absen pulang sampai lewat batas toleransi
            'dihitung_alpha' => in_array($absen->tanggal->format('Y-m-d'), $statistik['alpha_dates']),
        ]);

        $alphaTanpaCatatan = collect($statistik['alpha_dates'])
            ->diff($harian->pluck('tanggal'))
            ->map(fn ($tanggal) => [
                'tanggal' => $tanggal,
                'status' => 'Alpha',
                'jam_masuk' => null,
                'jam_pulang' => null,
                'durasi_kerja' => '-',
                'dihitung_alpha' => true,
            ]);

        return ResponseHelper::success([
            'bulan' => $bulan,
            'tahun' => $tahun,
            'pegawai' => $this->ringkasan($pegawai, $statistik, $absensis),
            'harian' => $harian->concat($alphaTanpaCatatan)->sortByDesc('tanggal')->values(),
        ], 'Rincian rekap berhasil diambil');
    }

    /** @return array{0: int, 1: int} */
    private function periode(Request $request): array
    {
        $request->validate([
            'bulan' => 'nullable|integer|between:1,12',
            'tahun' => 'nullable|integer|between:2000,2100',
        ]);

        return [
            (int) ($request->input('bulan') ?? now()->month),
            (int) ($request->input('tahun') ?? now()->year),
        ];
    }

    private function ringkasan(Pegawai $pegawai, array $statistik, $absensis): array
    {
        $hariKerja = $statistik['total_hari_kerja'];

        return [
            'id' => $pegawai->id,
            'nama' => $pegawai->nama_lengkap,
            'nip' => $pegawai->nip,
            'jabatan' => $pegawai->jabatan,
            'divisi' => $pegawai->divisi?->nama,
            'foto_url' => $pegawai->foto_url,
            'hadir' => $statistik['hadir'],
            'terlambat' => $statistik['terlambat'],
            'izin' => $statistik['izin'],
            'alfa' => $statistik['alfa'],
            'total_hari_kerja' => $hariKerja,
            'total_menit_kerja' => (int) $absensis->sum('durasi_kerja_menit'),
            // Rumus sama dengan kolom % di halaman rekap web
            'persentase' => $hariKerja > 0
                ? round(($hariKerja - $statistik['alfa']) / $hariKerja * 100, 1)
                : 0,
        ];
    }
}
