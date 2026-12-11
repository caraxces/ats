<?php

namespace Tests\Feature\Leave;

use App\Models\AuditLog;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Đơn nghỉ: selftest nhóm I + phạm vi dữ liệu (RLS cũ) + quy tắc tg_leave_guard. */
class LeaveRequestsTest extends TestCase
{
    use LeaveTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeave();
    }

    // ---------- selftest I ----------

    public function test_i1_default_leave_types_by_labour_law(): void
    {
        $r = $this->actingAs($this->userFor($this->staffA))->getJson('/api/leave-types')->assertOk();
        $keys = array_column($r->json('data'), 'key');
        foreach (['annual', 'sick', 'unpaid', 'maternity'] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertSame('annual', $keys[0]);
        $this->assertEquals(12, LeaveType::find('annual')->default_days);
    }

    public function test_i2_work_days_skip_saturday_and_sunday(): void
    {
        $this->assertSame(5, LeaveRules::workDays('2026-10-12', '2026-10-16')); // T2–T6
        $this->assertSame(5, LeaveRules::workDays('2026-10-12', '2026-10-18')); // cả tuần
        $this->assertSame(0, LeaveRules::workDays('2026-10-17', '2026-10-18')); // cuối tuần
        $this->assertSame(1, LeaveRules::workDays('2026-10-21', '2026-10-21'));
    }

    public function test_i3_new_request_defaults_to_pending_and_days_are_auto_computed(): void
    {
        $u = $this->userFor($this->staffA);
        $r = $this->actingAs($u)->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'reason' => 'Về quê',
        ])->assertCreated();

        $r->assertJsonPath('data.status', 'pending')->assertJsonPath('data.days', 5)
            ->assertJsonPath('data.employee_id', $this->staffA->id)->assertJsonPath('data.employee_name', 'An')
            ->assertJsonPath('data.type_label', 'Phép năm')->assertJsonPath('message', 'Đã gửi đơn nghỉ, chờ duyệt');
        $this->assertSame($u->id, LeaveRequest::first()->created_by);
    }

    public function test_days_entered_by_hand_are_kept(): void
    {
        $this->actingAs($this->userFor($this->staffA))->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => 0.5,
        ])->assertCreated()->assertJsonPath('data.days', 0.5);
    }

    public function test_i4_end_before_start_is_rejected(): void
    {
        $this->actingAs($this->userFor($this->staffA))->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-11-10', 'end_date' => '2026-11-01', 'days' => 1,
        ])->assertUnprocessable()->assertJsonPath('errors.end_date.0', 'Ngày kết thúc phải sau ngày bắt đầu');

        $this->postJson('/api/leave-requests', ['type_key' => 'annual'])
            ->assertUnprocessable()->assertJsonPath('errors.start_date.0', 'Chọn ngày bắt đầu và kết thúc');
    }

    public function test_i5_unknown_leave_type_is_rejected(): void
    {
        $this->actingAs($this->userFor($this->staffA))->postJson('/api/leave-requests', [
            'type_key' => 'nghi_choi', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('type_key');
    }

    public function test_days_must_be_positive_weekend_only_request_is_rejected(): void
    {
        $this->actingAs($this->userFor($this->staffA))->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-10-24', 'end_date' => '2026-10-25',
        ])->assertUnprocessable()->assertJsonPath('errors.days.0', 'Số ngày nghỉ phải lớn hơn 0');
        $this->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-10-24', 'end_date' => '2026-10-25', 'days' => -1,
        ])->assertUnprocessable()->assertJsonValidationErrors('days');
    }

    public function test_i6_approval_records_approver_and_time(): void
    {
        $l = $this->leave($this->staffA);
        $hr = $this->hr();
        $this->actingAs($hr)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])
            ->assertOk()->assertJsonPath('message', 'Đã duyệt đơn')
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approver_name', $hr->email);

        $l->refresh();
        $this->assertNotNull($l->decided_at);
        $this->assertNull($l->decision_note);
        $this->assertTrue(AuditLog::where('action', 'leave.approve')->where('subject_id', $l->id)->exists());
    }

    // ---------- tạo đơn: quy tắc người không phải HR ----------

    public function test_non_hr_without_linked_employee_cannot_file_leave(): void
    {
        $this->actingAs($this->userFor(null))->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02',
        ])->assertUnprocessable()->assertJsonPath('message', 'Chưa gắn hồ sơ nhân sự cho tài khoản này');
    }

    public function test_non_hr_insert_is_forced_to_own_pending_without_approver_fields(): void
    {
        $this->actingAs($this->userFor($this->staffA))->postJson('/api/leave-requests', [
            'employee_id' => $this->other->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02',
            'status' => 'approved', 'approver_name' => 'gia@helidirect.com', 'decided_at' => '2026-10-01 00:00:00',
            'decision_note' => 'tự duyệt',
        ])->assertCreated();

        $l = LeaveRequest::sole();
        $this->assertSame($this->staffA->id, $l->employee_id);
        $this->assertSame('pending', $l->status);
        $this->assertNull($l->approver_name);
        $this->assertNull($l->decided_at);
        $this->assertNull($l->decision_note);
    }

    public function test_hr_files_for_any_employee_and_must_pick_one(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr)->postJson('/api/leave-requests', [
            'type_key' => 'sick', 'start_date' => '2026-11-02', 'end_date' => '2026-11-03',
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        $this->postJson('/api/leave-requests', [
            'employee_id' => $this->other->id, 'type_key' => 'sick', 'start_date' => '2026-11-02', 'end_date' => '2026-11-03',
        ])->assertCreated()->assertJsonPath('data.employee_id', $this->other->id)->assertJsonPath('data.days', 2);
    }

    public function test_create_requires_leave_create_permission(): void
    {
        $u = $this->userWithPerms(['leave.view'], 'staff');
        $u->update(['employee_id' => $this->staffA->id]);
        $this->actingAs($u)->postJson('/api/leave-requests', [
            'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02',
        ])->assertForbidden();
    }

    // ---------- phạm vi xem ----------

    public function test_hr_sees_everything(): void
    {
        foreach ([$this->boss, $this->staffA, $this->grand, $this->other] as $e) {
            $this->leave($e);
        }
        $r = $this->actingAs($this->hr())->getJson('/api/leave-requests')->assertOk();
        $this->assertCount(4, $r->json('data'));
        $this->assertCount(4, $r->json('queue'));
        $this->assertNull($r->json('summary')); // HR chưa gắn hồ sơ
        $this->assertTrue($r->json('can.balances'));
    }

    public function test_manager_sees_own_and_direct_reports_only_one_level(): void
    {
        $own = $this->leave($this->boss);
        $a = $this->leave($this->staffA);
        $b = $this->leave($this->staffB, ['status' => 'approved']);
        $this->leave($this->grand);
        $this->leave($this->other);

        $r = $this->actingAs($this->userFor($this->boss, 'manager'))->getJson('/api/leave-requests')->assertOk();
        $this->assertEqualsCanonicalizing([$own->id, $a->id, $b->id], array_column($r->json('data'), 'id'));
        // Chờ bạn duyệt: chỉ đơn chờ của cấp dưới trực tiếp, không có đơn của chính mình.
        $this->assertSame([$a->id], array_column($r->json('queue'), 'id'));
        $this->assertFalse($r->json('can.balances'));
    }

    public function test_staff_sees_only_own_and_user_without_employee_sees_nothing(): void
    {
        $mine = $this->leave($this->staffA);
        $this->leave($this->staffB);
        $r = $this->actingAs($this->userFor($this->staffA))->getJson('/api/leave-requests')->assertOk();
        $this->assertSame([$mine->id], array_column($r->json('data'), 'id'));
        $this->assertSame([], $r->json('queue'));

        $r = $this->actingAs($this->userFor(null))->getJson('/api/leave-requests')->assertOk();
        $this->assertSame([], $r->json('data'));
        $this->assertNull($r->json('summary'));
    }

    public function test_list_requires_view_permission(): void
    {
        $u = $this->userWithPerms(['jobs.view'], 'staff');
        $this->actingAs($u)->getJson('/api/leave-requests')->assertForbidden();
    }

    // ---------- sửa đơn ----------

    public function test_non_hr_edits_own_pending_and_stays_pending(): void
    {
        $l = $this->leave($this->staffA);
        $this->actingAs($this->userFor($this->staffA))->patchJson("/api/leave-requests/{$l->id}", [
            'type_key' => 'sick', 'start_date' => '2026-11-02', 'end_date' => '2026-11-03', 'status' => 'approved',
            'employee_id' => $this->other->id,
        ])->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.days', 2)
            ->assertJsonPath('data.type_key', 'sick')->assertJsonPath('data.employee_id', $this->staffA->id);
    }

    public function test_non_hr_cannot_edit_decided_request_or_someone_elses(): void
    {
        $done = $this->leave($this->staffA, ['status' => 'approved']);
        $u = $this->userFor($this->staffA);
        $body = ['type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02'];
        $this->actingAs($u)->patchJson("/api/leave-requests/{$done->id}", $body)
            ->assertForbidden()->assertJsonPath('message', 'Đơn đã được xử lý — liên hệ HR nếu cần sửa');

        // Quản lý không sửa đơn của cấp dưới qua form (chỉ duyệt/từ chối).
        $a = $this->leave($this->staffA);
        $this->actingAs($this->userFor($this->boss, 'manager'))->patchJson("/api/leave-requests/{$a->id}", $body)->assertForbidden();

        // Ngoài phạm vi: như không tồn tại.
        $o = $this->leave($this->other);
        $this->actingAs($u)->patchJson("/api/leave-requests/{$o->id}", $body)->assertNotFound();
    }

    public function test_hr_edits_any_request_and_status_change_records_decider(): void
    {
        $l = $this->leave($this->other);
        $hr = $this->hr();
        $this->actingAs($hr)->patchJson("/api/leave-requests/{$l->id}", [
            'employee_id' => $this->other->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-04',
            'days' => 2.5, 'status' => 'rejected',
        ])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.days', 2.5)
            ->assertJsonPath('data.approver_name', $hr->email);
        $this->assertNotNull($l->fresh()->decided_at);

        $this->patchJson("/api/leave-requests/{$l->id}", [
            'employee_id' => $this->other->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-04',
            'status' => 'cancelled',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_status_change_to_approved_via_form_needs_approve_permission(): void
    {
        $u = $this->userWithPerms(['leave.view', 'leave.edit'], 'hr');
        $l = $this->leave($this->other);
        $this->actingAs($u)->patchJson("/api/leave-requests/{$l->id}", [
            'employee_id' => $this->other->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-04',
            'status' => 'approved',
        ])->assertForbidden();
        $this->assertSame('pending', $l->fresh()->status);
    }

    // ---------- duyệt / từ chối ----------

    public function test_manager_approves_direct_report_but_not_self_or_grand_report(): void
    {
        $boss = $this->userFor($this->boss, 'manager');
        $a = $this->leave($this->staffA);
        $own = $this->leave($this->boss);
        $g = $this->leave($this->grand);

        $this->actingAs($boss)->postJson("/api/leave-requests/{$own->id}/decide", ['status' => 'approved'])
            ->assertForbidden()->assertJsonPath('message', 'Không thể tự duyệt đơn nghỉ của chính mình');
        $this->postJson("/api/leave-requests/{$g->id}/decide", ['status' => 'approved'])->assertNotFound();
        $this->postJson("/api/leave-requests/{$a->id}/decide", ['status' => 'rejected', 'note' => 'Trùng lịch dự án'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_note', 'Trùng lịch dự án')
            ->assertJsonPath('data.approver_name', $boss->email);
        $this->assertTrue(AuditLog::where('action', 'leave.reject')->exists());
    }

    public function test_decide_requires_approve_permission(): void
    {
        $l = $this->leave($this->staffA);
        // Ma trận mặc định: nhân viên không có quyền duyệt.
        $u = $this->userFor($this->boss, 'staff');
        $this->actingAs($u)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertForbidden();
        $this->assertSame('pending', $l->fresh()->status);
    }

    public function test_second_decision_is_refused_optimistically(): void
    {
        $l = $this->leave($this->staffA);
        $this->actingAs($this->hr())->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
        $this->actingAs($this->userFor($this->boss, 'manager'))
            ->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'rejected'])
            ->assertStatus(409)->assertJsonPath('message', 'Đơn này đã được người khác xử lý');
        $this->assertSame('approved', $l->fresh()->status);
    }

    public function test_hr_may_approve_own_request(): void
    {
        $hr = $this->hr($this->other);
        $l = $this->leave($this->other);
        $this->actingAs($hr)->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
    }

    public function test_decide_validates_status(): void
    {
        $l = $this->leave($this->staffA);
        $this->actingAs($this->hr())->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'cancelled'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    // ---------- xoá ----------

    public function test_only_hr_with_delete_permission_deletes(): void
    {
        $l = $this->leave($this->staffA);
        $this->actingAs($this->userFor($this->staffA))->deleteJson("/api/leave-requests/{$l->id}")->assertForbidden();
        $u = $this->userWithPerms(['leave.view', 'leave.delete'], 'manager');
        $this->actingAs($u)->deleteJson("/api/leave-requests/{$l->id}")->assertForbidden();

        $this->actingAs($this->hr())->deleteJson("/api/leave-requests/{$l->id}")->assertNoContent();
        $this->assertModelMissing($l);
        $this->assertTrue(AuditLog::where('action', 'leave.delete')->exists());
    }

    public function test_row_flags_follow_rules(): void
    {
        $this->leave($this->staffA);
        $this->leave($this->staffA, ['status' => 'approved', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'days' => 1]);
        $r = $this->actingAs($this->userFor($this->staffA))->getJson('/api/leave-requests')->assertOk();
        $flags = collect($r->json('data'))->mapWithKeys(fn ($l) => [$l['status'] => $l['can_edit']]);
        $this->assertTrue($flags['pending']);
        $this->assertFalse($flags['approved']);
        $this->assertSame('Đã duyệt', collect($r->json('data'))->firstWhere('status', 'approved')['status_label']);
    }
}
