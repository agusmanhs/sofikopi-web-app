<?php

namespace App\Services;

use App\Helpers\LocationHelper;
use App\Models\Absensi;
use App\Models\ActivityLog;
use App\Models\HariLibur;
use App\Models\Izin;
use App\Models\Pegawai;
use App\Models\Setting;
use App\Models\Shift;
use App\Repositories\AbsensiRepository;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AbsensiService extends BaseService
{
    protected FileUploadService $fileUploadService;

    protected TelegramService $telegramService;

    protected JadwalKerjaService $jadwalKerjaService;

    protected SettingService $settingService;

    /** @var array<string, Collection> */
    protected array $hariLiburMemo = [];

    protected ?array $divisiShiftMinggu = null;

    public function __construct(
        AbsensiRepository $repository,
        FileUploadService $fileUploadService,
        TelegramService $telegramService,
        JadwalKerjaService $jadwalKerjaService,
        SettingService $settingService
    ) {
        parent::__construct($repository);
        $this->fileUploadService = $fileUploadService;
        $this->telegramService = $telegramService;
        $this->jadwalKerjaService = $jadwalKerjaService;
        $this->settingService = $settingService;
    }

    /**
     * Get absensi by pegawai dan tanggal
     */
    public function getByPegawaiTanggal($pegawaiId, string $tanggal)
    {
        return $this->repository->getByPegawaiTanggal($pegawaiId, $tanggal);
    }

    /**
     * Get absensi by pegawai dan bulan
     */
    public function getByPegawaiBulan($pegawaiId, $bulan, $tahun)
    {
        return $this->repository->getByPegawaiBulan($pegawaiId, $bulan, $tahun);
    }

    /**
     * Get list pegawai yang belum absen hari ini
     */
    public function getBelumAbsenHariIni($tanggal = null)
    {
        return $this->repository->getBelumAbsenHariIni($tanggal);
    }

    /**
     * Get absensi hari ini
     */
    public function getAbsensiHariIni($tanggal = null)
    {
        return $this->repository->getAbsensiHariIni($tanggal);
    }

    /**
     * Proses absen masuk
     */
    /**
     * Proses absen masuk
     */
    /**
     * Proses absen masuk
     */
    /**
     * Cegah absen jika pegawai sedang dalam izin/cuti yang sudah di-approve hari ini
     */
    protected function assertTidakSedangIzin(Pegawai $pegawai): void
    {
        if (Izin::where('pegawai_id', $pegawai->id)->approvedOn(today())->exists()) {
            throw new \Exception('Anda sedang cuti/izin pada tanggal ini, tidak dapat melakukan absensi.');
        }
    }

    public function absenMasuk(Pegawai $pegawai, array $data)
    {
        $absensi = $this->denganKunciPegawai($pegawai, fn () => $this->prosesAbsenMasuk($pegawai, $data));

        // Notify Telegram (setelah commit supaya job tidak jalan sebelum data tersimpan)
        $this->telegramService->notifyAbsenMasuk($absensi);

        return $absensi;
    }

    /**
     * Serialisasi absen per pegawai: kirim ganda (double tap, retry jaringan) menunggu
     * request pertama selesai, lalu ditolak sebelum foto diproses.
     */
    protected function denganKunciPegawai(Pegawai $pegawai, callable $callback)
    {
        try {
            return DB::transaction(function () use ($pegawai, $callback) {
                Pegawai::whereKey($pegawai->id)->lockForUpdate()->first();

                return $callback();
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new \Exception('Absen Anda sudah tercatat. Silakan muat ulang halaman.');
        }
    }

    protected function prosesAbsenMasuk(Pegawai $pegawai, array $data)
    {
        $this->assertTidakSedangIzin($pegawai);

        $shiftId = $data['shift_id'] ?? null;
        if (! $shiftId) {
            throw new \Exception('Shift tidak valid.');
        }

        $shift = Shift::find($shiftId);
        if (! $shift || ! $shift->is_aktif) {
            throw new \Exception('Shift tidak ditemukan atau tidak aktif.');
        }

        // CEK JADWAL PER-PEGAWAI (Override tanggal / Pola mingguan)
        // Jika pegawai punya jadwal terkonfigurasi, jadwal tsb menjadi sumber kebenaran:
        // - libur terjadwal (shift null) -> tolak absen
        // - shift yang dipilih tidak sama dengan shift terjadwal -> tolak absen
        // Jika pegawai TIDAK punya jadwal sama sekali, perilaku lama (bebas pilih shift divisi) tetap berlaku.
        $jadwalHariIni = $this->jadwalKerjaService->resolveShiftFor($pegawai, today());
        $adaJadwalPegawai = $jadwalHariIni['scheduled'];

        if ($adaJadwalPegawai) {
            $shiftTerjadwal = $jadwalHariIni['shift'];

            if (! $shiftTerjadwal) {
                throw new \Exception('Hari ini bukan jadwal kerja Anda.');
            }

            if ((int) $shiftTerjadwal->id !== (int) $shift->id) {
                throw new \Exception("Shift tidak sesuai jadwal Anda hari ini (Jadwal: {$shiftTerjadwal->nama}).");
            }
        }

        // REVISI USER: Perbolehkan masuk shift baru meskipun shift sebelumnya belum pulang (irisan),
        // jadi sesi yang masih "menggantung" tidak dicek.

        // Check apakah sudah absen masuk untuk shift ini (untuk mencegah double entry di shift yang sama)
        // REVISI: Hanya cek sesi hari ini. Sesi kemarin yang lupa checkout dianggap hangus/alpha.
        $existing = Absensi::where('pegawai_id', $pegawai->id)
            ->where('shift_id', $shiftId)
            ->onDate(today()) // Pastikan hanya cek tanggal hari ini
            ->first();

        if ($existing) {
            throw new \Exception('Anda sudah absen masuk pada shift ini hari ini.');
        }

        // CEK HARI LIBUR
        // REVISI: Cek apakah hari ini libur untuk divisi/shift ini
        $hariLibur = HariLibur::whereDate('tanggal', today())->first();
        if ($hariLibur) {
            $isTargetLibur = $hariLibur->is_all_divisi ||
                (is_array($hariLibur->divisi_ids) && in_array($pegawai->divisi_id, $hariLibur->divisi_ids));

            if ($isTargetLibur && $shift->ikut_libur) {
                throw new \Exception("Hari ini libur: {$hariLibur->nama}. Shift '{$shift->nama}' tidak diizinkan absen.");
            }
        }

        // CEK HARI KERJA (Sesuai kolom hari_kerja)
        // Dilewati jika pegawai punya jadwal per-pegawai terkonfigurasi (sudah divalidasi di atas,
        // jadwal per-pegawai menggantikan guard hari_kerja milik shift secara umum).
        if (! $adaJadwalPegawai) {
            $namaHariIni = now()->format('l'); // Monday, Tuesday, etc.
            if ($shift->hari_kerja && ! in_array($namaHariIni, $shift->hari_kerja)) {
                throw new \Exception("Hari ini ({$namaHariIni}) bukan jadwal hari kerja untuk shift '{$shift->nama}'.");
            }
        }

        // VALIDASI WAKTU MASUK
        $now = now();
        $jamMasuk = Carbon::parse($shift->jam_masuk->format('H:i:s'));
        $jamPulang = Carbon::parse($shift->jam_pulang->format('H:i:s'));

        // Handle Cross-Day Shift (Misal: 20:00 - 04:00)
        $isCrossDay = $shift->is_cross_day;

        // 1. Tidak boleh absen terlalu awal (N jam sebelum shift mulai, dari Pengaturan Absensi)
        $jamDibuka = $this->settingService->getJam(Setting::KEY_BATAS_ABSEN_DIBUKA_JAM);
        $batasAwal = $jamMasuk->copy()->subHours($jamDibuka);
        if ($now->lt($batasAwal)) {
            throw new \Exception('Absen masuk belum dibuka untuk shift ini (Dibuka: '.$batasAwal->format('H:i').').');
        }

        // 2. Batas absen masuk: N jam setelah jam masuk shift (dari Pengaturan Absensi)
        $jamBatasMasuk = $this->settingService->getJam(Setting::KEY_BATAS_ABSEN_MASUK_JAM);
        $batasAkhirMasuk = $jamMasuk->copy()->addHours($jamBatasMasuk);
        if (! $isCrossDay) {
            // Non cross-day: cek langsung
            if ($now->gt($batasAkhirMasuk)) {
                throw new \Exception('Waktu absen masuk sudah ditutup (Batas: '.$batasAkhirMasuk->format('H:i').'). Silakan hubungi atasan Anda.');
            }
        } else {
            // Cross-day: pastikan perbandingan waktunya benar melewati tengah malam
            if ($now->gt($batasAkhirMasuk) && $now->lt($jamPulang->copy()->addDay())) {
                throw new \Exception('Waktu absen masuk sudah ditutup (Batas: '.$batasAkhirMasuk->format('H:i').'). Silakan hubungi atasan Anda.');
            }
        }

        // Validasi lokasi
        $validasiLokasi = $this->validateLocation(
            $pegawai,
            $data['latitude'],
            $data['longitude']
        );

        if (! $validasiLokasi['valid']) {
            throw new \Exception($validasiLokasi['message']);
        }

        // Determine status (Hadir/Terlambat) based on selected shift
        $status = $this->determineStatusByShift($pegawai, $shift, now());

        // Upload foto
        $fotoPath = null;
        if (isset($data['foto'])) {
            $media = $this->fileUploadService->upload($data['foto'], 'absensi/masuk', 'public', [
                'width' => 640,
                'height' => 480,
                'quality' => 70,
            ]);
            $fotoPath = $media->path;
        }

        // Create absensi
        $absensiData = [
            'pegawai_id' => $pegawai->id,
            'shift_id' => $shiftId,
            'tanggal' => today(),
            'jam_masuk' => now()->format('H:i:s'),
            'foto_masuk' => $fotoPath,
            'latitude_masuk' => $data['latitude'],
            'longitude_masuk' => $data['longitude'],
            'lokasi_masuk' => $validasiLokasi['kantor_nama'] ?? null,
            'device_masuk' => $data['device'] ?? request()->header('User-Agent'),
            'status' => $status,
        ];

        try {
            $absensi = $this->create($absensiData);
        } catch (\Throwable $e) {
            if ($fotoPath) {
                Storage::disk('public')->delete($fotoPath);
            }

            throw $e;
        }

        // Relasi sudah di tangan: log dan notifikasi tidak perlu memuatnya lagi
        $absensi->setRelation('pegawai', $pegawai)->setRelation('shift', $shift);

        $lokasi = $validasiLokasi['kantor_nama'] ?? '-';
        $this->catatLog(
            'absen_masuk',
            $pegawai,
            $absensi,
            "{$pegawai->nama_lengkap} absen masuk {$absensiData['jam_masuk']} ({$status}), shift {$shift->nama}, lokasi {$lokasi}",
            [
                'tanggal' => today()->toDateString(),
                'shift' => $shift->nama,
                'jam' => $absensiData['jam_masuk'],
                'status' => $status,
                'lokasi' => $lokasi,
                'jarak_meter' => isset($validasiLokasi['distance']) ? round($validasiLokasi['distance']) : null,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'device' => $absensiData['device_masuk'],
            ]
        );

        return $absensi;
    }

    /**
     * Proses absen pulang
     */
    public function absenPulang(Pegawai $pegawai, array $data)
    {
        $absensi = $this->denganKunciPegawai($pegawai, fn () => $this->prosesAbsenPulang($pegawai, $data));

        // Notify Telegram (setelah commit)
        $this->telegramService->notifyAbsenPulang($absensi);

        return $absensi;
    }

    protected function prosesAbsenPulang(Pegawai $pegawai, array $data)
    {
        $this->assertTidakSedangIzin($pegawai);

        // Check apakah sudah absen masuk hari ini
        // PERBAIKAN: Harus mencari absensi yang OPEN (masuk tapi belum pulang)

        $shiftId = $data['shift_id'] ?? null;

        $query = Absensi::where('pegawai_id', $pegawai->id)
            ->whereNotNull('jam_masuk')
            ->whereNull('jam_pulang');

        if ($shiftId) {
            $query->where('shift_id', $shiftId);
        }

        // Cari sesi terbaru yang belum pulang
        $existing = $query->orderBy('tanggal', 'desc')->orderBy('jam_masuk', 'desc')->first();

        if (! $existing) {
            throw new \Exception('Tidak ditemukan data absen masuk yang aktif (belum pulang)'.($shiftId ? ' untuk shift ini.' : '.'));
        }

        // VALIDASI STRICT SAME DAY
        // Jika tanggal absensi TIDAK sama dengan hari ini, tolak.
        // KECUALI jika shift tersebut adalah CROSS DAY
        if (! $existing->tanggal->isToday()) {
            $shift = $existing->shift;
            if (! $shift || ! $shift->is_cross_day) {
                throw new \Exception('Maaf, Anda tidak dapat melakukan absen pulang karena sudah berganti hari. Sesi tanggal '.$existing->tanggal->format('d-m-Y').' dianggap tidak lengkap (Alpha).');
            }

            // Untuk Cross Day, maksimal pulang adalah jam yang ditentukan (misal jam 01:00 pagi besoknya)
            // Jadi jika ini hari Senin, dan dia masuk hari Minggu (Cross Day), ini valid.
        }

        // VALIDASI WAKTU PULANG
        $shift = $existing->shift;
        if ($shift) {
            $now = now();

            // Perbaikan logic cross-day: jam pulang harus berbasis pada tanggal absen masuk
            $jamPulang = Carbon::parse($existing->tanggal->format('Y-m-d').' '.$shift->jam_pulang->format('H:i:s'));

            if ($shift->is_cross_day) {
                // Jam pulang adalah besoknya dari tanggal jam masuk
                $jamPulang->addDay();
            }

            // VALIDASI BATAS MAKSIMAL: N jam setelah jam pulang shift (dari Pengaturan Absensi)
            $batasMaksimalPulang = $jamPulang->copy()->addHours(
                $this->settingService->getJam(Setting::KEY_BATAS_ABSEN_PULANG_JAM)
            );

            if ($now->gt($batasMaksimalPulang)) {
                throw new \Exception('Waktu absen pulang sudah melewati batas maksimal. Batas pulang: '.$batasMaksimalPulang->format('H:i'));
            }

            // Jika pulang lebih awal, keterangan wajib ada
            if ($now->lt($jamPulang)) {
                if (empty($data['keterangan'])) {
                    throw new \Exception('Anda pulang lebih awal (Jadwal: '.$jamPulang->format('H:i').'). Harap berikan alasan pulang.');
                }
            }
        }

        // Validasi lokasi
        $validasiLokasi = $this->validateLocation(
            $pegawai,
            $data['latitude'],
            $data['longitude']
        );

        if (! $validasiLokasi['valid']) {
            throw new \Exception($validasiLokasi['message']);
        }

        // Upload foto
        $fotoPath = null;
        if (isset($data['foto'])) {
            $media = $this->fileUploadService->upload($data['foto'], 'absensi/pulang', 'public', [
                'width' => 640,
                'height' => 480,
                'quality' => 70,
            ]);
            $fotoPath = $media->path;
        }

        // Update absensi
        $existing->update([
            'jam_pulang' => now()->format('H:i:s'),
            'foto_pulang' => $fotoPath,
            'latitude_pulang' => $data['latitude'],
            'longitude_pulang' => $data['longitude'],
            'lokasi_pulang' => $validasiLokasi['kantor_nama'] ?? null,
            'device_pulang' => $data['device'] ?? request()->header('User-Agent'),
            'keterangan' => $data['keterangan'] ?? $existing->keterangan,
        ]);

        $absensi = $existing->fresh();
        $absensi->setRelation('shift', $existing->shift)->setRelation('pegawai', $pegawai);

        $lokasi = $validasiLokasi['kantor_nama'] ?? '-';
        $jamPulangAbsen = now()->format('H:i:s');
        $namaShift = $absensi->shift?->nama ?? '-';
        $this->catatLog(
            'absen_pulang',
            $pegawai,
            $absensi,
            "{$pegawai->nama_lengkap} absen pulang {$jamPulangAbsen}, shift {$namaShift}, lokasi {$lokasi}",
            [
                'tanggal' => $absensi->tanggal->toDateString(),
                'shift' => $namaShift,
                'jam' => $jamPulangAbsen,
                'jam_masuk' => $absensi->jam_masuk?->format('H:i:s'),
                'lokasi' => $lokasi,
                'jarak_meter' => isset($validasiLokasi['distance']) ? round($validasiLokasi['distance']) : null,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'keterangan' => $data['keterangan'] ?? null,
                'device' => $data['device'] ?? request()->header('User-Agent'),
            ]
        );

        return $absensi;
    }

    /**
     * Catat absen ke activity log; kegagalan mencatat tidak boleh menggagalkan absen
     */
    protected function catatLog(string $action, Pegawai $pegawai, Absensi $absensi, string $deskripsi, array $properties): void
    {
        try {
            ActivityLog::create([
                'user_id' => $pegawai->user_id,
                'user_name' => $pegawai->nama_lengkap,
                'action' => $action,
                'module' => 'absensi',
                'description' => $deskripsi,
                'subject_type' => Absensi::class,
                'subject_id' => $absensi->id,
                'properties' => $properties,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Validasi lokasi pegawai
     */
    public function validateLocation(Pegawai $pegawai, $latitude, $longitude): array
    {
        // Get lokasi yang diizinkan untuk pegawai
        $lokasiDiizinkan = $pegawai->lokasiAbsenAktif()->get();

        // Jika tidak ada lokasi yang di-assign, gunakan kantor utama
        if ($lokasiDiizinkan->isEmpty() && $pegawai->kantor) {
            $lokasiDiizinkan = collect([$pegawai->kantor]);
        }

        if ($lokasiDiizinkan->isEmpty()) {
            return [
                'valid' => false,
                'message' => 'Tidak ada lokasi absensi yang ditentukan untuk Anda.',
            ];
        }

        // Check apakah dalam radius salah satu lokasi
        $locations = $lokasiDiizinkan->map(fn ($k) => [
            'id' => $k->id,
            'nama' => $k->nama,
            'latitude' => $k->latitude,
            'longitude' => $k->longitude,
            'radius_meter' => $k->radius_meter,
        ])->toArray();

        $nearest = LocationHelper::getNearestLocation($latitude, $longitude, $locations);

        if (! $nearest) {
            return [
                'valid' => false,
                'message' => 'Gagal memvalidasi lokasi.',
            ];
        }

        if (! $nearest['is_within_radius']) {
            $distance = LocationHelper::formatDistance($nearest['distance']);

            return [
                'valid' => false,
                'message' => "Anda berada di luar radius absensi. Jarak ke {$nearest['location']['nama']}: {$distance} (Radius: {$nearest['location']['radius_meter']}m)",
                'distance' => $nearest['distance'],
                'kantor_nama' => $nearest['location']['nama'],
            ];
        }

        return [
            'valid' => true,
            'message' => 'Lokasi valid.',
            'distance' => $nearest['distance'],
            'kantor_id' => $nearest['location']['id'],
            'kantor_nama' => $nearest['location']['nama'],
        ];
    }

    /**
     * Determine status kehadiran (Hadir/Terlambat)
     */
    protected function determineStatus(Pegawai $pegawai, Carbon $waktuAbsen): string
    {
        $shift = $pegawai->shift;
        $divisi = $pegawai->divisi;

        // Jika tidak punya shift, atau shift tidak punya jam masuk, anggap Hadir
        if (! $shift || ! $shift->jam_masuk) {
            return 'Tepat Waktu';
        }

        // Ambil jam masuk dari shift
        $jamMasuk = Carbon::parse($shift->jam_masuk->format('H:i:s'));

        // Toleransi tetap dari divisi
        $toleransi = $divisi->toleransi_terlambat ?? 0;
        $jamMasukDenganToleransi = $jamMasuk->copy()->addMinutes($toleransi);

        $waktuAbsenTime = Carbon::parse($waktuAbsen->format('H:i:s'));

        if ($waktuAbsenTime->gt($jamMasukDenganToleransi)) {
            return 'Terlambat';
        }

        return 'Tepat Waktu';
    }

    /**
     * Determine status kehadiran (Hadir/Terlambat) based on specific shift
     */
    protected function determineStatusByShift(Pegawai $pegawai, $shift, Carbon $waktuAbsen): string
    {
        // Jika shift tidak punya jam masuk, anggap Hadir
        if (! $shift || ! $shift->jam_masuk) {
            return 'Tepat Waktu';
        }

        // Ambil jam masuk dari shift
        $jamMasuk = Carbon::parse($shift->jam_masuk->format('H:i:s'));

        // Toleransi tetap dari divisi pegawai (atau bisa di-override per shift nantinya)
        $divisi = $pegawai->divisi;
        $toleransi = $divisi->toleransi_terlambat ?? 0;

        $jamMasukDenganToleransi = $jamMasuk->copy()->addMinutes($toleransi);
        $waktuAbsenTime = Carbon::parse($waktuAbsen->format('H:i:s'));

        if ($waktuAbsenTime->gt($jamMasukDenganToleransi)) {
            return 'Terlambat';
        }

        return 'Tepat Waktu';
    }

    /**
     * Get rekap absensi per divisi
     */
    public function getRekapPerDivisi(?string $startDate = null, ?string $endDate = null)
    {
        $startDate = $startDate ?? today()->toDateString();
        $endDate = $endDate ?? $startDate;

        $query = DB::table('absensis')
            ->join('pegawais', 'absensis.pegawai_id', '=', 'pegawais.id')
            ->join('divisis', 'pegawais.divisi_id', '=', 'divisis.id')
            ->leftJoin('shifts', 'absensis.shift_id', '=', 'shifts.id')
            ->whereBetween('absensis.tanggal', [$startDate, $endDate])
            ->select(
                'divisis.id',
                'divisis.nama as divisi',
                DB::raw('COUNT(absensis.id) as total_sesi'),
                DB::raw("COUNT(DISTINCT CASE WHEN absensis.status = 'Tepat Waktu' AND absensis.jam_pulang IS NOT NULL THEN absensis.pegawai_id END) as hadir"),
                DB::raw("COUNT(DISTINCT CASE WHEN absensis.status = 'Terlambat' AND absensis.jam_pulang IS NOT NULL THEN absensis.pegawai_id END) as terlambat"),
                DB::raw("COUNT(DISTINCT CASE WHEN absensis.status IN ('Izin', 'Cuti', 'Sakit') THEN absensis.pegawai_id END) as izin"),
                DB::raw('SUM(
                    CASE 
                        WHEN absensis.jam_masuk IS NOT NULL AND absensis.jam_pulang IS NOT NULL THEN
                            CASE 
                                WHEN absensis.jam_pulang < absensis.jam_masuk THEN
                                    TIMESTAMPDIFF(MINUTE, absensis.jam_masuk, DATE_ADD(absensis.jam_pulang, INTERVAL 1 DAY))
                                ELSE
                                    TIMESTAMPDIFF(MINUTE, absensis.jam_masuk, absensis.jam_pulang)
                            END
                        ELSE 0 
                    END
                ) as total_menit')
            )
            ->groupBy('divisis.id', 'divisis.nama');

        $data = $query->get();

        return $data->map(function ($item) {
            $jam = floor($item->total_menit / 60);
            $menit = $item->total_menit % 60;
            $item->total_jam_format = "{$jam} Jam".($menit > 0 ? " {$menit} Menit" : '');

            return $item;
        });
    }

    /**
     * Get statistik absensi
     */
    public function getStatistik(?string $tanggal = null, ?Collection $absensis = null, ?int $belumAbsen = null)
    {
        $tanggal = $tanggal ?? today()->toDateString();
        $totalPegawai = Pegawai::aktif()->count();

        // Dashboard sudah memuat absensi hari itu dan daftar belum absen; pakai ulang, jangan query lagi
        $absensis ??= Absensi::onDate($tanggal)->get();

        return [
            'total_pegawai' => $totalPegawai,
            'sudah_absen' => $absensis->whereNotNull('jam_masuk')->unique('pegawai_id')->count(),
            'belum_absen' => $belumAbsen ?? $this->repository->getBelumAbsenHariIni($tanggal)->count(),
            'hadir' => $absensis->where('status', 'Tepat Waktu')->whereNotNull('jam_pulang')->unique('pegawai_id')->count(),
            'terlambat' => $absensis->where('status', 'Terlambat')->unique('pegawai_id')->count(),
            'izin' => $absensis->whereIn('status', ['Izin', 'Cuti', 'Sakit'])->count(),
        ];
    }

    /**
     * Get statistik absensi untuk satu pegawai dalam satu bulan
     */
    public function getStatistikPegawai($pegawaiId, $bulan, $tahun, ?Pegawai $pegawai = null, ?Collection $absensis = null, ?string $sejak = null)
    {
        // Rekap/export sudah memuat pegawai (+shift) dan absensi bulan itu sekali untuk semua
        // pegawai; kirim di sini agar tidak ada query per pegawai. Absensi harus memuat relasi shift.
        $pegawai ??= Pegawai::with('shift')->find($pegawaiId);
        $shift = $pegawai ? $pegawai->shift : null;

        $absensis = $absensis !== null
            ? $absensis->sortByDesc('tanggal')->values()
            : $this->repository->getByPegawaiBulan($pegawaiId, $bulan, $tahun);

        // Toleransi pulang (jam) dibaca sekali, dipakai semua closure rekap di bawah
        // agar penentuan Alpha/Hadir konsisten dengan validasi di absenPulang().
        $jamToleransiPulang = $this->settingService->getJam(Setting::KEY_BATAS_ABSEN_PULANG_JAM);

        // Hitung total hari kerja efektif (Termasuk Hari Ini)
        $detailHariKerja = $this->getDetailHariKerjaForEmployee($pegawai, $bulan, $tahun);
        $totalHariKerja = $detailHariKerja['total'];

        // Hari Aktif (Hadir/Telat/Izin yang Sah)
        $daysActive = $absensis->filter(function ($item) use ($jamToleransiPulang) {
            $allIzinTypes = ['Izin', 'Sakit', 'Cuti', 'Izin Pribadi', 'Cuti Tahunan', 'Cuti Melahirkan', 'Cuti Menikah', 'Cuti Duka', 'Dinas Luar Kota'];
            if (in_array($item->status, $allIzinTypes)) {
                return true;
            }

            // Hadir/Telat harus ada jam_pulang (Tuntas) ATAU masih dalam toleransi jam kerja
            if (! is_null($item->jam_pulang)) {
                return true;
            }

            if (! is_null($item->jam_masuk) && $item->shift) {
                // Tentukan batas kepulangan (N jam setelah shift selesai)
                $batasPulang = Carbon::parse($item->tanggal->format('Y-m-d').' '.$item->shift->jam_pulang->format('H:i:s'));
                if ($item->shift->is_cross_day) {
                    $batasPulang->addDay();
                }
                $batasPulang->addHours($jamToleransiPulang);

                // Jika SEKARANG belum melewati batas kepulangan, anggap sebagai Hadir sementara (Active)
                if (now()->lte($batasPulang)) {
                    return true;
                }

                // Jika sudah melewati batas dan belum absen pulang, berarti tidak dihitung hadir (Alpha)
            }

            return false;
        })->unique(fn ($i) => $i->tanggal->format('Y-m-d'))->count();

        // Hanya izin yang sudah di-approve yang sah. Izin Pending TIDAK menggugurkan alpha
        // (hari tetap dihitung alpha sampai izin disetujui & record absensi izin dibuat).
        $pendingIzinDates = [];

        // Hitung Alpha (Hari Kerja yang tidak ada di rekaman absensi MASUK dan PULANG yang lengkap)
        $datesWithPresence = $absensis->filter(function ($item) use ($jamToleransiPulang) {
            $allIzinTypes = ['Izin', 'Sakit', 'Cuti', 'Izin Pribadi', 'Cuti Tahunan', 'Cuti Melahirkan', 'Cuti Menikah', 'Cuti Duka', 'Dinas Luar Kota'];
            // 1. Jika statusnya izin/cuti resmi yang sah, dianggap hadir (bukan alpha)
            if (in_array($item->status, $allIzinTypes)) {
                return true;
            }

            // 2. Jika sudah ada absen pulang, aman.
            if (! is_null($item->jam_pulang)) {
                return true;
            }

            // 3. Jika baru absen masuk SAJA form hari sebelumnya atau hari ini, cek toleransi kepulangan
            if (! is_null($item->jam_masuk) && $item->shift) {
                $batasPulang = Carbon::parse($item->tanggal->format('Y-m-d').' '.$item->shift->jam_pulang->format('H:i:s'));
                if ($item->shift->is_cross_day) {
                    $batasPulang->addDay();
                }
                $batasPulang->addHours($jamToleransiPulang);

                // Jika sekarang belum melewati batas pulang, JANGAN hitung Alpha dulu (Dianggap Hadir/Pending)
                if (now()->lte($batasPulang)) {
                    return true;
                }
            }

            // Jika sudah lewat toleransi pulang dan dia belum klik absen pulang, GUGUR (Alpha)
            return false;
        })->pluck('tanggal')->map(fn ($d) => $d->format('Y-m-d'))->toArray();

        // Gabungkan dengan tanggal izin pending agar tidak dianggap Alpha
        $datesWithPresence = array_unique(array_merge($datesWithPresence, $pendingIzinDates));

        // Cari tanggal yang harusnya kerja tapi tidak ada di datesWithPresence
        $alphaDates = [];
        $todayStr = today()->toDateString();
        foreach ($detailHariKerja['working_dates'] as $workingDate) {
            if ($sejak && $workingDate < $sejak) {
                continue;
            }

            // JANGAN hitung Alpha untuk hari ini jika belum lewat (biar tidak kaget Alpha di pagi hari)
            if ($workingDate === $todayStr) {
                if (in_array($workingDate, $datesWithPresence)) {
                    continue;
                }

                // Jika belum ada record, skip hari ini (Alpha baru dihitung besok)
                continue;
            }

            if (! in_array($workingDate, $datesWithPresence)) {
                $alphaDates[] = $workingDate;
            }
        }

        // Shift 7 hari (libur bergilir): masuk di luar Senin-Sabtu/hari libur menggantikan hari yang kosong
        $hariPengganti = [];
        if ($this->liburBergilir($pegawai)) {
            $hariPengganti = $absensis->toBase()->whereNotNull('jam_masuk')
                ->map(fn ($item) => $item->tanggal->format('Y-m-d'))
                ->intersect($datesWithPresence)
                ->diff($detailHariKerja['working_dates'])
                ->unique()->values()->all();
            $alphaDates = $this->gantiAlpha($alphaDates, $hariPengganti);
        }

        $alphaCount = count($alphaDates);

        $tepatWaktu = $absensis->filter(function ($item) use ($jamToleransiPulang) {
            if (! in_array($item->status, ['Tepat Waktu', 'Hadir'])) {
                return false;
            }
            if (! is_null($item->jam_pulang)) {
                return true;
            } // Udah pulang ya dihitung hadir

            // Cek toleransi jika gantung
            if (! is_null($item->jam_masuk) && $item->shift) {
                $batasPulang = Carbon::parse($item->tanggal->format('Y-m-d').' '.$item->shift->jam_pulang->format('H:i:s'));
                if ($item->shift->is_cross_day) {
                    $batasPulang->addDay();
                }
                $batasPulang->addHours($jamToleransiPulang);
                if (now()->lte($batasPulang)) {
                    return true;
                } // Masih aktif
            }

            return false;
        })->unique(fn ($i) => $i->tanggal->format('Y-m-d'))->count();

        $terlambat = $absensis->filter(function ($item) use ($jamToleransiPulang) {
            if ($item->status !== 'Terlambat') {
                return false;
            }
            if (! is_null($item->jam_pulang)) {
                return true;
            }

            // Cek toleransi
            if (! is_null($item->jam_masuk) && $item->shift) {
                $batasPulang = Carbon::parse($item->tanggal->format('Y-m-d').' '.$item->shift->jam_pulang->format('H:i:s'));
                if ($item->shift->is_cross_day) {
                    $batasPulang->addDay();
                }
                $batasPulang->addHours($jamToleransiPulang);
                if (now()->lte($batasPulang)) {
                    return true;
                }
            }

            return false;
        })->unique(fn ($i) => $i->tanggal->format('Y-m-d'))->count();

        $dinasWork = $absensis->filter(fn ($item) => in_array($item->status, ['Dinas Luar Kota', 'Tugas']))->unique(fn ($i) => $i->tanggal->format('Y-m-d'))->count();

        // Sesuai Request: Record yang ada Jam Masuk (meskipun statusnya Izin/Info) harus masuk hitungan Hadir
        $othersWithJam = $absensis->filter(function ($item) use ($jamToleransiPulang) {
            $sudahDihitung = in_array($item->status, ['Tepat Waktu', 'Hadir', 'Terlambat', 'Dinas Luar Kota', 'Tugas']);
            if ($sudahDihitung || is_null($item->jam_masuk)) {
                return false;
            }

            // Cek syarat lengkap (ada pulang atau masih toleransi)
            if (! is_null($item->jam_pulang)) {
                return true;
            }
            if ($item->shift) {
                $batasPulang = Carbon::parse($item->tanggal->format('Y-m-d').' '.$item->shift->jam_pulang->format('H:i:s'));
                if ($item->shift->is_cross_day) {
                    $batasPulang->addDay();
                }
                $batasPulang->addHours($jamToleransiPulang);
                if (now()->lte($batasPulang)) {
                    return true;
                }
            }

            return false;
        })->unique(fn ($i) => $i->tanggal->format('Y-m-d'))->count();

        return [
            'hadir' => $tepatWaktu + $terlambat + $dinasWork + $othersWithJam, // Total Hadir Fisik / Berjam-jam
            'tepat_waktu' => $tepatWaktu,
            'terlambat' => $terlambat,
            'izin' => collect(array_merge(
                $absensis->whereIn('status', ['Izin', 'Sakit', 'Cuti', 'Izin Pribadi', 'Cuti Tahunan', 'Cuti Melahirkan', 'Cuti Menikah', 'Cuti Duka', 'Dinas Luar Kota'])->pluck('tanggal')->map(fn ($d) => $d->format('Y-m-d'))->toArray(),
                $pendingIzinDates
            ))->unique()->count(),
            'cepat_pulang' => $absensis->filter(function ($item) {
                if (! $item->jam_pulang || ! $item->shift) {
                    return false;
                }
                $jam_pulang = Carbon::parse($item->jam_pulang->format('H:i:s'));
                $shift_pulang = Carbon::parse($item->shift->jam_pulang->format('H:i:s'));

                return $jam_pulang->lt($shift_pulang);
            })->count(),
            'alfa' => $alphaCount,
            'alpha_dates' => $alphaDates,
            'hari_pengganti' => $hariPengganti,
            'total_hari_kerja' => $totalHariKerja,
        ];
    }

    /**
     * Pegawai yang shiftnya (terdaftar, atau shift divisinya) mencakup hari Minggu.
     * Targetnya Senin-Sabtu, hari liburnya boleh hari apa saja.
     */
    protected function liburBergilir(?Pegawai $pegawai): bool
    {
        if (! $pegawai) {
            return false;
        }

        if ($pegawai->shift) {
            return in_array('Sunday', (array) $pegawai->shift->hari_kerja);
        }

        $this->divisiShiftMinggu ??= Shift::where('is_aktif', true)->get()
            ->filter(fn (Shift $shift) => in_array('Sunday', (array) $shift->hari_kerja))
            ->pluck('divisi_id')->all();

        return in_array($pegawai->divisi_id, $this->divisiShiftMinggu);
    }

    /**
     * Tiap hari pengganti menghapus satu tanggal alpha yang paling dekat dengannya.
     */
    private function gantiAlpha(array $alphaDates, array $hariPengganti): array
    {
        sort($hariPengganti);

        foreach ($hariPengganti as $pengganti) {
            if (! $alphaDates) {
                break;
            }

            $jarak = array_map(fn ($tanggal) => abs(strtotime($tanggal) - strtotime($pengganti)), $alphaDates);
            unset($alphaDates[array_search(min($jarak), $jarak)]);
            $alphaDates = array_values($alphaDates);
        }

        return $alphaDates;
    }

    /**
     * Helper untuk hitung target hari kerja sampai kemarin saja
     */
    private function getHariKerjaEfektifSampaiKemarin($bulan, $tahun, $excludeSundays)
    {
        $start = Carbon::createFromDate($tahun, $bulan, 1)->startOfMonth();
        $end = Carbon::today()->subDay();

        // Jika kita sedang melihat bulan lalu, gunakan akhir bulan tersebut
        $bulanLalu = Carbon::createFromDate($tahun, $bulan, 1)->endOfMonth();
        if ($end->gt($bulanLalu)) {
            $end = $bulanLalu;
        }

        // Kalau tanggal 1 bulan ini saja belum sampai kemarin (Awal bulan)
        if ($end->lt($start)) {
            return 0;
        }

        return $this->getHariKerjaEfektifDenganEnd($start, $end, $excludeSundays);
    }

    private function getHariKerjaEfektifDenganEnd($start, $end, $excludeSundays)
    {
        $holidays = HariLibur::whereBetween('tanggal', [$start->format('Y-m-d'), $end->format('Y-m-d')])->pluck('tanggal')->map(fn ($d) => $d->format('Y-m-d'))->toArray();
        $count = 0;
        $current = $start->copy();
        while ($current <= $end) {
            $isHoliday = in_array($current->format('Y-m-d'), $holidays);
            $isSunday = $current->isSunday();
            if (! $isHoliday && ! ($excludeSundays && $isSunday)) {
                $count++;
            }
            $current->addDay();
        }

        return $count;
    }

    /**
     * Hari libur dalam rentang, dibaca sekali per request untuk rentang yang sama
     * (rekap menghitung hari kerja untuk setiap pegawai).
     */
    protected function hariLiburAntara(Carbon $start, Carbon $end): Collection
    {
        $key = $start->format('Y-m-d').'|'.$end->format('Y-m-d');

        return $this->hariLiburMemo[$key] ??= HariLibur::whereBetween('tanggal', [
            $start->format('Y-m-d'),
            $end->format('Y-m-d'),
        ])->get();
    }

    /**
     * Hitung hari kerja efektif (tidak termasuk sabtu, minggu, dan hari libur)
     */
    public function getHariKerjaEfektif($bulan, $tahun, $excludeSundays = false)
    {
        return $this->getDetailHariKerja($bulan, $tahun, $excludeSundays)['total'];
    }

    public function getDetailHariKerja($bulan, $tahun, $excludeSundays = false)
    {
        $start = Carbon::createFromDate($tahun, $bulan, 1)->startOfMonth();
        $end = Carbon::createFromDate($tahun, $bulan, 1)->endOfMonth();

        if ($tahun == now()->year && $bulan == now()->month) {
            $end = now();
        }

        $holidays = $this->hariLiburAntara($start, $end);

        $details = [
            'total' => 0,
            'holidays' => $holidays,
            'period_end' => $end,
            'working_dates' => [],
            'sundays' => [],
        ];

        $current = $start->copy();
        while ($current <= $end) {
            $dateStr = $current->format('Y-m-d');

            // Cek holiday (Global) - Gunakan format string agar perbandingan collection mantap
            $isHoliday = $holidays->filter(function ($h) use ($current) {
                return $h->tanggal->format('Y-m-d') == $current->format('Y-m-d');
            })->isNotEmpty();
            $isSunday = $current->isSunday();

            if ($isSunday) {
                $details['sundays'][] = $dateStr;
            }

            if (! $isHoliday && ! ($excludeSundays && $isSunday)) {
                $details['total']++;
                $details['working_dates'][] = $dateStr;
            }
            $current->addDay();
        }

        return $details;
    }

    /**
     * Hitung detail hari kerja spesifik untuk satu orang pegawai
     */
    public function getDetailHariKerjaForEmployee($pegawai, $bulan, $tahun)
    {
        $start = Carbon::createFromDate($tahun, $bulan, 1)->startOfMonth();
        $end = Carbon::createFromDate($tahun, $bulan, 1)->endOfMonth();

        if ($tahun == now()->year && $bulan == now()->month) {
            $end = now();
        }

        $shift = $pegawai ? $pegawai->shift : null;
        // Shift tanpa hari_kerja (null) diperlakukan seperti pegawai tanpa shift: Senin-Sabtu
        $hariKerjaSesuaiShift = $shift && is_array($shift->hari_kerja) && ! $this->liburBergilir($pegawai)
            ? $shift->hari_kerja
            : ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        $holidays = $this->hariLiburAntara($start, $end);

        $details = [
            'total' => 0,
            'working_dates' => [],
        ];

        $current = $start->copy();
        while ($current <= $end) {
            $dateStr = $current->format('Y-m-d');

            // 1. Cek apakah ini hari kerja di shift-nya
            $namaHari = $current->format('l');
            $isJadwalKerja = in_array($namaHari, $hariKerjaSesuaiShift);

            if ($isJadwalKerja) {
                // 2. Cek apakah ini hari libur untuk dia
                $holidayToday = $holidays->first(fn ($h) => $h->tanggal->format('Y-m-d') == $dateStr);
                $isHolidayForHim = false;

                if ($holidayToday) {
                    // Jika Libur Nasional (Semua Divisi), atau divisi pegawai masuk dalam daftar libur
                    $isTargetHoliday = $holidayToday->is_all_divisi ||
                        (is_array($holidayToday->divisi_ids) && in_array($pegawai->divisi_id, $holidayToday->divisi_ids));

                    if ($isTargetHoliday) {
                        // Jika pegawai punya shift, cek pengaturan ikut_libur.
                        // Jika tidak punya shift, default dianggap ikut libur nasional.
                        if (! $shift || $shift->ikut_libur) {
                            $isHolidayForHim = true;
                        }
                    }
                }

                if (! $isHolidayForHim) {
                    $details['total']++;
                    $details['working_dates'][] = $dateStr;
                }
            }
            $current->addDay();
        }

        return $details;
    }
}
