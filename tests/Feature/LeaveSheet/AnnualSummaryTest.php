<?php

namespace Tests\Feature\LeaveSheet;

use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\User;
use App\Services\LeaveSheet\AnnualSummary;
use App\Services\LeaveSheet\CsvSheetSource;
use App\Services\LeaveSheet\SheetSource;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Bảng tổng hợp phép năm (tab "Annual Leave <năm>"): đọc cột động, cache, lọc phạm vi, API. Dữ liệu giả. */
class AnnualSummaryTest extends TestCase
{
    use RefreshDatabase;

    public const TAB = 'Annual Leave 2026';

    public const HEADER = [
        'Employee Code', 'Employee Name', 'Dept', 'Tittle', 'Category', 'Joined Date', 'Seniority time', 'YTY.Seniority',
        'BALANCE.AL2025', 'TAKEN.AL2025(Q1)', 'BALANCE.AL2025(Q1)', 'TOTAL.AL2026', 'YTD.NB2026', 'YTD.AL2026', 'TOTAL.2026',
        'TAKEN.AL2026', 'BALANCE.AL2026', '', '2601', '2602',
    ];

    public const ROW_AN = [
        'VNM-HD-901', 'An Giả', 'MKT', 'Executive', 'Official', '1-Jan-2020', '6.8', '1', '2', '0.5', '1.5', '13', '0', '10',
        '12.5', '3', '9.5', '', '1', '2',
    ];

    public const ROW_BINH = [
        'VNM-HD-902', 'Bình Giả', 'OPS', 'Staff', 'Probation', '15-Mar-2026', '0.6', '0', '0', '0', '0', '12', '0', '9.5',
        '9.5', '10', '-0.5', 'ghi chú lệch', '', '',
    ];

    public const ROW_TOTAL = ['', 'TỔNG', '', '', '', '', '', '', '2', '0.5', '1.5', '25', '0', '19.5', '22', '13', '9', '', '1', '2'];

    protected Employee $sep;

    protected Employee $an;

    protected Employee $binh;

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2026, 10, 21, 9, 0, 0, 'Asia/Ho_Chi_Minh'));
        $this->sep = Employee::create(['full_name' => 'Sếp Giả', 'employee_code' => 'VNM-HD-900', 'status' => 'active']);
        $this->an = Employee::create(['full_name' => 'An Giả', 'employee_code' => 'VNM-HD-901', 'status' => 'active', 'manager_id' => $this->sep->id]);
        $this->binh = Employee::create(['full_name' => 'Bình Giả', 'employee_code' => 'VNM-HD-902', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    /** Các dòng giống Sheet thật: 2 dòng tiêu đề phụ, dòng "Employee Code", 2 nhân viên, 1 dòng tổng không mã. */
    private static function sheetRows(): array
    {
        return [
            ['ANNUAL LEAVE LOG 2026'],
            ['', '', '', '', '', '', '', '', '', '', '', '', '', '', '12', '', ''],
            self::HEADER,
            self::ROW_AN,
            self::ROW_BINH,
            self::ROW_TOTAL,
        ];
    }

    private function csvSource(?array $rows = null): CsvSheetSource
    {
        $path = tempnam(sys_get_temp_dir(), 'al-summary-');
        $this->tmpFiles[] = $path;
        $fh = fopen($path, 'w');
        foreach ($rows ?? self::sheetRows() as $r) {
            fputcsv($fh, $r, ',', '"', '');
        }
        fclose($fh);

        return new CsvSheetSource($path, self::TAB);
    }

    private static function arraySource(array $rows): SheetSource
    {
        return new class($rows) implements SheetSource
        {
            public function __construct(private readonly array $rows) {}

            public function values(string $tab): array
            {
                return $tab === AnnualSummaryTest::TAB ? $this->rows : [];
            }

            public function writable(): bool
            {
                return false;
            }
        };
    }

    private static function expectedColumns(): array
    {
        return array_values(array_filter(self::HEADER, fn ($h) => $h !== ''));
    }

    /** Bỏ ô ở vị trí cột tiêu đề rỗng (index 17). */
    private static function expectedCells(array $row): array
    {
        $out = [];
        foreach (self::HEADER as $j => $h) {
            if ($h !== '') {
                $out[] = $row[$j];
            }
        }

        return $out;
    }

    private function cache(): void
    {
        (new AnnualSummary)->refresh(2026, $this->csvSource());
    }

    public function test_read_returns_dynamic_columns_string_cells_matched_employees_and_numeric_flags(): void
    {
        $d = (new AnnualSummary)->read(2026, $this->csvSource());

        $this->assertSame(2026, $d['year']);
        $this->assertSame(self::TAB, $d['tab']);
        $this->assertCount(19, $d['columns']);
        $this->assertSame(self::expectedColumns(), $d['columns']);
        $this->assertSame(['2601', '2602'], array_slice($d['columns'], -2));
        $this->assertNotContains('', $d['columns']);

        $this->assertCount(2, $d['rows']);
        $this->assertSame(['employee_id' => $this->an->id, 'match' => 'code', 'cells' => self::expectedCells(self::ROW_AN)], $d['rows'][0]);
        $this->assertSame(['employee_id' => $this->binh->id, 'match' => 'code', 'cells' => self::expectedCells(self::ROW_BINH)], $d['rows'][1]);
        $this->assertSame('1-Jan-2020', $d['rows'][0]['cells'][5]);
        $this->assertSame('-0.5', $d['rows'][1]['cells'][16]);
        foreach ($d['rows'] as $r) {
            $this->assertCount(19, $r['cells']);
            $this->assertContainsOnly('string', $r['cells']);
        }

        $flag = array_combine($d['columns'], $d['numeric']);
        $this->assertCount(19, $d['numeric']);
        $this->assertFalse($flag['Employee Code']);
        $this->assertFalse($flag['Employee Name']);
        $this->assertFalse($flag['Dept']);
        $this->assertFalse($flag['Joined Date']);
        $this->assertTrue($flag['TOTAL.2026']);
        $this->assertTrue($flag['BALANCE.AL2026']); // có '-0.5'
        $this->assertTrue($flag['2601']);
        $this->assertSame(CarbonImmutable::now()->toIso8601String(), $d['fetched_at']);
    }

    public function test_codeless_rows_are_dropped_and_header_is_found_at_any_index(): void
    {
        $d = (new AnnualSummary)->read(2026, $this->csvSource());
        $this->assertSame(['VNM-HD-901', 'VNM-HD-902'], array_map(fn ($r) => $r['cells'][0], $d['rows']));
        $this->assertNotContains('TỔNG', array_map(fn ($r) => $r['cells'][1], $d['rows']));

        // Không có dòng tiêu đề phụ, tiêu đề viết khác hoa/thường + khoảng trắng.
        $header = self::HEADER;
        $header[0] = '  employee   CODE ';
        $d0 = (new AnnualSummary)->read(2026, self::arraySource([$header, self::ROW_AN, self::ROW_TOTAL]));
        $this->assertSame('employee   CODE', $d0['columns'][0]);
        $this->assertCount(1, $d0['rows']);
        $this->assertSame($this->an->id, $d0['rows'][0]['employee_id']);

        // Nhiều dòng tiêu đề hơn (5) + dòng trống giữa dữ liệu; mã có khoảng trắng/chữ thường vẫn khớp.
        $rowBinh = self::ROW_BINH;
        $rowBinh[0] = ' vnm-hd-902 ';
        $d5 = (new AnnualSummary)->read(2026, self::arraySource([
            ['ANNUAL LEAVE LOG 2026'], ['Cập nhật 21/10'], [], ['', 'x'], ['', '', '12'],
            self::HEADER, self::ROW_AN, [], ['  '], $rowBinh, self::ROW_TOTAL,
        ]));
        $this->assertCount(2, $d5['rows']);
        $this->assertSame([$this->an->id, $this->binh->id], array_column($d5['rows'], 'employee_id'));
        $this->assertSame('vnm-hd-902', $d5['rows'][1]['cells'][0]);
    }

    public function test_unknown_code_is_kept_without_employee_and_missing_header_throws(): void
    {
        $stranger = self::ROW_AN;
        $stranger[0] = 'VNM-HD-777';
        $stranger[1] = 'Người Lạ';
        $d = (new AnnualSummary)->read(2026, self::arraySource([self::HEADER, $stranger]));
        $this->assertCount(1, $d['rows']);
        $this->assertNull($d['rows'][0]['employee_id']);

        // Dòng tiêu đề lặp lại phía dưới không thành dòng dữ liệu.
        $d2 = (new AnnualSummary)->read(2026, self::arraySource([self::HEADER, self::ROW_AN, self::HEADER, self::ROW_BINH]));
        $this->assertSame(['VNM-HD-901', 'VNM-HD-902'], array_map(fn ($r) => $r['cells'][0], $d2['rows']));

        $this->expectException(\RuntimeException::class);
        (new AnnualSummary)->read(2026, self::arraySource([['ANNUAL LEAVE LOG 2026'], ['Mã NV', 'Tên']]));
    }

    public function test_refresh_caches_into_app_setting(): void
    {
        $hr = User::factory()->role('hr')->create();
        $data = (new AnnualSummary)->refresh(2026, $this->csvSource(), $hr->id);

        $this->assertSame('leave_annual_summary_2026', AnnualSummary::cacheKey(2026));
        $cached = AnnualSummary::cached(2026);
        $this->assertNotNull($cached);
        $this->assertSame($data['columns'], $cached['columns']);
        $this->assertSame($data['rows'], $cached['rows']);
        $this->assertSame($data, AppSetting::read('leave_annual_summary_2026'));
        $this->assertNull(AnnualSummary::cached(2025));
    }

    public function test_unpaid_kind_uses_its_own_tab_and_cache(): void
    {
        $hr = User::factory()->role('hr')->create();
        $unpaid = [['', 'UNPAID LEAVE LOG 2026'], ['Employee Code', 'Employee Name', 'Dept', 'YTD.UL2026', '', '2601'],
            ["VNM-HD-901\r\n", 'AN GIẢ', 'HEL', '1.5', '', '1.5']];
        $this->csvSource($unpaid);
        $src = new CsvSheetSource(end($this->tmpFiles), 'Unpaid Leave 2026');
        (new AnnualSummary)->refresh(2026, $src, $hr->id, 'unpaid');

        $this->assertNull(AnnualSummary::cached(2026)); // bảng phép năm không bị ghi đè
        $r = $this->actingAs($hr)->getJson('/api/leave-summary?year=2026&kind=unpaid')->assertOk()
            ->assertJsonPath('kind', 'unpaid')->assertJsonPath('tab', 'Unpaid Leave 2026')
            ->assertJsonPath('columns', ['Employee Code', 'Employee Name', 'Dept', 'YTD.UL2026', '2601']);
        $this->assertSame($this->an->id, $r->json('rows.0.employee_id')); // mã có xuống dòng vẫn khớp
        $this->actingAs($hr)->getJson('/api/leave-summary?year=2026&kind=sai')->assertUnprocessable();
    }

    public function test_index_scopes_rows_by_viewer(): void
    {
        $this->cache();

        $hr = User::factory()->role('hr')->create();
        $r = $this->actingAs($hr)->getJson('/api/leave-summary?year=2026')->assertOk()
            ->assertJsonPath('year', 2026)->assertJsonPath('tab', self::TAB)
            ->assertJsonPath('columns', self::expectedColumns())
            ->assertJsonPath('can_refresh', true)->assertJsonPath('error', null)->assertJsonPath('needs_reconnect', false);
        $this->assertCount(2, $r->json('rows'));
        $this->assertCount(19, $r->json('numeric'));
        $this->assertNotNull($r->json('fetched_at'));

        $anUser = User::factory()->role('staff')->create(['employee_id' => $this->an->id]);
        $r = $this->actingAs($anUser)->getJson('/api/leave-summary?year=2026')->assertOk()->assertJsonPath('can_refresh', false);
        $this->assertSame([$this->an->id], array_column($r->json('rows'), 'employee_id'));
        $this->assertSame(self::expectedCells(self::ROW_AN), $r->json('rows.0.cells'));

        $sepUser = User::factory()->role('manager')->create(['employee_id' => $this->sep->id]);
        $r = $this->actingAs($sepUser)->getJson('/api/leave-summary?year=2026')->assertOk()->assertJsonPath('can_refresh', false);
        $this->assertSame([$this->an->id], array_column($r->json('rows'), 'employee_id')); // Sếp không có dòng riêng, không thấy Bình

        $binhUser = User::factory()->role('staff')->create(['employee_id' => $this->binh->id]);
        $r = $this->actingAs($binhUser)->getJson('/api/leave-summary?year=2026')->assertOk();
        $this->assertSame([$this->binh->id], array_column($r->json('rows'), 'employee_id'));

        $nobody = User::factory()->role('staff')->create();
        $this->actingAs($nobody)->getJson('/api/leave-summary?year=2026')->assertOk()
            ->assertJsonPath('rows', [])->assertJsonPath('columns', self::expectedColumns());

        $managerNoEmp = User::factory()->role('manager')->create();
        $this->actingAs($managerNoEmp)->getJson('/api/leave-summary?year=2026')->assertOk()->assertJsonPath('rows', []);
    }

    public function test_scope_rows_static_rules(): void
    {
        $rows = [
            ['employee_id' => $this->an->id, 'match' => 'code', 'cells' => ['A']],
            ['employee_id' => $this->binh->id, 'match' => 'code', 'cells' => ['B']],
            ['employee_id' => null, 'match' => null, 'cells' => ['X']],
            ['employee_id' => $this->sep->id, 'match' => 'alias', 'cells' => ['S']],
            ['employee_id' => $this->an->id, 'match' => 'name', 'cells' => ['N']], // khớp theo tên: chỉ HR thấy
        ];
        $admin = User::factory()->admin()->create();
        $this->assertCount(5, AnnualSummary::scopeRows($rows, $admin));
        $sepUser = User::factory()->role('manager')->create(['employee_id' => $this->sep->id]);
        $this->assertSame(['A', 'S'], array_map(fn ($r) => $r['cells'][0], AnnualSummary::scopeRows($rows, $sepUser)));
        $anUser = User::factory()->role('staff')->create(['employee_id' => $this->an->id]);
        $this->assertSame([$rows[0]], AnnualSummary::scopeRows($rows, $anUser));
        $nobody = User::factory()->role('staff')->create();
        $this->assertSame([], AnnualSummary::scopeRows($rows, $nobody));
    }

    public function test_refresh_endpoint_is_hr_only(): void
    {
        $this->cache();
        $staff = User::factory()->role('staff')->create(['employee_id' => $this->an->id]);
        $this->actingAs($staff)->postJson('/api/leave-summary/refresh', ['year' => 2026])->assertForbidden();
        $sepUser = User::factory()->role('manager')->create(['employee_id' => $this->sep->id]);
        $this->actingAs($sepUser)->postJson('/api/leave-summary/refresh', ['year' => 2026])->assertForbidden();
        $viewer = $this->userWithPerms(['leave.view'], 'hr');
        $this->actingAs($viewer)->postJson('/api/leave-summary/refresh', ['year' => 2026])->assertForbidden(); // cần leave.edit
        $this->actingAs($viewer)->getJson('/api/leave-summary?year=2026')->assertOk()->assertJsonPath('can_refresh', false);

        // HR nhưng chưa cấu hình Google Sheet → 422 có thông báo, cache cũ giữ nguyên.
        $hr = User::factory()->role('hr')->create();
        $this->actingAs($hr)->postJson('/api/leave-summary/refresh', ['year' => 2026])->assertUnprocessable()
            ->assertJsonPath('needs_reconnect', false);
        $this->assertCount(2, AnnualSummary::cached(2026)['rows']);
    }

    public function test_export_returns_only_own_row_in_column_order(): void
    {
        $this->cache();
        $staff = User::factory()->role('staff')->create(['employee_id' => $this->an->id]);
        $r = $this->actingAs($staff)->getJson('/api/leave-summary/export?year=2026')->assertOk()
            ->assertJsonPath('headers', self::expectedColumns())
            ->assertJsonPath('sheet', self::TAB)
            ->assertJsonPath('filename', 'tong-hop-phep-nam-2026-2026-10-21.xlsx');
        $rows = $r->json('rows');
        $this->assertCount(1, $rows);
        $this->assertCount(19, $rows[0]);
        $this->assertSame(['VNM-HD-901', 'An Giả', 'MKT', 'Executive', 'Official', '1-Jan-2020'], array_slice($rows[0], 0, 6));
        $this->assertEquals(12.5, $rows[0][14]); // TOTAL.2026 xuất kiểu số

        $hr = User::factory()->role('hr')->create();
        $this->assertCount(2, $this->actingAs($hr)->getJson('/api/leave-summary/export?year=2026')->assertOk()->json('rows'));

        $nobody = User::factory()->role('staff')->create();
        $this->actingAs($nobody)->getJson('/api/leave-summary/export?year=2026')->assertOk()->assertJsonPath('rows', []);
    }

    public function test_index_without_cache_or_google_config_returns_error_and_empty_rows(): void
    {
        $hr = User::factory()->role('hr')->create();
        $r = $this->actingAs($hr)->getJson('/api/leave-summary?year=2026')->assertOk()
            ->assertJsonPath('rows', [])->assertJsonPath('columns', [])->assertJsonPath('fetched_at', null)
            ->assertJsonPath('tab', self::TAB);
        $this->assertNotNull($r->json('error'));
        $this->assertNull(AnnualSummary::cached(2026));

        // Ngoài HR không kích hoạt đọc Google khi chưa có bản lưu.
        $staff = User::factory()->role('staff')->create(['employee_id' => $this->an->id]);
        $this->actingAs($staff)->getJson('/api/leave-summary?year=2026')->assertOk()
            ->assertJsonPath('rows', [])->assertJsonPath('error', null);
        $this->actingAs($staff)->getJson('/api/leave-summary/export?year=2026')->assertOk()->assertJsonPath('rows', []);

        $this->actingAs($staff)->getJson('/api/leave-summary?year=1999')->assertUnprocessable()->assertJsonValidationErrors('year');
    }

    public function test_index_requires_leave_view(): void
    {
        $noLeave = $this->userWithPerms(['jobs.view'], 'staff');
        $this->actingAs($noLeave)->getJson('/api/leave-summary?year=2026')->assertForbidden();
        $this->actingAs($noLeave)->getJson('/api/leave-summary/export?year=2026')->assertForbidden();
    }
}
