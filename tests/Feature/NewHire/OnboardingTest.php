<?php

namespace Tests\Feature\NewHire;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\OnboardingItem;
use App\Models\OnboardingTemplate;
use App\Models\ProbationReview;
use Illuminate\Testing\TestResponse;

/** Checklist onboarding (selftest D6-D8, D11) + quyền/phạm vi chuyển từ RLS ob_items_* của app cũ. */
class OnboardingTest extends NewHireTestCase
{
    private function apply(array $extra = []): TestResponse
    {
        return $this->postJson("/api/employees/{$this->newbie->id}/onboarding/apply", ['template_id' => $this->tpl->id] + $extra);
    }

    public function test_apply_template_computes_due_dates_from_start_date(): void
    {
        $this->actingAs($this->hr());
        $r = $this->apply()->assertCreated()->assertJsonPath('message', 'Đã tạo 5 việc');

        // D7: hạn = ngày vào làm (2026-10-01) + day_offset
        $this->assertSame(['2026-09-24', '2026-09-29', '2026-10-01', '2026-10-03', '2026-10-15'], array_column($r->json('data'), 'due_date'));
        $this->assertSame(['Gửi thư mời', 'HR', 1, false], [$r->json('data.0.title'), $r->json('data.0.owner_role'),
            $r->json('data.0.sort_order'), $r->json('data.0.done')]);
        $this->assertTrue(AuditLog::where('action', 'onboarding.apply')->exists());
    }

    public function test_apply_uses_given_base_date_or_today_when_no_start_date(): void
    {
        $this->actingAs($this->hr());
        $this->apply(['start_date' => '2026-11-02'])->assertCreated()->assertJsonPath('data.2.due_date', '2026-11-02');

        $noStart = Employee::create(['full_name' => 'Chưa có ngày', 'status' => 'probation']);
        $r = $this->postJson("/api/employees/{$noStart->id}/onboarding/apply", ['template_id' => $this->tpl->id])->assertCreated();
        $this->assertSame('2026-10-21', $r->json('data.2.due_date')); // day_offset 0 = hôm nay (giờ VN)
    }

    public function test_apply_rejects_empty_template_and_existing_checklist(): void
    {
        $this->actingAs($this->hr());
        $empty = OnboardingTemplate::create(['name' => 'Rỗng']);
        $this->postJson("/api/employees/{$this->newbie->id}/onboarding/apply", ['template_id' => $empty->id])
            ->assertStatus(422)->assertJsonPath('message', 'Mẫu này chưa có việc nào');

        $this->apply()->assertCreated();
        $this->apply()->assertStatus(422); // bấm hai lần không sinh checklist trùng
        $this->assertSame(5, OnboardingItem::where('employee_id', $this->newbie->id)->count());

        $this->postJson("/api/employees/{$this->newbie->id}/onboarding/apply", [])->assertStatus(422)->assertJsonValidationErrors('template_id');
    }

    public function test_tick_sets_done_at_and_untick_clears_it(): void
    {
        $this->actingAs($this->hr());
        $id = $this->apply()->json('data.0.id');

        $r = $this->patchJson("/api/onboarding-items/{$id}", ['done' => true])->assertOk();
        $this->assertTrue($r->json('data.done'));
        $this->assertNotNull($r->json('data.done_at')); // D8

        $this->patchJson("/api/onboarding-items/{$id}", ['done' => false])->assertOk()
            ->assertJsonPath('data.done', false)->assertJsonPath('data.done_at', null);
    }

    public function test_add_edit_delete_single_item_and_clear_checklist(): void
    {
        $this->actingAs($this->hr());
        $this->apply();
        $r = $this->postJson("/api/employees/{$this->newbie->id}/onboarding", ['title' => 'Cấp thẻ gửi xe', 'owner_role' => 'Admin', 'due_date' => '2026-10-05'])
            ->assertCreated()->assertJsonPath('data.sort_order', 6);
        $this->postJson("/api/employees/{$this->newbie->id}/onboarding", ['title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');

        $id = $r->json('data.id');
        $this->patchJson("/api/onboarding-items/{$id}", ['title' => 'Cấp thẻ xe máy', 'sort_order' => null])->assertOk()
            ->assertJsonPath('data.title', 'Cấp thẻ xe máy')->assertJsonPath('data.sort_order', 6);
        $this->deleteJson("/api/onboarding-items/{$id}")->assertNoContent();
        $this->assertSame(5, OnboardingItem::where('employee_id', $this->newbie->id)->count());

        $this->deleteJson("/api/employees/{$this->newbie->id}/onboarding")->assertNoContent();
        $this->assertSame(0, OnboardingItem::where('employee_id', $this->newbie->id)->count());
        $this->assertTrue(AuditLog::where('action', 'onboarding.clear')->exists());
    }

    public function test_matrix_permissions_guard_each_action(): void
    {
        $this->actingAs($this->hr());
        $id = $this->apply()->json('data.0.id');

        // Vai trò gốc HR nhưng thiếu từng quyền → 403 đúng chỗ.
        $this->actingAs($this->userWithPerms(['onboarding.view'], 'hr'));
        $this->apply()->assertForbidden();
        $this->patchJson("/api/onboarding-items/{$id}", ['done' => true])->assertForbidden();
        $this->deleteJson("/api/employees/{$this->newbie->id}/onboarding")->assertForbidden();
        $this->deleteJson("/api/onboarding-items/{$id}")->assertForbidden();
        $this->getJson("/api/employees/{$this->newbie->id}/onboarding")->assertOk();

        $this->actingAs($this->userWithPerms(['onboarding.edit'], 'hr'));
        $this->patchJson("/api/onboarding-items/{$id}", ['done' => true])->assertOk();
        $this->getJson("/api/employees/{$this->newbie->id}/onboarding")->assertForbidden(); // thiếu onboarding.view
    }

    public function test_writes_other_than_own_tick_are_hr_only(): void
    {
        $this->actingAs($this->hr());
        $mine = $this->apply()->json('data.0.id');
        $theirs = $this->postJson("/api/employees/{$this->other->id}/onboarding/apply", ['template_id' => $this->tpl->id])->json('data.0.id');

        // Quản lý có đủ quyền ma trận nhưng không phải HR: không tạo/xoá được (RLS ob_items_rw = is_hr()).
        $mgr = $this->userWithPerms(['onboarding.view', 'onboarding.create', 'onboarding.edit', 'onboarding.delete']);
        $mgr->update(['employee_id' => $this->boss->id]);
        $this->actingAs($mgr);
        $this->apply()->assertForbidden();
        $this->deleteJson("/api/employees/{$this->newbie->id}/onboarding")->assertForbidden();
        $this->patchJson("/api/onboarding-items/{$mine}", ['done' => true])->assertForbidden(); // việc của cấp dưới: chỉ đọc

        // Nhân viên tự tick việc của mình được, nhưng không sửa nội dung, không tick việc của người khác.
        $me = $this->userWithPerms(['onboarding.view', 'onboarding.edit'], 'staff');
        $me->update(['employee_id' => $this->newbie->id]);
        $this->actingAs($me);
        $this->patchJson("/api/onboarding-items/{$mine}", ['done' => true])->assertOk()->assertJsonPath('data.done', true);
        $this->patchJson("/api/onboarding-items/{$mine}", ['title' => 'Đổi tên'])->assertForbidden();
        $this->patchJson("/api/onboarding-items/{$theirs}", ['done' => true])->assertForbidden();
    }

    public function test_read_scope_is_self_and_direct_reports(): void
    {
        $this->actingAs($this->hr());
        $this->apply();

        $this->actingAs($this->managerOf($this->boss));
        $this->getJson("/api/employees/{$this->newbie->id}/onboarding")->assertOk()->assertJsonCount(5, 'data');
        $this->getJson("/api/employees/{$this->other->id}/onboarding")->assertForbidden();

        $this->actingAs($this->staffOf($this->newbie));
        $this->getJson("/api/employees/{$this->newbie->id}/onboarding")->assertOk()->assertJsonCount(5, 'data');
        $this->actingAs($this->staffOf($this->other));
        $this->getJson("/api/employees/{$this->newbie->id}/onboarding")->assertForbidden();
    }

    public function test_deleting_employee_cascades_checklist_and_reviews(): void
    {
        $this->actingAs($this->hr());
        $this->apply();
        $this->postJson('/api/probation-reviews', ['employee_id' => $this->newbie->id, 'scores' => ['chuyen_mon' => 4]])->assertCreated();

        $this->newbie->delete(); // D11
        $this->assertSame(0, OnboardingItem::count());
        $this->assertSame(0, ProbationReview::count());
        $this->assertNotNull($this->boss->fresh()); // D12: quản lý không bị xoá lây
    }
}
