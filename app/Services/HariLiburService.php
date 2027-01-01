<?php

namespace App\Services;

use App\Models\HariLibur;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HariLiburService
{
    public function syncFromApi($year = null)
    {
        $year = $year ?? now()->year;

        if (filter_var($year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) === false) {
            return [
                'success' => false,
                'message' => 'Tahun tidak valid. Gunakan 2000-2100.',
            ];
        }

        $year = (int) $year;

        try {
            $response = Http::timeout(10)->acceptJson()->get(config('services.hari_libur.url'), ['year' => $year]);

            if (! $response->successful()) {
                throw new \RuntimeException('Gagal menghubungi API Hari Libur.');
            }

            $items = $this->validatedItems($response->json(), $year);

            return $this->storeDates($this->groupByDate($items), $year);
        } catch (\Exception $e) {
            Log::error('HariLibur Sync Error: '.$e->getMessage());
            report($e);

            return [
                'success' => false,
                'message' => $this->errorMessage($e),
            ];
        }
    }

    private function validatedItems($body, int $year): array
    {
        if (! is_array($body) || ($body['status'] ?? null) !== 'success') {
            throw new \RuntimeException('Respons API Hari Libur tidak valid.');
        }

        $data = $body['data'] ?? null;

        if (! is_array($data) || $data === [] || ($body['count'] ?? null) !== count($data)) {
            throw new \RuntimeException('Respons API Hari Libur tidak valid.');
        }

        foreach ($data as $item) {
            if (! $this->isValidItem($item, $year)) {
                throw new \RuntimeException('Respons API Hari Libur tidak valid.');
            }
        }

        return $data;
    }

    private function isValidItem($item, int $year): bool
    {
        return is_array($item)
            && is_string($item['holiday_date'] ?? null)
            && $this->isDateInYear($item['holiday_date'], $year)
            && is_string($item['description'] ?? null)
            && trim($item['description']) !== ''
            && in_array($item['holiday_type'] ?? null, ['libur_nasional', 'cuti_bersama'], true);
    }

    private function isDateInYear(string $date, int $year): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) && (int) $parts[1] === $year;
    }

    private function groupByDate(array $items): array
    {
        $grouped = [];

        foreach ($items as $item) {
            $date = $item['holiday_date'];
            $name = trim($item['description']);
            $grouped[$date] ??= ['names' => [], 'is_nasional' => false, 'is_cuti_bersama' => false];

            if (! in_array($name, $grouped[$date]['names'], true)) {
                $grouped[$date]['names'][] = $name;
            }

            $grouped[$date]['is_nasional'] = $grouped[$date]['is_nasional'] || $item['holiday_type'] === 'libur_nasional';
            $grouped[$date]['is_cuti_bersama'] = $grouped[$date]['is_cuti_bersama'] || $item['holiday_type'] === 'cuti_bersama';
        }

        return array_map(fn (array $row) => [
            'nama' => mb_substr(implode(' / ', $row['names']), 0, 255),
            'is_nasional' => $row['is_nasional'],
            'is_cuti_bersama' => $row['is_cuti_bersama'],
        ], $grouped);
    }

    private function storeDates(array $dates, int $year): array
    {
        return DB::transaction(function () use ($dates, $year) {
            $existing = HariLibur::whereYear('tanggal', $year)->get()
                ->keyBy(fn ($row) => $row->tanggal->format('Y-m-d'));
            $added = 0;
            $differing = [];

            foreach ($dates as $date => $row) {
                if (! $existing->has($date)) {
                    HariLibur::create([
                        'tanggal' => $date,
                        'nama' => $row['nama'],
                        'is_nasional' => $row['is_nasional'],
                        'is_cuti_bersama' => $row['is_cuti_bersama'],
                        'is_all_divisi' => true,
                        'deskripsi' => 'Disinkronisasi otomatis dari API',
                    ]);
                    $added++;

                    continue;
                }

                if ($this->differs($existing[$date], $row)) {
                    $differing[] = implode('/', array_reverse(explode('-', $date)));
                }
            }

            $skipped = count($dates) - $added;
            $message = "Sinkronisasi {$year} selesai: {$added} hari libur ditambahkan, {$skipped} tanggal sudah ada dan tidak diubah.";

            if ($differing !== []) {
                $message .= ' Berbeda dengan API: '.implode(', ', $differing).'.';
            }

            return [
                'success' => true,
                'message' => $message,
            ];
        });
    }

    private function differs(HariLibur $existing, array $row): bool
    {
        return $existing->nama !== $row['nama']
            || (bool) $existing->is_nasional !== $row['is_nasional']
            || (bool) $existing->is_cuti_bersama !== $row['is_cuti_bersama'];
    }

    private function errorMessage(\Exception $e): string
    {
        if ($e instanceof \RuntimeException && ! $e instanceof QueryException) {
            return $e->getMessage();
        }

        return 'Terjadi kesalahan saat sinkronisasi hari libur.';
    }

    public function getAll($year = null)
    {
        $query = HariLibur::query();
        if ($year) {
            $query->whereYear('tanggal', $year);
        }

        return $query->orderBy('tanggal')->get();
    }

    public function getPaginated($year = null, $perPage = 10)
    {
        $query = HariLibur::query();
        if ($year) {
            $query->whereYear('tanggal', $year);
        }

        return $query->orderBy('tanggal')->paginate($perPage);
    }

    public function create(array $data)
    {
        return HariLibur::create($data);
    }

    public function find($id)
    {
        return HariLibur::findOrFail($id);
    }

    public function update($id, array $data)
    {
        $item = $this->find($id);
        $item->update($data);

        return $item;
    }

    public function delete($id)
    {
        $item = $this->find($id);
        $item->delete();

        return true;
    }
}
