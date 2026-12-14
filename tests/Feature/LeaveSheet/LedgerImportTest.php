<?php

namespace Tests\Feature\LeaveSheet;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\LeaveRules;
use App\Services\LeaveSheet\LedgerImport;
use App\Services\LeaveSheet\Parser;
use App\Services\LeaveSheet\Settings;
use App\Services\LeaveSheet\SheetSource;
use App\Services\LeaveSheet\Sync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Sổ phép HR "Data AL<năm>" → số ngày HR chốt cho từng đơn; đơn HR chưa xử lý → chờ duyệt. Dữ liệu giả. */
class LedgerImportTest extends TestCase
{
    use RefreshDatabase, SheetFake;

    private const LEDGER_HEAD = ['Mã số nhân viên', 'Ngày bắt đầu nghỉ', 'Tháng nghỉ', 'Số ngày nghỉ hưởng lương', 'Lý do nghỉ hưởng lương',
        'Số ngày nghỉ không hưởng lương', 'Lý do nghỉ không hưởng lương', 'Diển giải', 'Họ và tên'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSheet();
        Settings::put(['cutover_at' => '2026-10-21 00:00:00'] + Settings::get()); // mọi đơn giả gửi trước mốc → đã duyệt qua email
    }

    private function ledger(array $rows): SheetSource
    {
        $tabs = ['Data AL2026' => [self::LEDGER_HEAD, ...$rows]];

        return new class($tabs) implements SheetSource
        {
            public function __construct(private array $tabs) {}

            public function values(string $tab): array
            {
                return $this->tabs[$tab] ?? [];
            }

            public function writable(): bool
            {
                return false;
            }
        };
    }

    public function test_hr_figures_year_typo_and_unprocessed_requests_back_to_pending(): void
    {
        $this->addRow(['ts' => '2026-10-01 08:00:00', 'sd' => '2026-10-05', 'ed' => '2026-10-06', 'total' => 2, 'paid' => 2, 'detail' => 'Dùng phép dư 2025']);
        $this->addRow(['ts' => '2026-10-01 09:00:00', 'sd' => '2026-10-08', 'ed' => '2026-10-08', 'detail' => 'Việc riêng']);
        $this->addRow(['ts' => '2026-10-18 10:00:00', 'sd' => '2026-10-26', 'ed' => '2026-10-26', 'detail' => 'Gửi sau khi HR chốt sổ']);
        $this->addRow(['ts' => '2026-01-07 08:14:43', 'code' => 'VNM-HD-902', 'email' => 'binh@example.com', 'name' => 'Bình Giả',
            'sd' => '2025-01-07', 'ed' => '2025-01-07', 'detail' => 'Gõ nhầm năm']);
        Sync::fromSettings()->run();
        $this->assertSame(4, LeaveRequest::where('status', 'approved')->count());
        $binh = LeaveRequest::where('employee_id', $this->binh->id)->sole();
        $this->assertSame('2026-01-07', $binh->start_date->format('Y-m-d')); // đã sửa năm khi nhập

        $r = (new LedgerImport($this->ledger([
            ['VNM-HD-901', '10/5/2026', 10, 0, 'Nghỉ phép năm (Pa)', 0, '', 'Dùng phép dư 2025', 'AN GIẢ'], // HR chỉnh 2 → 0
            ['VNM-HD-901', '10/8/2026', 10, 1, 'Nghỉ phép năm (Pa)', 0, '', 'Việc riêng', 'AN GIẢ'],
            ['VNM-HD-902', '1/7/2025', 1, 1, 'Nghỉ phép năm (Pa)', 0, '', 'Gõ nhầm năm', 'BÌNH GIẢ'],   // sổ giữ năm gõ nhầm
            ['VNM-HD-999', '10/9/2026', 10, 1, 'Nghỉ phép năm (Pa)', 0, '', '', 'NGƯỜI LẠ'],
        ])))->run(2026);

        $this->assertSame([4, 3, 1, 2, 1, 1], [$r['rows'], $r['matched'], $r['changed'], $r['same'], $r['unmatched_employee'], $r['back_to_pending']]);
        $this->assertSame('2026-10-01 09:00:00', $r['ledger_last']);

        $first = LeaveRequest::where('employee_id', $this->an->id)->where('start_date', '2026-10-05')->sole();
        $this->assertSame([2.0, 0.0], [$first->paid_days, $first->hr_paid_days]); // số của Form giữ nguyên
        $this->assertStringContainsString('hưởng lương 2 → 0', $first->hr_adjust_note);
        $this->assertSame(1.0, $binh->fresh()->hr_paid_days);

        $late = LeaveRequest::where('start_date', '2026-10-26')->sole();
        $this->assertSame(['pending', null], [$late->status, $late->approver_name]);
        $this->assertSame('2026-10-01 09:00:01', Settings::get()['cutover_at']); // đồng bộ Google sau này xử lý giống vậy

        // Số đã nghỉ dùng số HR chốt: 0 + 1 (đơn chờ duyệt không tính).
        $this->assertSame(1.0, LeaveRules::balance($this->an->id, 2026)['used']);

        // Đồng bộ lại Form (không đổi gì) không ghi đè số HR, không duyệt lại đơn chờ duyệt.
        Sync::fromSettings()->run();
        $this->assertSame(0.0, $first->fresh()->hr_paid_days);
        $this->assertSame('pending', $late->fresh()->status);
    }

    public function test_ledger_approves_pending_and_zeroes_requests_hr_left_out(): void
    {
        $this->addRow(['ts' => '2026-10-01 08:00:00', 'sd' => '2026-01-05', 'ed' => '2026-01-05', 'detail' => 'HR bỏ khỏi sổ']);
        $this->addRow(['ts' => '2026-10-02 08:00:00', 'sd' => '2026-10-08', 'ed' => '2026-10-08', 'detail' => 'Có trong sổ']);
        $this->addRow(['ts' => '2026-10-25 08:00:00', 'sd' => '2026-10-27', 'ed' => '2026-10-27', 'detail' => 'Chờ duyệt trong app']);
        Sync::fromSettings()->run();
        $pending = LeaveRequest::where('start_date', '2026-10-27')->sole();
        $this->assertSame('pending', $pending->status); // gửi sau mốc chuyển đổi

        $r = (new LedgerImport($this->ledger([
            ['VNM-HD-901', '10/8/2026', 10, 1, 'Nghỉ phép năm (Pa)', 0, '', 'Có trong sổ', 'AN GIẢ'],
            ['VNM-HD-901', '10/27/2026', 10, 1, 'Nghỉ phép năm (Pa)', 0, '', 'Chờ duyệt trong app', 'AN GIẢ'],
        ])))->run(2026);

        $this->assertSame([1, 1], [$r['approved_from_ledger'], $r['requests_not_in_ledger']]);
        $this->assertSame(['approved', 'Đã chốt trong sổ Data AL2026'], [$pending->fresh()->status, $pending->fresh()->approver_name]);
        $out = LeaveRequest::where('start_date', '2026-01-05')->sole();
        $this->assertSame(['approved', 0.0], [$out->status, $out->hr_paid_days]);
        $this->assertStringContainsString('Không có trong sổ', $out->hr_adjust_note);
        $this->assertSame(2.0, LeaveRules::balance($this->an->id, 2026)['used']); // 0 + 1 + 1, khớp sổ
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->addRow(['ts' => '2026-10-01 08:00:00']);
        Sync::fromSettings()->run();
        $r = (new LedgerImport($this->ledger([['VNM-HD-901', '11/2/2026', 11, 0, 'Nghỉ phép năm (Pa)', 0, '', '', 'AN GIẢ']])))->run(2026, dryRun: true);
        $this->assertSame(1, $r['changed']);
        $this->assertNull(LeaveRequest::sole()->hr_paid_days);
        $this->assertSame('2026-10-21 00:00:00', Settings::get()['cutover_at']);
    }

    public function test_create_missing_employees_only_for_codes_with_unmatched_requests(): void
    {
        $this->addRow(['ts' => '2026-10-01 08:00:00', 'code' => 'VNM-HD-777', 'email' => 'la@helidirect.com', 'name' => 'Người Lạ']);
        Sync::fromSettings()->run();
        $csv = tempnam(sys_get_temp_dir(), 'al').'.csv';
        file_put_contents($csv, implode("\n", [
            ',ANNUAL LEAVE LOG 2026', '1,2,3',
            'Employee Code,Employee Name,Dept,Tittle,Category,Joined Date,Seniority time',
            'VNM-HD-901,AN GIẢ,MKT,Content,HO,1-Jan-2020,6',      // đã có hồ sơ
            'VNM-HD-777,NGƯỜI LẠ,CAR,Sales,CAR,8/11/2025,1',      // có đơn chưa khớp → tạo
            'VNM-HD-778,CHỈ TRONG BẢNG,CAR,Sales,CAR,5/13/2026,0', // không có đơn → bỏ qua
        ]));

        Artisan::call('hr:leave-sheet-employees', ['--csv' => [$csv]]);
        $e = Employee::where('employee_code', 'VNM-HD-777')->sole();
        $this->assertSame(['NGƯỜI LẠ', 'CAR', 'Sales', 'left', 'la@helidirect.com', '2025-08-11'],
            [$e->full_name, $e->department, $e->title, $e->status, $e->email, $e->start_date->format('Y-m-d')]);
        $this->assertFalse(Employee::where('employee_code', 'VNM-HD-778')->exists());

        Sync::fromSettings()->run(); // đơn trước đây chưa khớp giờ khớp được
        $this->assertSame(1, LeaveRequest::where('employee_id', $e->id)->count());
        @unlink($csv);
        $this->assertSame(Parser::PRE_CUTOVER_APPROVER, LeaveRequest::where('employee_id', $e->id)->value('approver_name'));
    }
}
