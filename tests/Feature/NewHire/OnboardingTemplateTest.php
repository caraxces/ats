<?php

namespace Tests\Feature\NewHire;

use App\Models\AuditLog;
use App\Models\OnboardingItem;
use App\Models\OnboardingTemplate;
use App\Models\OnboardingTemplateItem;

/** Mẫu checklist: đọc — mọi người (ob_templates_read); ghi — HR + quyền onboarding (ob_templates_rw + trigger). */
class OnboardingTemplateTest extends NewHireTestCase
{
    public function test_everyone_can_read_templates_with_items_in_order(): void
    {
        $this->actingAs($this->staffOf($this->newbie));
        $r = $this->getJson('/api/onboarding-templates')->assertOk();
        $this->assertSame('Onboarding chuẩn', $r->json('data.0.name'));
        $this->assertSame([-7, -2, 0, 2, 14], array_column($r->json('data.0.items'), 'day_offset'));
        $this->assertGreaterThanOrEqual(5, count($r->json('data.0.items'))); // D6
    }

    public function test_hr_creates_updates_and_deletes_template(): void
    {
        $this->actingAs($this->hr());
        $r = $this->postJson('/api/onboarding-templates', ['name' => 'Kho vận', 'department' => 'OPS', 'items' => [
            ['title' => 'Phát đồ bảo hộ', 'owner_role' => 'Kho', 'day_offset' => 0],
            ['title' => '', 'owner_role' => '', 'day_offset' => null], // dòng trống: bỏ qua
            ['title' => 'An toàn lao động', 'owner_role' => 'HR', 'day_offset' => 1],
        ]])->assertCreated();
        $id = $r->json('data.id');
        $this->assertSame([1, 2], array_column($r->json('data.items'), 'sort_order'));

        $r = $this->patchJson("/api/onboarding-templates/{$id}", ['name' => 'Kho vận HCM', 'items' => [
            ['title' => 'An toàn lao động', 'owner_role' => 'HR', 'day_offset' => -1],
        ]])->assertOk();
        $this->assertSame('Kho vận HCM', $r->json('data.name'));
        $this->assertSame('OPS', $r->json('data.department'));
        $this->assertSame(['An toàn lao động'], array_column($r->json('data.items'), 'title'));

        $this->patchJson("/api/onboarding-templates/{$id}", ['department' => null])->assertOk()->assertJsonCount(1, 'data.items');

        $this->deleteJson("/api/onboarding-templates/{$id}")->assertNoContent();
        $this->assertNull(OnboardingTemplate::find($id));
        $this->assertSame(5, OnboardingTemplateItem::count()); // chỉ còn việc của mẫu chuẩn (cascade)
        $this->assertTrue(AuditLog::where('action', 'onboarding_templates.delete')->exists());
    }

    public function test_editing_template_does_not_touch_applied_checklists(): void
    {
        $this->actingAs($this->hr());
        $this->postJson("/api/employees/{$this->newbie->id}/onboarding/apply", ['template_id' => $this->tpl->id])->assertCreated();
        $this->patchJson("/api/onboarding-templates/{$this->tpl->id}", ['items' => [['title' => 'Mới', 'day_offset' => 0]]])->assertOk();
        $this->deleteJson("/api/onboarding-templates/{$this->tpl->id}")->assertNoContent();
        $this->assertSame(5, OnboardingItem::where('employee_id', $this->newbie->id)->count());
    }

    public function test_validation_messages(): void
    {
        $this->actingAs($this->hr());
        $this->postJson('/api/onboarding-templates', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/onboarding-templates', ['name' => 'X', 'items' => [['owner_role' => 'HR', 'day_offset' => 'abc']]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.title', 'items.0.day_offset']);
    }

    public function test_writes_need_perm_and_hr_role(): void
    {
        $this->actingAs($this->userWithPerms(['onboarding.view'], 'hr'));
        $this->postJson('/api/onboarding-templates', ['name' => 'X'])->assertForbidden();
        $this->patchJson("/api/onboarding-templates/{$this->tpl->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/onboarding-templates/{$this->tpl->id}")->assertForbidden();

        $this->actingAs($this->userWithPerms(['onboarding.create', 'onboarding.edit', 'onboarding.delete'], 'manager'));
        $this->postJson('/api/onboarding-templates', ['name' => 'X'])->assertForbidden()
            ->assertJsonPath('message', 'Chỉ HR/Quản trị được sửa mẫu checklist onboarding.');
        $this->patchJson("/api/onboarding-templates/{$this->tpl->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/onboarding-templates/{$this->tpl->id}")->assertForbidden();
        $this->assertSame('Onboarding chuẩn', $this->tpl->fresh()->name);
    }
}
