<?php

namespace Tests\Feature\Leave;

use App\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Danh mục loại nghỉ (HR quản lý) và Excel "Đơn nghỉ phép" (chỉ xuất, theo phạm vi người xem). */
class LeaveTypesAndExcelTest extends TestCase
{
    use LeaveTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeave();
    }

    public function test_hr_manages_leave_types(): void
    {
        $this->actingAs($this->hr());
        $this->postJson('/api/leave-types', ['key' => ' Study ', 'label' => 'Nghỉ đi học', 'default_days' => 5])
            ->assertCreated()->assertJsonPath('data.key', 'study')->assertJsonPath('data.paid', true)
            ->assertJsonPath('data.sort_order', 12); // 7 loại gốc + 4 loại của Google Form (LeaveType::FORM_TYPES)
        $this->postJson('/api/leave-types', ['key' => 'annual', 'label' => 'Trùng'])->assertUnprocessable()->assertJsonValidationErrors('key');
        $this->postJson('/api/leave-types', ['key' => 'Nghỉ lễ', 'label' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('key');

        $this->patchJson('/api/leave-types/study', ['label' => 'Nghỉ học', 'paid' => false])->assertOk()
            ->assertJsonPath('data.label', 'Nghỉ học')->assertJsonPath('data.paid', false);
        $this->patchJson('/api/leave-types/study', ['key' => 'x'])->assertUnprocessable();

        $this->deleteJson('/api/leave-types/study')->assertNoContent();
        $this->assertNull(LeaveType::find('study'));
    }

    public function test_leave_type_in_use_cannot_be_deleted(): void
    {
        $this->leave($this->staffA, ['type_key' => 'wfh']);
        $this->actingAs($this->hr())->deleteJson('/api/leave-types/wfh')->assertStatus(409);
        $this->assertNotNull(LeaveType::find('wfh'));
    }

    public function test_non_hr_cannot_manage_leave_types_even_with_permission(): void
    {
        $u = $this->userWithPerms(['leave.view', 'leave.create', 'leave.edit', 'leave.delete'], 'manager');
        $this->actingAs($u)->postJson('/api/leave-types', ['key' => 'x', 'label' => 'X'])->assertForbidden();
        $this->patchJson('/api/leave-types/annual', ['label' => 'X'])->assertForbidden();
        $this->deleteJson('/api/leave-types/wfh')->assertForbidden();
        $this->getJson('/api/leave-types')->assertOk();
    }

    public function test_excel_export_uses_legacy_columns_and_viewer_scope(): void
    {
        $this->leave($this->staffA, ['status' => 'approved', 'approver_name' => 'hr@helidirect.com', 'reason' => 'Về quê']);
        $this->leave($this->staffB, ['start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'days' => 0.5]);
        $this->leave($this->other);

        $r = $this->actingAs($this->userFor($this->boss, 'manager'))->getJson('/api/excel/leave/export')->assertOk();
        $this->assertSame(['Nhân sự', 'Loại nghỉ', 'Từ ngày', 'Đến ngày', 'Số ngày', 'Trạng thái', 'Lý do', 'Người duyệt'], $r->json('headers'));
        $this->assertStringStartsWith('don-nghi-phep-', $r->json('filename'));
        $this->assertSame('Đơn nghỉ phép', $r->json('sheet'));
        $this->assertEquals([
            ['Bình', 'annual', '2026-12-01', '2026-12-01', 0.5, 'Chờ duyệt', '', ''],
            ['An', 'annual', '2026-11-02', '2026-11-04', 3, 'Đã duyệt', 'Về quê', 'hr@helidirect.com'],
        ], $r->json('rows'));

        $this->assertCount(3, $this->actingAs($this->hr())->getJson('/api/excel/leave/export')->json('rows'));
    }

    public function test_excel_leave_is_export_only(): void
    {
        $this->actingAs($this->hr())->postJson('/api/excel/leave/import', ['headers' => ['Nhân sự'], 'rows' => []])
            ->assertStatus(422);
        $this->getJson('/api/excel/leave/template')->assertOk()->assertJsonPath('importable', false);
        $this->actingAs($this->userWithPerms(['jobs.view'], 'staff'))->getJson('/api/excel/leave/export')->assertForbidden();
    }
}
