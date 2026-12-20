<table>
   <thead>
      <tr>
         @foreach (['NAMA KARYAWAN', 'BULAN', 'HARI KERJA', 'HADIR', 'TERLAMBAT', 'IZIN', 'SAKIT', 'CUTI', 'ALFA', 'NILAI KEHADIRAN', 'NILAI TEPAT WAKTU', 'SKOR'] as $judul)
            <th style="font-weight: bold; border: 1px solid #000000;">{{ $judul }}</th>
         @endforeach
      </tr>
   </thead>
   <tbody>
      @foreach ($rekap as $baris)
         @foreach ($baris['bulanan'] as $bulan)
            <tr>
               <td style="border: 1px solid #000000;">{{ $baris['nama'] }}</td>
               <td style="border: 1px solid #000000;">{{ \Carbon\Carbon::create($tahun, $bulan['bulan'], 1)->locale('id')->isoFormat('MMMM') }}</td>
               @foreach (['hari_kerja', 'hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alfa'] as $kolom)
                  <td style="border: 1px solid #000000;">{{ $bulan[$kolom] }}</td>
               @endforeach
               @foreach (['kehadiran', 'tepat_waktu', 'skor'] as $kolom)
                  <td style="border: 1px solid #000000;">{{ round($bulan[$kolom]) }}</td>
               @endforeach
            </tr>
         @endforeach
      @endforeach
   </tbody>
</table>
