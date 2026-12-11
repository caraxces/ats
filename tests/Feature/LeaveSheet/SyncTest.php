<?php

namespace Tests\Feature\LeaveSheet;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Services\LeaveRules;
use App\Services\LeaveSheet\Parser;
use App\Services\LeaveSheet\Settings;
use App\Services\LeaveSheet\Sync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Đồng bộ Sheet → đơn nghỉ (Http::fake, dữ liệu giả). */
class SyncTest extends TestCase
{
    use RefreshDatabase, SheetFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSheet();
    }

    private function sync(): array
    {
        return Sync::fromSettings()->run();
    }

    public function test_falls_back_to_unique_full_name_when_code_is_wrong(): void
    {
        $this->addRow(['code' => 'VNM-HD-90', 'email' => 'khac@example.com', 'name' => '  bình   GIẢ ']); // mã thiếu số, tên khác hoa/thường
        $this->addRow(['ts' => '2026-10-20 09:00:00', 'code' => 'BÌNH GIẢ', 'email' => 'khac2@example.com', 'name' => 'Bình Giả']); // gõ tên vào ô mã
        Employee::create(['full_name' => 'Trùng Tên', 'status' => 'active']);
        Employee::create(['full_name' => 'Trung Ten', 'status' => 'active']);
        $this->addRow(['ts' => '2026-10-20 10:00:00', 'code' => 'VNM-HD-1', 'email' => 'x3@example.com', 'name' => 'Trùng Tên']); // tên không duy nhất

        $s = $this->sync();
        $this->assertSame(2, $s['by_match']['name']);
        $this->assertSame(1, $s['by_match']['none']);
        $this->assertSame(2, LeaveRequest::where('employee_id', $this->binh->id)->count());
        $this->assertStringContainsString('khớp theo họ tên', implode(' ', LeaveSheetRow::where('match_status', 'imported')->first()->warnings));
    }

    public function test_code_of_a_colleague_with_a_clearly_different_name_matches_by_name(): void
    {
        // Bình gõ nhầm mã của An (VNM-HD-901): tên trên Form khớp duy nhất Bình → gán cho Bình, kèm cảnh báo.
        $this->addRow(['code' => 'VNM-HD-901', 'email' => 'binh@example.com', 'name' => 'Bình Giả']);
        // Tên viết khác hoa/thường của chính chủ mã, hoặc tên không có trong hồ sơ → vẫn theo mã.
        $this->addRow(['ts' => '2026-10-20 09:00:00', 'code' => 'VNM-HD-901', 'name' => 'AN GIẢ']);
        $this->addRow(['ts' => '2026-10-20 10:00:00', 'code' => 'VNM-HD-901', 'name' => 'Tên Lạ']);

        $s = $this->sync();
        $this->assertSame([1, 2], [$s['by_match']['code_conflict'], $s['by_match']['code']]);
        $this->assertSame(1, LeaveRequest::where('employee_id', $this->binh->id)->count());
        $this->assertSame(2, LeaveRequest::where('employee_id', $this->an->id)->count());
    }

    public function test_imports_matches_by_code_then_email_and_keeps_unmatched(): void
    {
        $this->addRow(['code' => " \tvnm-hd-901 "]);                                            // mã dính tab, chữ thường
        $this->addRow(['ts' => '2026-10-20 09:00:00', 'code' => '', 'email' => 'AN@example.com']); // không mã → email
        $this->addRow(['ts' => '2026-10-20 10:00:00', 'code' => 'VNM-HD-777', 'email' => 'la@example.com', 'name' => 'Người Lạ']);
        $this->addRow(['ts' => '2026-10-20 11:00:00', 'code' => 'VMM-HD-902', 'email' => 'x@example.com']); // gõ sai tiền tố

        $s = $this->sync();
        $this->assertSame([4, 3, 1, 0], [$s['rows'], $s['new'], $s['unmatched'], $s['errors']]);
        $this->assertSame(['code' => 1, 'email' => 1, 'fuzzy' => 1, 'name' => 0, 'code_conflict' => 0, 'alias' => 0, 'none' => 1], $s['by_match']);
        $this->assertSame(2, LeaveRequest::where('employee_id', $this->an->id)->count());
        $this->assertSame(1, LeaveRequest::where('employee_id', $this->binh->id)->count());
        $l = LeaveRequest::where('employee_id', $this->an->id)->orderBy('submitted_at')->first();
        $this->assertSame(['form', 'annual', 'pending', '08:00', '17:00', ['sep@example.com'], 'MKT', 'an@example.com'],
            [$l->source, $l->type_key, $l->status, $l->start_time, $l->end_time, $l->approver_emails, $l->form_department, $l->submitter_email]);
        $un = LeaveSheetRow::where('match_status', 'unmatched')->first();
        $this->assertSame(['VNM-HD-777', 'la@example.com', 'Người Lạ', 4], [$un->emp_code, $un->emp_email, $un->emp_name, $un->row_number]);

        $state = Settings::state();
        $this->assertTrue($state['ok']);
        $this->assertSame(3, $state['new']);
        $this->assertNotEmpty($state['last_run_at']);
    }

    public function test_rerun_is_idempotent(): void
    {
        $this->addRow();
        $this->addRow(['ts' => '2026-10-20 09:00:00', 'kind' => 'Không', 'total' => 0, 'paid' => 0, 'other' => 'Làm việc tại nhà']);
        $this->sync();
        $s = $this->sync();
        $this->assertSame([0, 0, 2], [$s['new'], $s['updated'], $s['unchanged']]);
        $this->assertSame(2, LeaveRequest::count());
        $this->assertSame(2, LeaveSheetRow::count());
    }

    public function test_cutover_old_rows_are_approved_by_email_new_rows_pending_and_history_tab_is_read(): void
    {
        $this->addRow(['ts' => '2026-10-10 08:00:00', 'sd' => '2026-10-12', 'ed' => '2026-10-12']);
        $this->addRow(['ts' => '2026-10-16 08:00:00']);
        $this->tabs['Form Responses 2025'][] = array_slice(self::formRow(['ts' => '2025-03-01 08:00:00', 'sd' => '2025-03-03', 'ed' => '2025-03-03']), 0, 24);
        $s = $this->sync();
        $this->assertSame(3, $s['new']);
        $old = LeaveRequest::whereDate('start_date', '2026-10-12')->first();
        $this->assertSame(['approved', Parser::PRE_CUTOVER_APPROVER], [$old->status, $old->approver_name]);
        $this->assertSame('pending', LeaveRequest::whereDate('start_date', '2026-11-02')->value('status'));
        $this->assertSame('approved', LeaveRequest::whereYear('start_date', 2025)->value('status'));
        $this->assertSame(['approved' => 2, 'pending' => 1], $s['by_status']);
    }

    public function test_sheet_status_column_is_honoured_on_first_import(): void
    {
        $this->tabs['Form Responses'][0][24] = 'Trạng thái duyệt (HR)';
        $this->tabs['Form Responses'][0][25] = 'Người duyệt';
        $r = self::formRow(['ts' => '2026-10-16 08:00:00']);
        $r[24] = 'Từ chối';
        $r[25] = 'sep@example.com';
        $this->tabs['Form Responses'][] = $r;
        $this->sync();
        $l = LeaveRequest::first();
        $this->assertSame(['rejected', 'sep@example.com'], [$l->status, $l->approver_name]);
    }

    public function test_respondent_edit_updates_fields_but_not_decided_status(): void
    {
        $n = $this->addRow(['ts' => '2026-10-16 08:00:00']);
        $this->sync();
        $l = LeaveRequest::first();
        $l->forceFill(['status' => 'approved', 'approver_name' => 'sep@example.com', 'decided_at' => now()])->save();

        // Google Form: sửa câu trả lời → dòng cũ được cập nhật tại chỗ, dấu thời gian đổi.
        $this->tabs['Form Responses'][$n - 1] = self::formRow(['ts' => '2026-10-17 10:00:00', 'sd' => '2026-11-05', 'ed' => '2026-11-06', 'total' => 2, 'paid' => 2]);
        $s = $this->sync();
        $this->assertSame([0, 1, 0], [$s['new'], $s['updated'], $s['removed']]);
        $l->refresh();
        $this->assertSame(['2026-11-05', 2.0, 'approved', 'sep@example.com'], [$l->start_date->format('Y-m-d'), $l->days, $l->status, $l->approver_name]);
        $this->assertSame(1, LeaveRequest::count());
        $this->assertSame(LeaveSheetRow::first()->source_key, $l->source_ref);
        $this->assertStringContainsString('sửa đơn sau khi đã có kết quả', implode('|', LeaveSheetRow::first()->warnings));

        // Sửa tay trên Sheet (giữ dấu thời gian) cũng cập nhật.
        $this->tabs['Form Responses'][$n - 1][21] = 'Đi khám bệnh';
        $this->assertSame(1, $this->sync()['updated']);
        $this->assertSame('Đi khám bệnh', $l->fresh()->reason);
    }

    public function test_row_removed_from_sheet_is_marked_and_request_kept_and_restored_when_back(): void
    {
        $this->addRow();
        $this->addRow(['ts' => '2026-10-20 09:00:00', 'sd' => '2026-11-09', 'ed' => '2026-11-09']);
        $this->sync();
        $gone = array_splice($this->tabs['Form Responses'], 1, 1);
        $s = $this->sync();
        $this->assertSame(1, $s['removed']);
        $this->assertSame(2, LeaveRequest::count());
        $this->assertSame(1, LeaveSheetRow::where('match_status', 'removed')->count());
        // dòng còn lại dịch lên dòng 2 nhưng vẫn cùng khoá → không tạo đơn mới
        $this->assertSame(0, $s['new']);
        $this->assertSame(2, LeaveSheetRow::where('match_status', 'imported')->value('row_number'));

        $this->tabs['Form Responses'][] = $gone[0];
        $s = $this->sync();
        $this->assertSame([1, 0], [$s['restored'], $s['new']]);
        $this->assertSame(0, LeaveSheetRow::where('match_status', 'removed')->count());
    }

    public function test_parse_error_rows_are_staged_not_imported(): void
    {
        $this->addRow(['sd' => 'mai']);
        $s = $this->sync();
        $this->assertSame(1, $s['errors']);
        $this->assertSame(0, LeaveRequest::count());
        $this->assertSame('error', LeaveSheetRow::first()->match_status);
    }

    public function test_deleted_request_is_not_reimported(): void
    {
        $this->addRow();
        $this->sync();
        $this->actingAs($this->hrUser)->deleteJson('/api/leave-requests/'.LeaveRequest::first()->id)->assertNoContent();
        $this->assertSame(0, $this->sync()['new']);
        $this->assertSame(0, LeaveRequest::count());
        $this->assertSame('ignored', LeaveSheetRow::first()->match_status);
    }

    public function test_unreadable_tab_is_reported(): void
    {
        unset($this->tabs['Form Responses 2025']);
        $this->addRow();
        $s = $this->sync();
        $this->assertSame(1, $s['new']);
        $this->assertArrayHasKey('Form Responses 2025', $s['tab_errors']);
        $this->assertFalse(Settings::state()['ok']);
    }

    public function test_balance_used_counts_only_paid_part(): void
    {
        $this->addRow(['ts' => '2026-10-10 08:00:00', 'total' => 1.5, 'paid' => 1, 'unpaid' => 0.5]); // trước mốc → đã duyệt
        $this->sync();
        $this->assertSame(1.0, LeaveRules::balance($this->an->id, 2026)['used']);
    }

    public function test_command_reads_csv_and_dry_run_writes_nothing(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'lv').'.csv';
        $fh = fopen($csv, 'w');
        fputcsv($fh, self::HEADER, ',', '"', '');
        fputcsv($fh, ['10/20/2026 8:30:00', 'an@example.com', "VNM-HD-901\t", 'An Giả', 'MKT', '11/2/2026', '8:00:00 AM', '11/2/2026', '12:00:00 PM',
            '0.5', '0.5', '0', '', '', '', '', '', 'Nghỉ phép năm (Pa)', '', '', '', '', '', 'sep@example.com'], ',', '"', '');
        fputcsv($fh, ['10/20/2026 9:30:00', 'la@example.com', 'VNM-HD-777', 'Người Lạ', 'IT', '20/01/2025', '8:00:00 AM', '1/24/2025', '5:00:00 PM',
            '0', '0', '0', '', '90 phút/ngày PM', '', '', '', 'Quyền lợi phụ nữ: Kinh  nguyệt', '', '', '', '', '', ''], ',', '"', '');
        fclose($fh);

        $this->artisan('hr:sync-leave-sheet', ['--csv' => $csv, '--dry-run' => true])
            ->expectsOutputToContain('CHẠY THỬ')->assertSuccessful();
        $this->assertSame(0, LeaveRequest::count());
        $this->assertSame(0, LeaveSheetRow::count());

        $this->artisan('hr:sync-leave-sheet', ['--csv' => $csv, '--tab' => 'Form Responses', '--cutover' => '2026-10-20 09:00'])->assertSuccessful();
        $l = LeaveRequest::sole();
        $this->assertSame(['annual', 0.5, 'approved', '12:00'], [$l->type_key, $l->days, $l->status, $l->end_time]);
        $this->assertSame(1, LeaveSheetRow::where('match_status', 'unmatched')->count());
        $this->artisan('hr:sync-leave-sheet', ['--csv' => $csv, '--cutover' => '2026-10-20 09:00'])->assertSuccessful();
        $this->assertSame(1, LeaveRequest::count()); // chạy lại không nhân đôi
        @unlink($csv);
    }

    public function test_command_skips_when_disabled(): void
    {
        Settings::put(['enabled' => false] + Settings::get());
        $this->addRow();
        $this->artisan('hr:sync-leave-sheet')->expectsOutputToContain('đang tắt')->assertSuccessful();
        $this->assertSame(0, LeaveRequest::count());
        $this->artisan('hr:sync-leave-sheet', ['--force' => true])->assertSuccessful();
        $this->assertSame(1, LeaveRequest::count());
    }
}
