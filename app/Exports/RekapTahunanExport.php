<?php

namespace App\Exports;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

class RekapTahunanExport implements WithMultipleSheets
{
    public function __construct(protected Collection $rekap, protected int $tahun) {}

    public function sheets(): array
    {
        return [
            $this->sheet('Rekap '.$this->tahun, 'pages.absensi.exports.rekap-tahunan-excel'),
            $this->sheet('Per Bulan', 'pages.absensi.exports.rekap-tahunan-bulanan-excel'),
        ];
    }

    protected function sheet(string $judul, string $view): object
    {
        return new class($judul, view($view, ['rekap' => $this->rekap, 'tahun' => $this->tahun])) implements FromView, ShouldAutoSize, WithTitle
        {
            public function __construct(private string $judul, private View $isi) {}

            public function view(): View
            {
                return $this->isi;
            }

            public function title(): string
            {
                return $this->judul;
            }
        };
    }
}
