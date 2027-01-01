<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\Izin;
use App\Models\JenisIzin;
use App\Models\Pegawai;
use App\Models\Setting;
use App\Models\Shift;
use App\Repositories\IzinRepository;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class IzinService extends BaseService
{
    protected FileUploadService $fileUploadService;

    protected TelegramService $telegramService;

    protected SettingService $settingService;

    protected JadwalKerjaService $jadwalKerjaService;

    public function __construct(
        IzinRepository $repository,
        FileUploadService $fileUploadService,
        TelegramService $telegramService,
        SettingService $settingService,
        JadwalKerjaService $jadwalKerjaService
    ) {
        parent::__construct($repository);
        $this->fileUploadService = $fileUploadService;
        $this->telegramService = $telegramService;
        $this->settingService = $settingService;
        $this->jadwalKerjaService = $jadwalKerjaService;
    }

    /**
     * Get izin by pegawai
     */
    public function getByPegawai($pegawaiId)
    {
        return $this->repository->getByPegawai($pegawaiId);
    }

    /**
     * Get izin pending (untuk approval)
     */
    public function getPending()
    {
        return $this->repository->getPending();
    }

    /**
     * Get izin approved
     */
    public function getApproved()
    {
        return $this->repository->getApproved();
    }

    /**
     * Ajukan izin baru
     */
    public function ajukanIzin($pegawaiId, array $data)
    {
        // Validate tanggal
        $tglMulai = Carbon::parse($data['tgl_mulai']);
        $tglSelesai = Carbon::parse($data['tgl_selesai']);

        if ($tglSelesai->lt($tglMulai)) {
            throw new \Exception('Tanggal selesai tidak boleh lebih awal dari tanggal mulai.');
        }

        // Check overlap
        if ($this->repository->checkOverlap($pegawaiId, $data['tgl_mulai'], $data['tgl_selesai'])) {
            throw new \Exception('Izin yang Anda ajukan bertabrakan dengan izin lain yang sudah ada.');
        }

        // Check max hari (jika ada limit)
        $jenisIzin = JenisIzin::find($data['jenis_izin_id']);
        if ($jenisIzin) {
            $isCuti = str_contains(strtolower($jenisIzin->nama), 'cuti') || str_contains(strtolower($jenisIzin->kode), 'cuti');

            // Aturan khusus Cuti: Minimal 7 hari sebelumnya
            if ($isCuti) {
                $today = now()->startOfDay();
                if ($today->diffInDays($tglMulai, false) < 7) {
                    throw new \Exception("Pengajuan {$jenisIzin->nama} harus dilakukan minimal 7 hari (1 minggu) sebelumnya.");
                }
            }

            // Batas waktu pengajuan Sakit / Izin Pribadi untuk HARI INI
            $this->assertMasihDalamBatasPengajuan($pegawaiId, $jenisIzin, $tglMulai);

            if ($jenisIzin->max_hari) {
                $jumlahHari = $tglMulai->diffInDays($tglSelesai) + 1;
                if ($jumlahHari > $jenisIzin->max_hari) {
                    throw new \Exception("Maksimal izin {$jenisIzin->nama} adalah {$jenisIzin->max_hari} hari.");
                }
            }

            // Pending ikut dihitung agar kuota tidak bisa dilampaui lewat beberapa pengajuan
            $this->assertKuotaTahunan($pegawaiId, $jenisIzin, $tglMulai, $tglSelesai, [
                Izin::STATUS_PENDING,
                Izin::STATUS_APPROVED,
            ]);
        }

        // Check apakah butuh surat
        if ($jenisIzin && $jenisIzin->butuh_surat && empty($data['file_surat'])) {
            throw new \Exception("Izin {$jenisIzin->nama} memerlukan surat pendukung.");
        }

        // Upload file surat jika ada
        $filePath = null;
        if (isset($data['file_surat']) && $data['file_surat']) {
            $media = $this->fileUploadService->upload($data['file_surat'], 'izin/surat', 'public');
            $filePath = $media->path;
        }

        $izin = $this->create([
            'pegawai_id' => $pegawaiId,
            'jenis_izin_id' => $data['jenis_izin_id'],
            'tgl_mulai' => $data['tgl_mulai'],
            'tgl_selesai' => $data['tgl_selesai'],
            'alasan' => $data['alasan'],
            'file_surat' => $filePath,
            'status_approval' => Izin::STATUS_PENDING,
        ]);

        // Notify Telegram
        $this->telegramService->notifyIzinCreated($izin);

        return $izin;
    }

    /**
     * Tolak pengajuan izin (semua jenis) yang diajukan terlambat untuk HARI INI.
     *
     * Batas = jam masuk shift pegawai hari ini + N jam (setting global
     * `batas_izin_jam`). Pengajuan untuk tanggal besok atau setelahnya tidak
     * dibatasi, jadi pegawai tetap bisa mengajukan kapan saja untuk hari depan.
     *
     * @throws \Exception
     */
    protected function assertMasihDalamBatasPengajuan(int $pegawaiId, JenisIzin $jenisIzin, Carbon $tglMulai): void
    {
        // Hanya berlaku untuk pengajuan yang mulai hari ini.
        if (! $tglMulai->isSameDay(today())) {
            return;
        }

        // Izin Prioritas (pernikahan, kematian keluarga inti, dll.) bersifat mendadak
        // dan wajib surat, jadi tidak dibatasi jam.
        if (str_contains(strtolower((string) $jenisIzin->kode), 'prioritas')) {
            return;
        }

        $jamMasukShift = $this->resolveJamMasukShiftHariIni($pegawaiId);

        // Tidak ada shift yang bisa dijadikan acuan (mis. pegawai belum punya
        // shift / hari ini bukan jadwal kerjanya) -> jangan blokir pengajuan.
        if (! $jamMasukShift) {
            return;
        }

        $batasJam = $this->settingService->getJam(Setting::KEY_BATAS_IZIN_JAM);
        $batasAkhir = $jamMasukShift->copy()->addHours($batasJam);

        if (now()->gt($batasAkhir)) {
            throw new \Exception(
                "Pengajuan {$jenisIzin->nama} untuk hari ini sudah ditutup (Batas: "
                .$batasAkhir->format('H:i').'). Silakan hubungi atasan Anda.'
            );
        }
    }

    /**
     * Jam masuk shift pegawai untuk HARI INI sebagai Carbon bertanggal hari ini.
     * Prioritas: jadwal per-pegawai (override/pola mingguan), lalu shift default
     * pegawai. Null bila tidak ada acuan shift.
     */
    protected function resolveJamMasukShiftHariIni(int $pegawaiId): ?Carbon
    {
        $pegawai = Pegawai::with('shift')->find($pegawaiId);

        if (! $pegawai) {
            return null;
        }

        // Sudah absen masuk hari ini -> acuan adalah shift yang benar-benar dipakai saat absen.
        $absenShift = Absensi::with('shift')
            ->where('pegawai_id', $pegawaiId)
            ->whereDate('tanggal', today())
            ->whereNotNull('jam_masuk')
            ->first()?->shift;

        $jadwal = $this->jadwalKerjaService->resolveShiftFor($pegawai, today());

        // Terjadwal libur hari ini (shift null) -> tidak ada batas jam yang relevan.
        if ($absenShift) {
            $shift = $absenShift;
        } elseif ($jadwal['scheduled']) {
            $shift = $jadwal['shift'];
        } else {
            $shift = $pegawai->shift ?? $this->shiftAcuanDivisi($pegawai);
        }

        if (! $shift || ! $shift->jam_masuk) {
            return null;
        }

        return Carbon::parse(today()->format('Y-m-d').' '.$shift->jam_masuk->format('H:i:s'));
    }

    /**
     * Acuan untuk pegawai yang belum punya shift terdaftar dan belum absen hari ini:
     * shift aktif divisinya. Bila divisi punya beberapa shift, dipakai yang paling
     * akhir mulai, sehingga pengajuan baru tertutup setelah semua shift divisi lewat
     * batasnya (tidak salah menolak pegawai shift malam).
     */
    protected function shiftAcuanDivisi(Pegawai $pegawai): ?Shift
    {
        return Shift::where('divisi_id', $pegawai->divisi_id)
            ->where('is_aktif', true)
            ->orderByDesc('jam_masuk')
            ->first();
    }

    /**
     * Sisa kuota tahunan (hari kalender) pegawai untuk satu jenis izin.
     * Null bila jenis izin tidak berkuota.
     */
    public function sisaKuota(int $pegawaiId, JenisIzin $jenisIzin, int $tahun, array $statuses = [Izin::STATUS_PENDING, Izin::STATUS_APPROVED]): ?int
    {
        if (! $jenisIzin->kuota_tahunan) {
            return null;
        }

        $izins = $this->izinDalamTahun($pegawaiId, $jenisIzin->id, $tahun, $statuses);

        return max(0, $jenisIzin->kuota_tahunan - $this->totalHari($izins, $tahun));
    }

    public function ringkasanCuti(int $pegawaiId, int $tahun): ?array
    {
        $cuti = JenisIzin::where('kode', 'cuti')->first();

        if (! $cuti?->kuota_tahunan) {
            return null;
        }

        $izins = $this->izinDalamTahun($pegawaiId, $cuti->id, $tahun, [Izin::STATUS_PENDING, Izin::STATUS_APPROVED]);
        $sisa = max(0, $cuti->kuota_tahunan - $this->totalHari($izins, $tahun));
        $sisaTanpaPending = max(0, $cuti->kuota_tahunan - $this->totalHari($izins->where('status_approval', Izin::STATUS_APPROVED), $tahun));

        return [
            'kuota' => $cuti->kuota_tahunan,
            'sisa' => $sisa,
            'terpakai' => $cuti->kuota_tahunan - $sisa,
            'menunggu' => $sisaTanpaPending - $sisa,
        ];
    }

    protected function izinDalamTahun(int $pegawaiId, int $jenisIzinId, int $tahun, array $statuses): Collection
    {
        return Izin::where('pegawai_id', $pegawaiId)
            ->where('jenis_izin_id', $jenisIzinId)
            ->whereIn('status_approval', $statuses)
            ->whereDate('tgl_mulai', '<=', "{$tahun}-12-31")
            ->whereDate('tgl_selesai', '>=', "{$tahun}-01-01")
            ->get();
    }

    protected function totalHari(Collection $izins, int $tahun): int
    {
        return $izins->sum(fn (Izin $izin) => $this->hariDalamTahun($izin->tgl_mulai, $izin->tgl_selesai, $tahun));
    }

    /**
     * @throws \Exception
     */
    protected function assertKuotaTahunan(int $pegawaiId, JenisIzin $jenisIzin, Carbon $tglMulai, Carbon $tglSelesai, array $statuses): void
    {
        if (! $jenisIzin->kuota_tahunan) {
            return;
        }

        for ($tahun = $tglMulai->year; $tahun <= $tglSelesai->year; $tahun++) {
            $sisa = $this->sisaKuota($pegawaiId, $jenisIzin, $tahun, $statuses);
            $diajukan = $this->hariDalamTahun($tglMulai, $tglSelesai, $tahun);

            if ($diajukan > $sisa) {
                throw new \Exception(
                    "Sisa kuota {$jenisIzin->nama} tahun {$tahun} tinggal {$sisa} hari "
                    ."(kuota {$jenisIzin->kuota_tahunan} hari), sedangkan pengajuan ini {$diajukan} hari."
                );
            }
        }
    }

    protected function hariDalamTahun(Carbon $mulai, Carbon $selesai, int $tahun): int
    {
        $awalTahun = Carbon::create($tahun, 1, 1);
        $akhirTahun = Carbon::create($tahun, 12, 31);
        $dari = $mulai->copy()->startOfDay()->max($awalTahun);
        $sampai = $selesai->copy()->startOfDay()->min($akhirTahun);

        return $dari->gt($sampai) ? 0 : (int) $dari->diffInDays($sampai) + 1;
    }

    /**
     * Approve izin
     */
    public function approveIzin($izinId, ?string $catatan = null)
    {
        return DB::transaction(function () use ($izinId, $catatan) {
            $izin = $this->find($izinId);

            if ($izin->status_approval !== Izin::STATUS_PENDING) {
                throw new \Exception('Izin ini sudah diproses sebelumnya.');
            }

            $this->assertTidakAdaAbsensiMasuk($izin);

            // Kunci baris pegawai agar dua approval bersamaan tidak sama-sama lolos kuota
            Pegawai::whereKey($izin->pegawai_id)->lockForUpdate()->first();

            $this->assertKuotaTahunan(
                $izin->pegawai_id,
                $izin->jenisIzin,
                Carbon::parse($izin->tgl_mulai),
                Carbon::parse($izin->tgl_selesai),
                [Izin::STATUS_APPROVED]
            );

            // Update status izin
            $izin->update([
                'status_approval' => Izin::STATUS_APPROVED,
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'catatan_admin' => $catatan,
            ]);

            // Generate record absensi untuk tanggal izin
            $this->generateAbsensiIzin($izin);

            $izin = $izin->fresh();

            // Notify Telegram
            $this->telegramService->notifyIzinStatus($izin);

            return $izin;
        });
    }

    /**
     * @throws \Exception
     */
    protected function assertTidakAdaAbsensiMasuk(Izin $izin): void
    {
        $tanggal = Absensi::where('pegawai_id', $izin->pegawai_id)
            ->whereDate('tanggal', '>=', Carbon::parse($izin->tgl_mulai)->toDateString())
            ->whereDate('tanggal', '<=', Carbon::parse($izin->tgl_selesai)->toDateString())
            ->where(function ($query) {
                $query->whereNotNull('jam_masuk')->orWhereNotNull('jam_pulang');
            })
            ->orderBy('tanggal')
            ->pluck('tanggal')
            ->map(fn ($date) => Carbon::parse($date)->format('d M Y'))
            ->unique()
            ->implode(', ');

        if ($tanggal === '') {
            return;
        }

        throw new \Exception(
            "Izin tidak bisa disetujui: pegawai sudah absen masuk pada {$tanggal}. "
            .'Ubah tanggal mulai izin agar tidak mencakup tanggal tersebut.'
        );
    }

    /**
     * Reject izin
     */
    public function rejectIzin($izinId, string $catatan)
    {
        $izin = $this->find($izinId);

        if ($izin->status_approval !== Izin::STATUS_PENDING) {
            throw new \Exception('Izin ini sudah diproses sebelumnya.');
        }

        $izin->update([
            'status_approval' => Izin::STATUS_REJECTED,
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'catatan_admin' => $catatan,
        ]);

        $izin = $izin->fresh();

        // Notify Telegram
        $this->telegramService->notifyIzinStatus($izin);

        return $izin;
    }

    /**
     * Tentukan status absensi (Sakit/Cuti/Izin) berdasarkan jenis izin
     */
    public function resolveStatusFromJenis(?JenisIzin $jenisIzin): string
    {
        $kodeStr = strtolower(($jenisIzin->kode ?? '').' '.($jenisIzin->nama ?? ''));

        if (str_contains($kodeStr, 'sakit')) {
            return 'Sakit';
        }

        if (str_contains($kodeStr, 'cuti') || str_contains($kodeStr, 'melahirkan') || str_contains($kodeStr, 'menikah') || str_contains($kodeStr, 'duka')) {
            return 'Cuti';
        }

        return 'Izin';
    }

    /**
     * Generate record absensi untuk tanggal izin yang di-approve
     */
    protected function generateAbsensiIzin(Izin $izin)
    {
        $jenisIzin = $izin->jenisIzin;

        $status = $this->resolveStatusFromJenis($jenisIzin);

        $current = Carbon::parse($izin->tgl_mulai);
        $end = Carbon::parse($izin->tgl_selesai);

        $pegawai = $izin->pegawai;
        $shiftId = $pegawai->shift_id;

        while ($current->lte($end)) {
            $dateStr = $current->toDateString();

            // Cari apakah sudah ada absensi di hari tersebut (untuk di-override)
            $existing = Absensi::where('pegawai_id', $izin->pegawai_id)
                ->whereDate('tanggal', $dateStr)
                ->first();

            $logKeterangan = "Izin: {$jenisIzin->nama} - {$izin->alasan}";

            if ($existing && ($existing->jam_masuk || $existing->jam_pulang)) {
                $origMasuk = $existing->jam_masuk ? $existing->jam_masuk->format('H:i') : '-';
                $origPulang = $existing->jam_pulang ? $existing->jam_pulang->format('H:i') : '-';
                $logKeterangan .= " (Sistem meng-override absensi sebelumnya: Masuk {$origMasuk}, Pulang {$origPulang})";
            }

            Absensi::updateOrCreate(
                [
                    'pegawai_id' => $izin->pegawai_id,
                    'tanggal' => $dateStr,
                ],
                [
                    'shift_id' => $shiftId,
                    'status' => $status,
                    'jam_masuk' => null,
                    'jam_pulang' => null,
                    'foto_masuk' => null,
                    'foto_pulang' => null,
                    'latitude_masuk' => null,
                    'longitude_masuk' => null,
                    'latitude_pulang' => null,
                    'longitude_pulang' => null,
                    'lokasi_masuk' => null,
                    'lokasi_pulang' => null,
                    'device_masuk' => null,
                    'device_pulang' => null,
                    'keterangan' => $logKeterangan,
                ]
            );

            $current->addDay();
        }
    }

    /**
     * Cancel izin (hanya untuk izin pending)
     */
    public function cancelIzin($izinId, $pegawaiId)
    {
        $izin = $this->find($izinId);

        // Gunakan != agar aman jika ada perbedaan tipe data string/int dari database
        if ($izin->pegawai_id != $pegawaiId) {
            throw new \Exception('Anda tidak berhak membatalkan izin ini.');
        }

        if ($izin->status_approval != Izin::STATUS_PENDING) {
            throw new \Exception('Hanya izin dengan status Pending yang bisa dibatalkan.');
        }

        return $this->delete($izinId);
    }

    /**
     * Cancel izin oleh admin (bisa untuk izin status apapun, dan menghapus absensi jika sudah approved)
     */
    public function adminCancelIzin($izinId)
    {
        return DB::transaction(function () use ($izinId) {
            $izin = $this->find($izinId);

            // Jika status sudah Approved, hapus record absensi yang terkait
            if ($izin->status_approval === Izin::STATUS_APPROVED) {
                Absensi::where('pegawai_id', $izin->pegawai_id)
                    ->whereBetween('tanggal', [$izin->tgl_mulai->toDateString(), $izin->tgl_selesai->toDateString()])
                    ->where(function ($query) use ($izin) {
                        $query->where('keterangan', 'like', "%Izin: {$izin->jenisIzin->nama}%")
                            ->orWhere('status', 'Izin')
                            ->orWhere('status', 'Sakit')
                            ->orWhere('status', 'Cuti');
                    })
                    ->delete();
            }

            return $this->delete($izinId);
        });
    }

    public function getStatistik()
    {
        return $this->repository->getStatistik();
    }
}
