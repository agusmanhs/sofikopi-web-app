<?php

namespace Tests\Feature;

use App\Models\HariLibur;
use App\Services\HariLiburService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HariLiburSyncTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://app.opica.id/api-libur/api';

    private array $sentUrls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-01 12:00:00'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function item(string $date, string $description, string $type = 'libur_nasional'): array
    {
        return ['holiday_date' => $date, 'description' => $description, 'holiday_type' => $type];
    }

    private static function payload(array $items, array $overrides = []): array
    {
        return array_merge(['status' => 'success', 'count' => count($items), 'data' => $items], $overrides);
    }

    private function fakeApi(array $body, int $status = 200): void
    {
        Http::fake(function (Request $request) use ($body, $status) {
            $this->sentUrls[] = $request->url();

            return Http::response($body, $status);
        });
    }

    private function sync(mixed $year = 2027): array
    {
        return $this->app->make(HariLiburService::class)->syncFromApi($year);
    }

    private function rows(): array
    {
        return HariLibur::orderBy('tanggal')->get()
            ->mapWithKeys(fn (HariLibur $row) => [$row->tanggal->format('Y-m-d') => [
                'nama' => $row->nama,
                'deskripsi' => $row->deskripsi,
                'is_nasional' => $row->is_nasional,
                'is_cuti_bersama' => $row->is_cuti_bersama,
                'is_all_divisi' => $row->is_all_divisi,
            ]])
            ->all();
    }

    private static function expectedRow(string $nama, bool $isNasional, bool $isCutiBersama): array
    {
        return [
            'nama' => $nama,
            'deskripsi' => 'Disinkronisasi otomatis dari API',
            'is_nasional' => $isNasional,
            'is_cuti_bersama' => $isCutiBersama,
            'is_all_divisi' => true,
        ];
    }

    private function makeManualRow(string $date, string $nama): HariLibur
    {
        return HariLibur::create([
            'tanggal' => $date,
            'nama' => $nama,
            'deskripsi' => 'Diinput manual',
            'is_nasional' => false,
            'is_cuti_bersama' => false,
            'is_all_divisi' => false,
            'divisi_ids' => [7],
        ]);
    }

    public function test_should_request_configured_url_with_year_query(): void
    {
        $this->fakeApi(self::payload([self::item('2027-01-01', 'Tahun Baru')]));

        $this->sync(2027);

        $this->assertSame(self::URL, config('services.hari_libur.url'));
        $this->assertSame([self::URL.'?year=2027'], $this->sentUrls);
    }

    public function test_should_use_current_year_when_year_is_null(): void
    {
        $this->fakeApi(self::payload([self::item('2027-01-01', 'Tahun Baru')]));

        $result = $this->sync(null);

        $this->assertTrue($result['success']);
        $this->assertSame([self::URL.'?year=2027'], $this->sentUrls);
    }

    public static function boundaryYears(): array
    {
        return ['minimum' => [2000], 'maximum' => [2100], 'numeric string' => ['2027']];
    }

    #[DataProvider('boundaryYears')]
    public function test_should_sync_when_year_is_within_range(int|string $year): void
    {
        $this->fakeApi(self::payload([self::item("{$year}-01-01", 'Tahun Baru')]));

        $result = $this->sync($year);

        $this->assertTrue($result['success']);
        $this->assertSame(["{$year}-01-01"], array_keys($this->rows()));
        $this->assertSame([self::URL."?year={$year}"], $this->sentUrls);
    }

    public function test_should_insert_one_row_per_date_with_mapped_fields(): void
    {
        $this->fakeApi(self::payload([
            self::item('2027-01-01', 'Tahun Baru'),
            self::item('2027-03-12', 'Cuti Bersama Nyepi – Çaka 1949', 'cuti_bersama'),
        ]));

        $result = $this->sync();

        $this->assertSame([
            'success' => true,
            'message' => 'Sinkronisasi 2027 selesai: 2 hari libur ditambahkan, 0 tanggal sudah ada dan tidak diubah.',
        ], $result);
        $this->assertSame([
            '2027-01-01' => self::expectedRow('Tahun Baru', true, false),
            '2027-03-12' => self::expectedRow('Cuti Bersama Nyepi – Çaka 1949', false, true),
        ], $this->rows());
    }

    public function test_should_merge_entries_when_they_share_a_date(): void
    {
        $this->fakeApi(self::payload([
            self::item('2027-03-10', '  Idul Fitri  ', 'cuti_bersama'),
            self::item('2027-03-10', 'Idul Fitri'),
            self::item('2027-03-10', 'Hari Raya Nyepi'),
        ]));

        $result = $this->sync();

        $this->assertSame(
            'Sinkronisasi 2027 selesai: 1 hari libur ditambahkan, 0 tanggal sudah ada dan tidak diubah.',
            $result['message']
        );
        $this->assertSame(
            ['2027-03-10' => self::expectedRow('Idul Fitri / Hari Raya Nyepi', true, true)],
            $this->rows()
        );
    }

    public function test_should_not_modify_existing_date_and_report_difference(): void
    {
        $manual = $this->makeManualRow('2027-01-01', 'Libur Kantor');
        $before = $manual->fresh()->getAttributes();
        $this->travel(1)->hours();
        $this->fakeApi(self::payload([
            self::item('2027-01-01', 'Tahun Baru'),
            self::item('2027-05-01', 'Hari Buruh'),
        ]));

        $result = $this->sync();

        $this->assertTrue($result['success']);
        $this->assertStringStartsWith(
            'Sinkronisasi 2027 selesai: 1 hari libur ditambahkan, 1 tanggal sudah ada dan tidak diubah.',
            $result['message']
        );
        $this->assertMatchesRegularExpression('/Berbeda dengan API:.*01\/01\/2027/', $result['message']);
        $this->assertStringNotContainsString('01/05/2027', $result['message']);
        $this->assertSame($before, $manual->fresh()->getAttributes());
        $this->assertSame(2, HariLibur::count());
    }

    public function test_should_add_nothing_when_synced_twice(): void
    {
        $this->fakeApi(self::payload([
            self::item('2027-01-01', 'Tahun Baru'),
            self::item('2027-05-01', 'Hari Buruh'),
        ]));
        $this->sync();
        $before = $this->rows();

        $result = $this->sync();

        $this->assertSame([
            'success' => true,
            'message' => 'Sinkronisasi 2027 selesai: 0 hari libur ditambahkan, 2 tanggal sudah ada dan tidak diubah.',
        ], $result);
        $this->assertSame($before, $this->rows());
        $this->assertSame(2, HariLibur::count());
    }

    public static function failedResponses(): array
    {
        $good = self::item('2027-01-01', 'Tahun Baru');
        $withBad = fn (array $bad) => [self::payload([$good, $bad]), 200];

        return [
            'http 400' => [self::payload([$good]), 400],
            'http 500' => [self::payload([$good]), 500],
            'status not success' => [self::payload([$good], ['status' => 'error']), 200],
            'empty data' => [self::payload([]), 200],
            'count mismatch' => [self::payload([$good], ['count' => 2]), 200],
            'unparsable date' => $withBad(self::item('bukan-tanggal', 'Hari Buruh')),
            'impossible date' => $withBad(self::item('2027-02-30', 'Hari Buruh')),
            'wrong year' => $withBad(self::item('2026-05-01', 'Hari Buruh')),
            'empty description' => $withBad(self::item('2027-05-01', '')),
            'whitespace description' => $withBad(self::item('2027-05-01', '   ')),
            'unknown type' => $withBad(self::item('2027-05-01', 'Hari Buruh', 'libur_lain')),
        ];
    }

    #[DataProvider('failedResponses')]
    public function test_should_write_nothing_when_response_is_invalid(array $body, int $status): void
    {
        $this->fakeApi($body, $status);

        $result = $this->sync();

        $this->assertSame([self::URL.'?year=2027'], $this->sentUrls);
        $this->assertFalse($result['success']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame(0, HariLibur::count());
    }

    public function test_should_write_nothing_when_connection_fails(): void
    {
        Http::fake(function (Request $request) {
            $this->sentUrls[] = $request->url();

            throw new ConnectionException('Connection timed out');
        });

        $result = $this->sync();

        $this->assertSame([self::URL.'?year=2027'], $this->sentUrls);
        $this->assertFalse($result['success']);
        $this->assertSame(0, HariLibur::count());
    }

    public static function invalidYears(): array
    {
        return [
            'below minimum' => [1999],
            'above maximum' => [2101],
            'letters' => ['abc'],
            'decimal' => ['2027.5'],
            'injected query' => ['2027&x=1'],
        ];
    }

    #[DataProvider('invalidYears')]
    public function test_should_send_nothing_when_year_is_invalid(int|string $year): void
    {
        Http::fake();

        $result = $this->sync($year);

        $this->assertFalse($result['success']);
        Http::assertNothingSent();
        $this->assertSame(0, HariLibur::count());
    }
}
