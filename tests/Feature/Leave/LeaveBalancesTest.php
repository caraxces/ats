<?php

namespace Tests\Feature\Leave;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hạn mức phép (selftest I7) + tóm tắt "Phép năm còn lại / Đã dùng / Đơn của tôi chờ duyệt". */
class LeaveBalancesTest extends TestCase
{
    use LeaveTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeave();
    }

    public function test_i7_balance_saves_and_left_is_total_minus_approved(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr)->putJson('/api/leave-balances', [
            'year' => 2026, 'rows' => [['employee_id' => $this->staffA->id, 'days_total' => 14]],
        ])->assertOk()->assertJsonPath('message', 'Đã lưu hạn mức phép');
        $this->assertEquals(14, LeaveBalance::where(['employee_id' => $this->staffA->id, 'year' => 2026, 'type_key' => 'annual'])->value('days_total'));

        // Lưu lại không nhân đôi dòng (khoá ghép employee_id + year + type_key).
        $this->putJson('/api/leave-balances', ['year' => 2026, 'rows' => [['employee_id' => $this->staffA->id, 'days_total' => 15.5]]])->assertOk();
        $this->assertSame(1, LeaveBalance::where('employee_id', $this->staffA->id)->count());

        $this->leave($this->staffA, ['status' => 'approved']);                                       // 3 ngày, tính
        $this->leave($this->staffA, ['status' => 'pending', 'days' => 1]);                          // chờ: không tính
        $this->leave($this->staffA, ['status' => 'approved', 'type_key' => 'sick', 'days' => 2]);   // loại khác
        $this->leave($this->staffA, ['status' => 'approved', 'start_date' => '2025-12-31', 'end_date' => '2026-01-02', 'days' => 2]); // năm trước

        $r = $this->actingAs($this->userFor($this->staffA))->getJson('/api/leave-requests')->assertOk();
        $this->assertEquals(['year' => 2026, 'type_key' => 'annual', 'total' => 15.5, 'used' => 3, 'left' => 12.5, 'my_pending' => 1], $r->json('summary'));

        $row = collect($this->actingAs($hr)->getJson('/api/leave-balances?year=2026')->assertOk()->json('data'))
            ->firstWhere('employee_id', $this->staffA->id);
        $this->assertEquals([15.5, 15.5, 3, 12.5], [$row['days_total'], $row['total'], $row['used'], $row['left']]);
        $this->assertTrue(AuditLog::where('action', 'leave.balances')->exists());
    }

    public function test_summary_falls_back_to_type_default_days(): void
    {
        $r = $this->actingAs($this->userFor($this->staffB))->getJson('/api/leave-requests')->assertOk();
        $this->assertEquals(12, $r->json('summary.total'));
        $this->assertEquals(12, $r->json('summary.left'));
    }

    public function test_balance_list_shows_working_employees_with_default(): void
    {
        $left = Employee::create(['full_name' => 'Đã nghỉ', 'status' => 'left']);
        $r = $this->actingAs($this->hr())->getJson('/api/leave-balances')->assertOk();
        $r->assertJsonPath('year', 2026)->assertJsonPath('type_key', 'annual')->assertJsonPath('default_days', 12);
        $ids = array_column($r->json('data'), 'employee_id');
        $this->assertNotContains($left->id, $ids);
        $this->assertCount(5, $ids);
        $this->assertNull($r->json('data.0.days_total'));
        $this->assertEquals(12, $r->json('data.0.total'));

        // Người đã nghỉ nhưng có hạn mức trong kỳ vẫn hiện (để không mất số liệu).
        LeaveBalance::create(['employee_id' => $left->id, 'year' => 2026, 'type_key' => 'annual', 'days_total' => 6]);
        $this->assertContains($left->id, array_column($this->getJson('/api/leave-balances')->json('data'), 'employee_id'));
    }

    public function test_other_year_and_type(): void
    {
        $hr = $this->hr();
        $this->actingAs($hr)->putJson('/api/leave-balances', [
            'year' => 2027, 'type_key' => 'sick', 'rows' => [['employee_id' => $this->other->id, 'days_total' => 20]],
        ])->assertOk()->assertJsonPath('type_label', 'Nghỉ ốm (có BHXH)');
        $this->assertTrue(LeaveBalance::where(['employee_id' => $this->other->id, 'year' => 2027, 'type_key' => 'sick'])->exists());

        $this->putJson('/api/leave-balances', ['type_key' => 'xyz', 'rows' => [['employee_id' => $this->other->id, 'days_total' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('type_key');
        $this->putJson('/api/leave-balances', ['rows' => [['employee_id' => $this->other->id, 'days_total' => -1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.0.days_total');
    }

    public function test_balances_are_hr_only_and_saving_needs_edit(): void
    {
        $body = ['rows' => [['employee_id' => $this->staffA->id, 'days_total' => 30]]];
        $mgr = $this->userFor($this->boss, 'manager');
        $this->actingAs($mgr)->getJson('/api/leave-balances')->assertForbidden();
        $this->actingAs($mgr)->putJson('/api/leave-balances', $body)->assertForbidden();

        $hrNoEdit = $this->userWithPerms(['leave.view'], 'hr');
        $this->actingAs($hrNoEdit)->getJson('/api/leave-balances')->assertOk();
        $this->actingAs($hrNoEdit)->putJson('/api/leave-balances', $body)->assertForbidden();
        $this->assertSame(0, LeaveBalance::count());
    }
}
