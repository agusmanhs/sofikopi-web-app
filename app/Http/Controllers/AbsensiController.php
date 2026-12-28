<?php

namespace App\Http\Controllers;

use App\Exports\RekapAbsensiExport;
use App\Exports\RekapAbsensiPerPegawaiExport;
use App\Exports\RekapTahunanExport;
use App\Helpers\ResponseHelper;
use App\Http\Requests\AbsensiRequest;
use App\Models\Absensi;
use App\Models\HariLibur;
use App\Models\Izin;
use App\Models\JenisIzin;
use App\Models\Pegawai;
use App\Models\Setting;
use App\Models\Shift;
use App\Services\AbsensiService;
use App\Services\PegawaiService;
use App\Services\RekapTahunanService;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class AbsensiController extends Controller
{
    public function __construct(
        protected AbsensiService $service,
        protected PegawaiService $pegawaiService,
        protected SettingService $settingService
    ) {}

    /**
     * Halaman utama absensi (untuk pegawai)
     */
    public function index(Request $request)
    {
        $pegawai = auth()->user()->pegawai?->loadMissing(['divisi', 'kantor']);

        if (! $pegawai) {
            return redirect()->route('dashboard')
                ->with('error', 'Anda belum terdaftar sebagai pegawai.');
        }

        $shiftId = $request->get('shift_id');
        $shift = null;
        $absensiHariIni = null;

        if ($shiftId) {
            $shift = Shift::find($shiftId);
            // Validasi shift milik divisi pegawai
            if ($shift && $shift->divisi_id !== $pegawai->divisi_id) {
                return redirect()->route('dashboard')->with('error', 'Shift tidak valid untuk divisi Anda.');
            }

            // Cari sesi absen yang aktif (belum pulang)
            $absensiHariIni = Absensi::where('pegawai_id', $pegawai->id)
                ->where('shift_id', $shiftId)
                ->whereNotNull('jam_masuk')
                ->whereNull('jam_pulang')
                ->orderBy('tanggal', 'desc')
                ->first();

            // Jika ada sesi "Menggantung" dari hari sebelumnya, cek apakah sudah basi
            if ($absensiHariIni && ! $absensiHariIni->tanggal->isToday()) {
                $jamPulangShift = Carbon::parse($absensiHariIni->tanggal->format('Y-m-d').' '.$shift->jam_pulang->format('H:i:s'));
                if ($shift->is_cross_day) {
                    $jamPulangShift->addDay();
                }
                $deadline = $jamPulangShift->copy()->addHours($this->settingService->getJam(Setting::KEY_BATAS_ABSEN_PULANG_JAM));

                if (now()->gt($deadline)) {
                    // Sesi basi diabaikan agar user bisa masuk sesi baru hari ini
                    $absensiHariIni = null;
                }
            }

            // Jika tidak ada yang open/aktif, cari yang sudah selesai hari ini
            if (! $absensiHariIni) {
                $absensiHariIni = Absensi::where('pegawai_id', $pegawai->id)
                    ->where('shift_id', $shiftId)
                    ->onDate(today())
                    ->first();
            }
        } else {
            // Fallback ke logic lama (ambil absensi pertama hari ini) atau redirect ke dashboard
            // Agar konsisten dengan fitur baru, sebaiknya pegawai harus pilih shift dari dashboard
            // Tapi jika akses langsung menu, kita bisa ambil shift yang "aktif" sekarang jika ada

            // Untuk sementara, jika tidak ada shift_id, redirect back ke dashboard agar user memilih
            return redirect()->route('dashboard')->with('info', 'Silakan pilih shift terlebih dahulu.');
        }

        $historyAbsensi = $this->service->getByPegawaiBulan(
            $pegawai->id,
            now()->month,
            now()->year
        );

        $sedangIzin = Izin::with('jenisIzin')
            ->where('pegawai_id', $pegawai->id)
            ->approvedOn(today())
            ->first();

        $batasMasukJam = $this->settingService->getJam(Setting::KEY_BATAS_ABSEN_MASUK_JAM);
        $batasAkhirMasuk = null;
        $absenDitutup = false;
        if ($shift) {
            $jamMasuk = Carbon::parse($shift->jam_masuk->format('H:i:s'));
            $batasAkhir = $jamMasuk->copy()->addHours($batasMasukJam);
            $batasAkhirMasuk = $batasAkhir->format('H:i');
            $absenDitutup = ! $sedangIzin && now()->gt($batasAkhir);
        }

        return view('pages.absensi.index', compact('pegawai', 'absensiHariIni', 'historyAbsensi', 'shift', 'batasAkhirMasuk', 'batasMasukJam', 'absenDitutup', 'sedangIzin'));
    }

    /**
     * Proses absen masuk
     */
    public function absenMasuk(AbsensiRequest $request)
    {
        try {
            $pegawai = auth()->user()->pegawai;

            if (! $pegawai) {
                return ResponseHelper::error('Anda belum terdaftar sebagai pegawai.', 403);
            }

            $absensi = $this->service->absenMasuk($pegawai, [
                'foto' => $request->file('foto'),
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'device' => $request->device,
                'shift_id' => $request->shift_id,
                'keterangan' => $request->keterangan,
            ]);

            return ResponseHelper::success([
                'absensi' => $absensi,
                'message' => "Absen masuk berhasil! Status: {$absensi->status}",
            ], 'Absen masuk berhasil!');

        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }

    /**
     * Proses absen pulang
     */
    public function absenPulang(AbsensiRequest $request)
    {
        try {
            $pegawai = auth()->user()->pegawai;

            if (! $pegawai) {
                return ResponseHelper::error('Anda belum terdaftar sebagai pegawai.', 403);
            }

            $absensi = $this->service->absenPulang($pegawai, [
                'foto' => $request->file('foto'),
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'device' => $request->device,
                'shift_id' => $request->shift_id,
                'keterangan' => $request->keterangan,
            ]);

            return ResponseHelper::success([
                'absensi' => $absensi,
            ], 'Absen pulang berhasil!');

        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }

    /**
     * Validasi lokasi saja (untuk preview)
     */
    public function validateLocation(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        try {
            $pegawai = auth()->user()->pegawai;

            if (! $pegawai) {
                return ResponseHelper::error('Anda belum terdaftar sebagai pegawai.', 403);
            }

            $result = $this->service->validateLocation(
                $pegawai,
                $request->latitude,
                $request->longitude
            );

            return ResponseHelper::success($result);

        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 400);
        }
    }

    /**
     * History absensi pegawai
     */
    public function history(Request $request)
    {
        $pegawai = $this->pegawaiService->getByUserId(auth()->id());

        if (! $pegawai) {
            return redirect()->route('dashboard')
                ->with('error', 'Anda belum terdaftar sebagai pegawai.');
        }

        $bulan = $request->get('bulan', now()->month);
        $tahun = $request->get('tahun', now()->year);

        $data = $this->service->getByPegawaiBulan($pegawai->id, $bulan, $tahun);
        $statistik = $this->service->getStatistikPegawai($pegawai->id, $bulan, $tahun);

        // Sinkronisasi: Masukkan tanggal Alpha ke dalam koleksi data agar muncul di tabel
        if (isset($statistik['alpha_dates'])) {
            $existingDates = $data->pluck('tanggal')->map(fn ($d) => $d->format('Y-m-d'))->toArray();

            foreach ($statistik['alpha_dates'] as $date) {
                // HANYA tambah jika memang tidak ada rekaman data sama sekali di hari itu (mencegah double)
                if (! in_array($date, $existingDates)) {
                    $virtualAbsen = new Absensi;
                    $virtualAbsen->tanggal = Carbon::parse($date);
                    $virtualAbsen->status = 'Alpha';
                    $virtualAbsen->pegawai_id = $pegawai->id;
                    $virtualAbsen->pegawai = $pegawai;
                    $data->push($virtualAbsen);
                }
            }
            // Urutkan kembali berdasarkan tanggal terbaru
            $data = $data->sortByDesc('tanggal');
        }

        return view('pages.absensi.history', compact('data', 'pegawai', 'bulan', 'tahun', 'statistik'));
    }

    /**
     * Detail history absensi untuk admin
     */
    public function showPegawaiHistory(Request $request, $pegawai_id)
    {
        $pegawai = Pegawai::findOrFail($pegawai_id);

        $bulan = $request->get('bulan', now()->month);
        $tahun = $request->get('tahun', now()->year);

        $data = $this->service->getByPegawaiBulan($pegawai->id, $bulan, $tahun);
        $statistik = $this->service->getStatistikPegawai($pegawai->id, $bulan, $tahun);

        // Sinkronisasi: Masukkan tanggal Alpha ke dalam koleksi data agar muncul di tabel
        if (isset($statistik['alpha_dates'])) {
            $existingDates = $data->pluck('tanggal')->map(fn ($d) => $d->format('Y-m-d'))->toArray();

            foreach ($statistik['alpha_dates'] as $date) {
                // HANYA tambah jika memang tidak ada rekaman data sama sekali di hari itu (mencegah double)
                if (! in_array($date, $existingDates)) {
                    $virtualAbsen = new Absensi;
                    $virtualAbsen->tanggal = Carbon::parse($date);
                    $virtualAbsen->status = 'Alpha';
                    $virtualAbsen->pegawai_id = $pegawai->id;
                    $virtualAbsen->pegawai = $pegawai;
                    $data->push($virtualAbsen);
                }
            }
            // Urutkan kembali berdasarkan tanggal terbaru
            $data = $data->sortByDesc('tanggal');
        }

        $isAdminView = true;

        $user = $request->user();
        $bisaKoreksi = (bool) ($user && $user->role && $user->role->slug === 'super-admin');
        $shiftsPegawai = $bisaKoreksi
            ? Shift::aktif()->where('divisi_id', $pegawai->divisi_id)->orderBy('jam_masuk')->get()
            : collect();
        $data->loadMissing('dikoreksiOleh');

        return view('pages.absensi.history', compact('data', 'pegawai', 'bulan', 'tahun', 'statistik', 'isAdminView', 'bisaKoreksi', 'shiftsPegawai'));
    }

    /**
     * Dashboard absensi untuk admin
     */
    public function dashboard(Request $request)
    {
        $tanggal = $request->get('tanggal', today()->toDateString());

        $belumAbsen = $this->service->getBelumAbsenHariIni($tanggal);
        $sudahAbsen = $this->service->getAbsensiHariIni($tanggal);
        $statistik = $this->service->getStatistik($tanggal, $sudahAbsen, $belumAbsen->count());
        $rekapDivisi = $this->service->getRekapPerDivisi($tanggal);

        return view('pages.absensi.dashboard', compact(
            'statistik',
            'rekapDivisi',
            'belumAbsen',
            'sudahAbsen',
            'tanggal'
        ));
    }

    /**
     * Rekap absensi (untuk admin)
     */
    public function rekap(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);

        $kecuali = $this->kecuali($request);
        $data = $this->pegawaiService->rekapPaginate($bulan, $tahun, 100, $kecuali);
        $daftarPegawai = $this->daftarPegawaiRekap();

        // Compute statistics for each employee using service
        $data->getCollection()->transform(function ($pegawai) use ($bulan, $tahun) {
            $pegawai->statistik = $this->service->getStatistikPegawai($pegawai->id, $bulan, $tahun, $pegawai, $pegawai->absensis);

            return $pegawai;
        });

        // Hitung detail hari efektif (General info for header)
        $detailFull = $this->service->getDetailHariKerja($bulan, $tahun, false);
        $detailReguler = $this->service->getDetailHariKerja($bulan, $tahun, true);

        return view('pages.absensi.rekap', compact(
            'data', 'bulan', 'tahun',
            'detailFull', 'detailReguler',
            'daftarPegawai', 'kecuali'
        ));
    }

    /**
     * Pegawai yang dikeluarkan dari laporan ini saja (tidak disimpan).
     */
    private function kecuali(Request $request): array
    {
        return array_map('intval', (array) $request->input('kecuali', []));
    }

    private function daftarPegawaiRekap()
    {
        return Pegawai::aktif()->orderBy('nama_lengkap')->pluck('nama_lengkap', 'id');
    }

    /**
     * Rekap tahunan presensi & kedisiplinan
     */
    public function rekapTahunan(Request $request, RekapTahunanService $rekapTahunan)
    {
        $tahun = (int) $request->get('tahun', now()->year);
        $kecuali = $this->kecuali($request);
        $rekap = $rekapTahunan->rekap($tahun, $kecuali);
        $daftarPegawai = $this->daftarPegawaiRekap();

        return view('pages.absensi.rekap-tahunan', compact('rekap', 'tahun', 'daftarPegawai', 'kecuali'));
    }

    public function exportRekapTahunan(Request $request, RekapTahunanService $rekapTahunan)
    {
        $tahun = (int) $request->get('tahun', now()->year);

        return Excel::download(
            new RekapTahunanExport($rekapTahunan->rekap($tahun, $this->kecuali($request)), $tahun),
            'Rekap_Tahunan_Presensi_'.$tahun.'.xlsx'
        );
    }

    /**
     * Export rekap absensi ke Excel
     */
    public function exportExcel(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);

        $data = $this->pegawaiService->rekapAll($bulan, $tahun, $this->kecuali($request));
        $data->transform(function ($pegawai) use ($bulan, $tahun) {
            $pegawai->statistik = $this->service->getStatistikPegawai($pegawai->id, $bulan, $tahun, $pegawai, $pegawai->absensis);

            return $pegawai;
        });
        $jenisIzins = JenisIzin::where('is_aktif', true)->get();

        $hariEfektifFull = $this->service->getHariKerjaEfektif($bulan, $tahun, false);
        $hariEfektifReguler = $this->service->getHariKerjaEfektif($bulan, $tahun, true);

        // Hitung total hari libur di bulan tersebut
        $start = Carbon::createFromDate($tahun, $bulan, 1)->startOfMonth();
        $end = Carbon::createFromDate($tahun, $bulan, 1)->endOfMonth();
        if ($tahun == now()->year && $bulan == now()->month) {
            $end = now();
        }

        $totalLibur = HariLibur::whereBetween('tanggal', [$start->format('Y-m-d'), $end->format('Y-m-d')])->count();

        $filename = 'Rekap_Absensi_'.$bulan.'_'.$tahun.'.xlsx';

        // Bagikan leaveTypes secara global untuk digunakan di dalam template blade logic saat dirender oleh library
        $GLOBALS['leaveTypes'] = $jenisIzins->pluck('nama')->toArray();

        // Gunakan library Maatwebsite/Excel untuk export yang kompatibel (.xlsx)
        return Excel::download(
            new RekapAbsensiExport($data, $bulan, $tahun, $hariEfektifFull, $hariEfektifReguler, $jenisIzins, $totalLibur),
            $filename
        );
    }

    /**
     * Export rekap absensi per pegawai (1 sheet = 1 pegawai) ke Excel
     */
    public function exportExcelPerPegawai(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);

        $data = $this->pegawaiService->rekapAll($bulan, $tahun, $this->kecuali($request));
        $data->transform(function ($pegawai) use ($bulan, $tahun) {
            $pegawai->statistik = $this->service->getStatistikPegawai($pegawai->id, $bulan, $tahun, $pegawai, $pegawai->absensis);

            return $pegawai;
        });

        return Excel::download(
            new RekapAbsensiPerPegawaiExport($data, $bulan, $tahun),
            'Rekap_Absensi_Per_Pegawai_'.$bulan.'_'.$tahun.'.xlsx'
        );
    }

    /**
     * Halaman calendar absensi untuk pegawai
     */
    public function calendar()
    {
        return view('pages.absensi.calendar');
    }

    /**
     * API for calendar events
     */
    public function getCalendarEvents(Request $request)
    {
        $start = $request->get('start');
        $end = $request->get('end');
        $pegawai = auth()->user()->pegawai;

        if (! $pegawai) {
            return response()->json([]);
        }

        // Attendance Events
        $absensis = Absensi::where('pegawai_id', $pegawai->id)
            ->whereBetween('tanggal', [$start, $end])
            ->get();

        $events = [];

        foreach ($absensis as $absen) {
            $color = 'success'; // Default is Tepat Waktu (Hadir)
            $statusDisplay = $absen->status;

            if ($absen->status === 'Tepat Waktu') {
                $statusDisplay = 'Hadir';
                $color = 'success';
            } elseif ($absen->status === 'Terlambat') {
                $color = 'warning';
            } elseif ($absen->status === 'Alpha') {
                $color = 'danger';
            } elseif (in_array($absen->status, ['Izin', 'Cuti', 'Sakit'])) {
                $color = 'info';
            }

            // Logic check Alpha for missed checkout
            if (! in_array($absen->status, ['Izin', 'Sakit', 'Cuti']) && ! $absen->jam_pulang && ! $absen->tanggal->isToday()) {
                $statusDisplay = 'Alpha';
                $color = 'danger';
            }

            $events[] = [
                'id' => 'absen-'.$absen->id,
                'title' => $statusDisplay.($absen->jam_masuk ? ' ('.$absen->jam_masuk->format('H:i').')' : ''),
                'start' => $absen->tanggal->format('Y-m-d').($absen->jam_masuk ? 'T'.$absen->jam_masuk->format('H:i:s') : ''),
                'end' => $absen->tanggal->format('Y-m-d').($absen->jam_pulang ? 'T'.$absen->jam_pulang->format('H:i:s') : ''),
                'allDay' => $absen->jam_masuk ? false : true,
                'extendedProps' => [
                    'calendar' => $color,
                    'description' => $absen->keterangan ?? 'Absensi Shift: '.($absen->shift->nama ?? '-'),
                ],
            ];
        }
        // Holiday Events
        $holidays = HariLibur::whereBetween('tanggal', [$start, $end])->get();
        foreach ($holidays as $holiday) {
            $events[] = [
                'id' => 'holiday-'.$holiday->id,
                'title' => 'Libur: '.$holiday->nama,
                'start' => $holiday->tanggal->format('Y-m-d'),
                'allDay' => true,
                'extendedProps' => [
                    'calendar' => 'danger',
                    'description' => $holiday->deskripsi ?? 'Libur Nasional',
                ],
            ];
        }

        return response()->json($events);
    }
}
