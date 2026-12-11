<?php

namespace Tests\Feature\LeaveSheet;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Models\User;
use App\Services\LeaveRules;
use App\Services\LeaveSheet\Settings;
use App\Services\LeaveSheet\Sync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Duyệt theo email quản lý ghi trên Form + ghi ngược Sheet + thư báo. Dữ liệu giả. */
class ApprovalWriteBackTest extends TestCase
{
    use RefreshDatabase, SheetFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSheet();
    }

    private function importOne(array $o = []): LeaveRequest
    {
        $this->addRow($o + ['ts' => '2026-10-20 08:30:00']);
        Sync::fromSettings()->run();

        return LeaveRequest::latest('submitted_at')->firstOrFail();
    }

    public function test_listed_manager_sees_and_decides_without_manager_id(): void
    {
        $l = $this->importOne(['approver' => 'Sếp <SEP@example.com>; pho@example.com']);
        $this->assertNull($this->an->manager_id);
        // sepUser: email tài khoản khác, nhưng email hồ sơ nhân sự đã gắn = sep@example.com
        $r = $this->actingAs($this->sepUser)->getJson('/api/leave-requests')->assertOk();
        $this->assertSame([$l->id], array_column($r->json('data'), 'id'));
        $this->assertSame([$l->id], array_column($r->json('queue'), 'id'));
        $r->assertJsonPath('data.0.source', 'form')->assertJsonPath('data.0.listed_approver', true)
            ->assertJsonPath('data.0.start_time', '08:00')->assertJsonPath('data.0.department', 'MKT'); // hồ sơ chưa có phòng ban → lấy theo Form

        // Người không có tên trong danh sách và không phải quản lý → không thấy, không duyệt được
        $stranger = User::factory()->role('manager')->create(['email' => 'khac@example.com']);
        $this->assertSame([], $this->actingAs($stranger)->getJson('/api/leave-requests')->json('data'));
        $this->actingAs($stranger)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertNotFound();

        // Phó (chỉ có tài khoản, chưa gắn hồ sơ) cũng duyệt được theo email
        $pho = User::factory()->role('manager')->create(['email' => 'pho@example.com']);
        $this->assertTrue(LeaveRules::canDecide($pho, $l));

        $this->actingAs($this->sepUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_nobody_but_hr_self_approves_even_when_listed(): void
    {
        $l = $this->importOne(['approver' => 'an@example.com']);
        $anUser = User::factory()->role('manager')->create(['email' => 'an@example.com']); // chưa gắn hồ sơ
        $this->assertFalse(LeaveRules::canDecide($anUser, $l)); // người gửi = chính mình (email)
        $this->actingAs($anUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertForbidden();
        $this->assertTrue(LeaveRules::canDecide($this->hrUser, $l));
    }

    public function test_email_like_wildcards_do_not_leak(): void
    {
        $this->importOne(['approver' => 'a_b@example.com']);
        $u = User::factory()->role('manager')->create(['email' => 'axb@example.com']);
        $this->assertSame([], $this->actingAs($u)->getJson('/api/leave-requests')->json('data'));
        $ok = User::factory()->role('manager')->create(['email' => 'a_b@example.com']);
        $this->assertCount(1, $this->actingAs($ok)->getJson('/api/leave-requests')->json('data'));
    }

    public function test_decision_is_written_back_creating_headers_in_blank_columns(): void
    {
        $l = $this->importOne();
        $this->actingAs($this->sepUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'rejected', 'note' => '=HYPERLINK("x")'])
            ->assertOk();

        $w = collect($this->writes)->mapWithKeys(fn ($x) => [$x[0] => $x[1]])->all();
        // Cột Y..AB (sau cột X email quản lý; tiêu đề "Column 24", "Column 1".. và trống) → ghi tiêu đề hàng 1
        $this->assertSame('Trạng thái duyệt (HR)', $w["'Form Responses'!Y1"]);
        $this->assertSame('Người duyệt', $w["'Form Responses'!Z1"]);
        $this->assertSame('Thời điểm duyệt', $w["'Form Responses'!AA1"]);
        $this->assertSame('Ghi chú duyệt', $w["'Form Responses'!AB1"]);
        $this->assertSame('Từ chối', $w["'Form Responses'!Y2"]);
        $this->assertSame('sep.account@example.com', $w["'Form Responses'!Z2"]);
        $this->assertSame('2026-10-21 09:00', $w["'Form Responses'!AA2"]);
        $this->assertSame("'=HYPERLINK(\"x\")", $w["'Form Responses'!AB2"]); // chặn công thức
        $stg = LeaveSheetRow::first();
        $this->assertFalse($stg->writeback_pending);
        $this->assertNotNull($stg->written_back_at);
        $this->assertTrue(AuditLog::where('action', 'leave_sheet.writeback')->exists());

        // Lần sau: tiêu đề đã có → chỉ ghi ô của dòng; đồng bộ lại không coi là "sửa đơn"
        $this->writes = [];
        $this->addRow(['ts' => '2026-10-20 10:00:00', 'sd' => '2026-11-10', 'ed' => '2026-11-10']);
        $s = Sync::fromSettings()->run();
        $this->assertSame([1, 0], [$s['new'], $s['updated']]);
        $l2 = LeaveRequest::whereDate('start_date', '2026-11-10')->first();
        $this->actingAs($this->hrUser)->postJson("/api/leave-requests/{$l2->id}/decide", ['status' => 'approved'])->assertOk();
        $this->assertSame(["'Form Responses'!Y3", "'Form Responses'!Z3", "'Form Responses'!AA3", "'Form Responses'!AB3"], array_column($this->writes, 0));
        $this->assertSame('Đã duyệt', $this->tabs['Form Responses'][2][24]);
        $this->assertSame('rejected', $l->fresh()->status);
    }

    public function test_row_is_located_by_key_after_rows_shift(): void
    {
        $this->addRow(['ts' => '2026-10-20 07:00:00', 'email' => 'binh@example.com', 'code' => 'VNM-HD-902']);
        $l = $this->importOne();
        array_splice($this->tabs['Form Responses'], 1, 1); // ai đó xoá dòng 2 trên Sheet → đơn của An lên dòng 2
        $this->actingAs($this->hrUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
        $this->assertContains("'Form Responses'!Y2", array_column($this->writes, 0));
        $this->assertSame(2, LeaveSheetRow::where('leave_request_id', $l->id)->value('row_number'));
    }

    public function test_writeback_error_does_not_break_decision_and_is_retried_on_next_sync(): void
    {
        $l = $this->importOne();
        $this->failWrites = 'Backend Error';
        $this->actingAs($this->hrUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.sheet.writeback_pending', true);
        $stg = LeaveSheetRow::first();
        $this->assertTrue($stg->writeback_pending);
        $this->assertStringContainsString('Backend Error', $stg->writeback_error);

        $this->failWrites = null;
        $s = Sync::fromSettings()->run();
        $this->assertSame([1, 0], [$s['writeback_ok'], $s['writeback_failed']]);
        $this->assertFalse($stg->fresh()->writeback_pending);
        $this->assertSame('Đã duyệt', $this->tabs['Form Responses'][1][24]);
    }

    public function test_not_enough_blank_columns_reports_error(): void
    {
        $this->tabs['Form Responses'][0] = array_slice(self::HEADER, 0, 26); // chỉ còn Y, Z
        $l = $this->importOne();
        $this->actingAs($this->hrUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
        $this->assertStringContainsString('không còn đủ cột trống', LeaveSheetRow::first()->writeback_error);
        $this->assertSame([], $this->writes);
    }

    public function test_writeback_disabled_writes_nothing_and_hr_form_status_change_writes(): void
    {
        Settings::put(['writeback' => false] + Settings::get());
        $l = $this->importOne();
        $this->actingAs($this->hrUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
        $this->assertSame([], $this->writes);
        $this->assertFalse(LeaveSheetRow::first()->writeback_pending);

        Settings::put(['writeback' => true] + Settings::get());
        $this->actingAs($this->hrUser)->patchJson("/api/leave-requests/{$l->id}", [
            'employee_id' => $this->an->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'status' => 'cancelled',
        ])->assertOk();
        $this->assertSame('Đã huỷ', $this->tabs['Form Responses'][1][24]);
        $l->refresh();
        $this->assertSame(['08:00', ['sep@example.com']], [$l->start_time, $l->approver_emails]); // trường Form giữ nguyên
    }

    public function test_notifications_off_by_default_and_sent_via_gmail_when_on(): void
    {
        $l = $this->importOne();
        $this->actingAs($this->hrUser)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
        $this->assertSame([], $this->sent);

        Settings::put(['notify_managers' => true, 'notify_employee' => true] + Settings::get());
        $this->addRow(['ts' => '2026-10-20 11:00:00', 'sd' => '2026-11-12', 'ed' => '2026-11-12']);
        $s = Sync::fromSettings()->run();
        $this->assertSame(1, $s['notified']);
        $mail = base64_decode(strtr($this->sent[0]['raw'], '-_', '+/'));
        $this->assertStringContainsString('To: sep@example.com', $mail);

        $l2 = LeaveRequest::whereDate('start_date', '2026-11-12')->first();
        $this->actingAs($this->sepUser)->postJson("/api/leave-requests/{$l2->id}/decide", ['status' => 'rejected'])->assertOk();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('To: an@example.com', base64_decode(strtr($this->sent[1]['raw'], '-_', '+/')));
        $this->assertTrue(AuditLog::where('action', 'leave_sheet.mail')->exists());
    }

    public function test_zero_day_overtime_request_can_be_saved_by_hr(): void
    {
        $l = $this->importOne(['kind' => 'Không', 'total' => 0, 'paid' => 0, 'ot_hours' => 4, 'ot_pay' => 'Trả  ngày nghỉ bù', 'ot_kind' => 'Cuối tuần (x2)']);
        $this->assertSame(['overtime', 0.0, 4.0], [$l->type_key, $l->days, $l->ot_hours]);
        $this->actingAs($this->hrUser)->patchJson("/api/leave-requests/{$l->id}", [
            'employee_id' => $this->an->id, 'type_key' => 'overtime', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => 0,
        ])->assertOk()->assertJsonPath('data.days', 0)->assertJsonPath('data.ot_hours', 4);
    }

    public function test_manager_role_without_approve_perm_cannot_decide_even_if_listed(): void
    {
        $l = $this->importOne(['approver' => 'viewer@example.com']);
        $u = $this->userWithPerms(['leave.view']);
        $u->forceFill(['email' => 'viewer@example.com'])->save();
        $this->actingAs($u)->getJson('/api/leave-requests')->assertOk()->assertJsonPath('queue', []);
        $this->actingAs($u)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertForbidden();
        $this->assertInstanceOf(Employee::class, $l->employee);
    }
}
