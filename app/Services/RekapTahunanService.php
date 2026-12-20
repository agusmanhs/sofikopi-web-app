<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\Pegawai;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Rekap tahunan presensi & kedisiplinan: nilai dihitung per bulan, lalu dirata-rata.
 * Dihitung sampai kemarin (bulan berjalan ikut), sejak absen masuk pertama tiap pegawai.
 */
class RekapTahunanService
{
    private const STATUS_TIDAK_HADIR = ['Izin', 'Sakit', 'Cuti', 'Izin Pribadi', 'Cuti Tahunan', 'Cuti Melahirkan', 'Cuti Menikah', 'Cuti Duka'];

    public function __construct(protected AbsensiService $absensiService) {}

    public static function nilaiBulan(int $hariKerja, int $hadir, int $terlambat): array
    {
        $kehadiran = $hadir / $hariKerja * 100;
        $tepatWaktu = max(10, 100 - 10 * $terlambat);

        return [
            'kehadiran' => $kehadiran,
            'tepat_waktu' => $tepatWaktu,
            'skor' => ($kehadiran * 90 + $tepatWaktu * 10) / 100,
        ];
    }

    public static function labelPeriode(int $dari, int $sampai, int $tahun): string
    {
        $nama = fn (int $bulan) => Carbon::create($tahun, $bulan, 1)->locale('id')->isoFormat('MMMM');

        $kemarin = today()->subDay();
        $belumPenuh = $tahun === $kemarin->year && $sampai === $kemarin->month && ! $kemarin->isLastOfMonth();
        $akhir = $belumPenuh ? $kemarin->day.' '.$nama($sampai) : $nama($sampai);

        if ($dari === $sampai) {
            return ($belumPenuh ? '1 - ' : '').$akhir.' '.$tahun;
        }

        return $nama($dari).' - '.$akhir.' '.$tahun;
    }

    public static function predikat(int $skor): string
    {
        return match (true) {
            $skor >= 90 => 'Sangat Baik',
            $skor >= 75 => 'Baik',
            default => 'Perlu Pembinaan',
        };
    }

    public function rekap(int $tahun, array $kecuali = []): Collection
    {
        $pegawais = Pegawai::aktif()->whereNotIn('id', $kecuali)->with(['divisi', 'shift'])->orderBy('divisi_id')->orderBy('nama_lengkap')->get();

        $absenPertama = Absensi::whereNotNull('jam_masuk')
            ->groupBy('pegawai_id')
            ->selectRaw('pegawai_id, MIN(tanggal) as tanggal')
            ->pluck('tanggal', 'pegawai_id');

        $absensis = Absensi::with('shift')
            ->whereYear('tanggal', $tahun)
            ->get()
            ->groupBy('pegawai_id');

        return $pegawais->map(fn (Pegawai $pegawai) => $this->rekapPegawai(
            $pegawai,
            $tahun,
            isset($absenPertama[$pegawai->id]) ? Carbon::parse($absenPertama[$pegawai->id])->startOfDay() : null,
            $absensis->get($pegawai->id, collect())
        ));
    }

    protected function rekapPegawai(Pegawai $pegawai, int $tahun, ?Carbon $mulaiAktif, Collection $absensis): array
    {
        $bulanan = [];

        for ($bulan = 1; $mulaiAktif && $bulan <= 12; $bulan++) {
            $awalBulan = Carbon::create($tahun, $bulan, 1);

            // Hari ini belum ikut: absen pulang belum terjadi
            if ($awalBulan->gte(today()) || $awalBulan->copy()->endOfMonth()->lt($mulaiAktif)) {
                continue;
            }

            $data = $this->rekapBulan($pegawai, $tahun, $bulan, $mulaiAktif, $absensis->filter(
                fn (Absensi $absensi) => $absensi->tanggal->month === $bulan && $absensi->tanggal->lt(today())
            ));

            if ($data) {
                $bulanan[] = $data;
            }
        }

        $baris = [
            'pegawai_id' => $pegawai->id,
            'nama' => $pegawai->nama_lengkap,
            'divisi' => $pegawai->divisi->nama ?? '-',
            'jabatan' => $pegawai->jabatan ?? '-',
            'bulanan' => $bulanan,
            'periode' => $bulanan ? self::labelPeriode($bulanan[0]['bulan'], end($bulanan)['bulan'], $tahun) : null,
        ];

        foreach (['hari_kerja', 'hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alfa'] as $kolom) {
            $baris[$kolom] = $bulanan ? array_sum(array_column($bulanan, $kolom)) : null;
        }

        foreach (['kehadiran' => 'nilai_kehadiran', 'tepat_waktu' => 'nilai_tepat_waktu', 'skor' => 'skor'] as $asal => $kolom) {
            $baris[$kolom] = $bulanan ? (int) round(array_sum(array_column($bulanan, $asal)) / count($bulanan)) : null;
        }

        $baris['predikat'] = $bulanan ? self::predikat($baris['skor']) : null;

        return $baris;
    }

    private static function jenisTidakHadir(string $status): string
    {
        return match (true) {
            $status === 'Sakit' => 'sakit',
            str_starts_with($status, 'Cuti') => 'cuti',
            default => 'izin',
        };
    }

    /**
     * Hari kerja dan alfa mengikuti rekap bulanan; hadir/izin hanya dihitung pada hari kerja.
     */
    protected function rekapBulan(Pegawai $pegawai, int $tahun, int $bulan, Carbon $mulaiAktif, Collection $absensis): ?array
    {
        $statistik = $this->absensiService->getStatistikPegawai($pegawai->id, $bulan, $tahun, $pegawai, $absensis, $mulaiAktif->toDateString());
        $jadwal = $this->absensiService->getDetailHariKerjaForEmployee($pegawai, $bulan, $tahun);

        $hariKerja = array_values(array_filter(
            $jadwal['working_dates'],
            fn (string $tanggal) => $tanggal >= $mulaiAktif->toDateString() && $tanggal < today()->toDateString()
        ));

        if (! $hariKerja) {
            return null;
        }

        $perTanggal = $absensis->groupBy(fn (Absensi $absensi) => $absensi->tanggal->toDateString());
        $alfa = array_intersect($hariKerja, $statistik['alpha_dates']);
        $hadir = $terlambat = 0;
        $tidakHadir = ['izin' => 0, 'sakit' => 0, 'cuti' => 0];

        foreach (array_diff($hariKerja, $alfa) as $tanggal) {
            $catatan = $perTanggal->get($tanggal, collect());

            // Tanpa catatan dan bukan alpha: digantikan hari lain (libur bergilir), dihitung hadir
            if ($catatan->isNotEmpty() && $catatan->every(fn (Absensi $a) => ! $a->jam_masuk && in_array($a->status, self::STATUS_TIDAK_HADIR))) {
                $tidakHadir[self::jenisTidakHadir($catatan->first()->status)]++;

                continue;
            }

            $hadir++;
            $terlambat += $catatan->contains('status', 'Terlambat') ? 1 : 0;
        }

        foreach ($statistik['hari_pengganti'] as $tanggal) {
            $terlambat += $perTanggal->get($tanggal, collect())->contains('status', 'Terlambat') ? 1 : 0;
        }

        return [
            'bulan' => $bulan,
            'hari_kerja' => count($hariKerja),
            'hadir' => $hadir,
            'terlambat' => $terlambat,
            'alfa' => count($alfa),
        ] + $tidakHadir + self::nilaiBulan(count($hariKerja), $hadir, $terlambat);
    }
}
