@php
   $bulanDihitung = $rekap->flatMap(fn ($baris) => array_column($baris['bulanan'], 'bulan'));
   $periodeData = $bulanDihitung->isEmpty()
       ? 'belum ada data'
       : \App\Services\RekapTahunanService::labelPeriode($bulanDihitung->min(), $bulanDihitung->max(), $tahun);
@endphp
<table class="table table-bordered table-sm text-center align-middle">
   <thead class="table-light">
      <tr>
         <th colspan="15" style="text-align: center; font-weight: bold;">REKAP PRESENSI &amp; KEDISIPLINAN KARYAWAN</th>
      </tr>
      <tr>
         <th colspan="15" style="text-align: center;">Periode data: {{ $periodeData }}</th>
      </tr>
      <tr>
         @foreach (['PERIODE', 'NAMA KARYAWAN', 'DIVISI', 'JABATAN', 'HARI KERJA', 'HADIR', 'TERLAMBAT', 'IZIN', 'SAKIT', 'CUTI', 'ALFA', 'NILAI KEHADIRAN (90%)', 'NILAI TEPAT WAKTU (10%)', 'SKOR KEDISIPLINAN', 'PREDIKAT'] as $judul)
            <th style="text-align: center; font-weight: bold; border: 1px solid #000000;">{{ $judul }}</th>
         @endforeach
      </tr>
   </thead>
   <tbody>
      @foreach ($rekap as $baris)
         <tr>
            <td class="text-nowrap" style="border: 1px solid #000000; white-space: nowrap;">{{ $baris['periode'] ?? $tahun }}</td>
            <td class="text-nowrap" style="border: 1px solid #000000; white-space: nowrap;">{{ $baris['nama'] }}</td>
            <td class="text-nowrap" style="border: 1px solid #000000; white-space: nowrap;">{{ $baris['divisi'] }}</td>
            <td class="text-nowrap" style="border: 1px solid #000000; white-space: nowrap;">{{ $baris['jabatan'] }}</td>
            @foreach (['hari_kerja', 'hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alfa', 'nilai_kehadiran', 'nilai_tepat_waktu'] as $kolom)
               <td style="border: 1px solid #000000;">{{ $baris[$kolom] ?? '-' }}</td>
            @endforeach
            <td style="border: 1px solid #000000; font-weight: bold;">{{ $baris['skor'] ?? '-' }}</td>
            <td class="text-nowrap" style="border: 1px solid #000000; font-weight: bold; white-space: nowrap;">{{ $baris['predikat'] ? strtoupper($baris['predikat']) : '-' }}</td>
         </tr>
      @endforeach
   </tbody>
</table>

<table class="table table-bordered table-sm w-auto mt-4">
   <tbody>
      <tr>
         <th colspan="2" style="font-weight: bold;">KETERANGAN:</th>
      </tr>
      @foreach ([
          'NILAI KEHADIRAN' => '(Jumlah Hadir / Total Hari Kerja) x 100',
          'NILAI TEPAT WAKTU' => '100 dikurangi 10 poin per keterlambatan (batas minimum skor ketepatan waktu = 10)',
          'SKOR KEDISIPLINAN' => '(Nilai Kehadiran x 90%) + (Nilai Tepat Waktu x 10%)',
          'PREDIKAT' => '90-100 = SANGAT BAIK | 75-89 = BAIK | < 75 = PERLU PEMBINAAN',
      ] as $istilah => $arti)
         <tr>
            <td style="font-weight: bold;">{{ $istilah }}</td>
            <td>{{ $arti }}</td>
         </tr>
      @endforeach
   </tbody>
</table>
