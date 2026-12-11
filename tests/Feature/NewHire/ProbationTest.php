<?php

namespace Tests\Feature\NewHire;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\OnboardingItem;
use App\Models\ProbationReview;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** Đánh giá thử việc (selftest D9, D10, L2-6) + chuỗi điều kiện "Xác nhận hoàn tất" (index.html:848-860). */
class ProbationTest extends NewHireTestCase
{
    private function review(array $data = []): TestResponse
    {
        return $this->postJson('/api/probation-reviews', $data + ['employee_id' => $this->newbie->id]);
    }

    private function completeChecklist(Employee $e): void
    {
        OnboardingItem::create(['employee_id' => $e->id, 'title' => 'Việc 1', 'done' => true, 'done_at' => now()]);
        OnboardingItem::create(['employee_id' => $e->id, 'title' => 'Việc 2', 'done' => true, 'done_at' => now()]);
    }

    public function test_total_is_mean_of_filled_scores_rounded_to_one_decimal(): void
    {
        $this->actingAs($this->hr());
        $scores = ['chuyen_mon' => 4, 'tien_do' => 5, 'thai_do' => 4, 'phoi_hop' => 4, 'tuan_thu' => 5];
        $r = $this->review(['scores' => $scores, 'reviewer' => 'Sếp Lan', 'result' => 'pass', 'strengths' => 'Nhanh'])->assertCreated();

        $r->assertJsonPath('data.total', 4.4)->assertJsonPath('data.review_date', '2026-10-21'); // D9, ngày mặc định = hôm nay
        $this->assertEquals($scores, ProbationReview::sole()->scores); // jsonb giữ nguyên

        // Tiêu chí bỏ trống = chưa chấm, không tính vào trung bình; không chấm gì → total null.
        $r2 = $this->review(['scores' => ['chuyen_mon' => 3, 'tien_do' => '', 'thai_do' => null, 'phoi_hop' => 4]])->assertCreated();
        $r2->assertJsonPath('data.total', 3.5)->assertJsonPath('data.scores', ['chuyen_mon' => 3, 'phoi_hop' => 4]);
        $this->review()->assertCreated()->assertJsonPath('data.total', null)->assertJsonPath('data.scores', []);
        $this->assertTrue(AuditLog::where('action', 'probation.create')->exists());
    }

    public function test_validation_rejects_bad_result_scores_and_missing_employee(): void
    {
        $this->actingAs($this->hr());
        $this->review(['result' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors('result'); // D10
        $this->review(['scores' => ['chuyen_mon' => 6]])->assertStatus(422)->assertJsonValidationErrors('scores.chuyen_mon');
        $this->review(['scores' => ['vui_ve' => 5]])->assertStatus(422)->assertJsonValidationErrors('scores');
        $this->postJson('/api/probation-reviews', [])->assertStatus(422)
            ->assertJsonPath('errors.employee_id.0', 'Chọn nhân sự');
    }

    public function test_update_recomputes_total_and_delete_is_audited(): void
    {
        $this->actingAs($this->hr());
        $id = $this->review(['scores' => ['chuyen_mon' => 2]])->json('data.id');
        $this->patchJson("/api/probation-reviews/{$id}", ['scores' => ['chuyen_mon' => 4, 'tien_do' => 5], 'result' => 'extend'])
            ->assertOk()->assertJsonPath('data.total', 4.5)->assertJsonPath('data.result', 'extend');
        $this->patchJson("/api/probation-reviews/{$id}", ['note' => 'Gia hạn 1 tháng'])->assertOk()->assertJsonPath('data.total', 4.5);
        // Người/lúc xác nhận không ghi được qua form.
        $this->patchJson("/api/probation-reviews/{$id}", ['confirmed_at' => now()->toIso8601String()])->assertOk()
            ->assertJsonPath('data.confirmed_at', null);

        $this->deleteJson("/api/probation-reviews/{$id}")->assertNoContent();
        $this->assertSame(0, ProbationReview::count());
        $this->assertTrue(AuditLog::where('action', 'probation.delete')->exists());
    }

    public function test_writes_need_matrix_perm_and_hr_role(): void
    {
        $this->actingAs($this->hr());
        $id = $this->review()->json('data.id');

        $this->actingAs($this->userWithPerms(['probation.view'], 'hr'));
        $this->review()->assertForbidden();
        $this->patchJson("/api/probation-reviews/{$id}", ['reviewer' => 'X'])->assertForbidden();
        $this->deleteJson("/api/probation-reviews/{$id}")->assertForbidden();

        // Quản lý (mặc định có probation.create/edit) vẫn không ghi được: RLS probation_rw = is_hr().
        $this->actingAs($this->managerOf($this->boss));
        $this->review()->assertForbidden();
        $this->patchJson("/api/probation-reviews/{$id}", ['reviewer' => 'X'])->assertForbidden();
    }

    public function test_read_scope_self_and_direct_reports(): void
    {
        $this->actingAs($this->hr());
        $this->review();
        $this->review(['employee_id' => $this->other->id]);

        $this->actingAs($this->hr());
        $this->getJson('/api/probation-reviews')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($this->managerOf($this->boss));
        $this->getJson('/api/probation-reviews')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.employee_name', 'Bình Mới');
        $me = $this->userWithPerms(['probation.view'], 'staff');
        $me->update(['employee_id' => $this->other->id]);
        $this->actingAs($me);
        $this->getJson('/api/probation-reviews')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee_name', 'An Khác');
        $this->actingAs($this->staffOf($this->newbie)); // staff mặc định không có probation.view
        $this->getJson('/api/probation-reviews')->assertForbidden();
    }

    public function test_confirm_requires_complete_checklist_then_a_review_then_pass(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr);
        $url = "/api/employees/{$this->newbie->id}/probation/confirm";

        $this->postJson($url)->assertStatus(422)->assertJsonPath('message', 'Checklist onboarding chưa xong');
        OnboardingItem::create(['employee_id' => $this->newbie->id, 'title' => 'Việc', 'done' => false]);
        $this->postJson($url)->assertStatus(422)->assertJsonPath('message', 'Checklist onboarding chưa xong');
        OnboardingItem::query()->update(['done' => true]);

        $this->postJson($url)->assertStatus(422)->assertJsonPath('message', 'Chưa có đánh giá thử việc');
        $this->review(['review_date' => '2026-10-10', 'result' => 'pass']);
        $this->review(['review_date' => '2026-10-20', 'result' => 'extend']); // đánh giá MỚI NHẤT quyết định
        $this->postJson($url)->assertStatus(422)->assertJsonPath('message', 'Đánh giá chưa đạt — chưa chuyển nhóm được');

        $last = $this->review(['review_date' => '2026-10-21', 'result' => 'pass'])->json('data.id');
        $this->postJson($url)->assertOk()->assertJsonPath('employee.status', 'active');

        $r = ProbationReview::find($last);
        $this->assertSame($hr->id, $r->confirmed_by); // L2-6
        $this->assertNotNull($r->confirmed_at);
        $this->assertSame(1, ProbationReview::whereNotNull('confirmed_at')->count());
        $this->assertSame('active', $this->newbie->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'probation.confirm')->exists());

        $this->postJson($url)->assertStatus(422)->assertJsonPath('message', 'Nhân sự này không còn trong thời gian thử việc.');
    }

    public function test_confirm_needs_approve_and_employees_edit_and_hr_role(): void
    {
        $this->completeChecklist($this->newbie);
        ProbationReview::create(['employee_id' => $this->newbie->id, 'review_date' => '2026-10-20', 'result' => 'pass', 'scores' => []]);
        $url = "/api/employees/{$this->newbie->id}/probation/confirm";

        $this->actingAs($this->userWithPerms(['probation.edit', 'employees.edit'], 'hr'))->postJson($url)->assertForbidden();
        $this->actingAs($this->userWithPerms(['probation.approve'], 'hr'))->postJson($url)->assertForbidden();
        $this->actingAs($this->userWithPerms(['probation.approve', 'employees.edit'], 'manager'))->postJson($url)->assertForbidden();
        $this->assertSame('probation', $this->newbie->fresh()->status);
        $this->assertNull(ProbationReview::sole()->confirmed_at); // không còn cảnh "đã xác nhận" nửa vời

        $this->actingAs($this->userWithPerms(['probation.approve', 'employees.edit'], 'hr'))->postJson($url)->assertOk();
        $this->assertSame('active', $this->newbie->fresh()->status);
    }

    public function test_admin_base_role_can_do_everything(): void
    {
        $this->completeChecklist($this->newbie);
        $this->actingAs(User::factory()->admin()->create());
        $this->review(['result' => 'pass'])->assertCreated();
        $this->postJson("/api/employees/{$this->newbie->id}/probation/confirm")->assertOk();
    }
}
