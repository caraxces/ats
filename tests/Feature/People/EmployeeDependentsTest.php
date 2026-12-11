<?php

namespace Tests\Feature\People;

use App\Models\Employee;
use App\Models\EmployeeDependent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Người phụ thuộc thuế TNCN + người trả thuế — trong "Hồ sơ & giấy tờ", chỉ HR. */
class EmployeeDependentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_crud_recounts_active_dependents(): void
    {
        Carbon::setTestNow('2026-12-11');
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs(User::factory()->role('hr')->create());

        $this->postJson("/api/employees/{$e->id}/dependents", [
            'full_name' => 'Con A', 'relationship' => 'Con', 'dob' => '2020-05-01', 'from_month' => '2026-01',
        ])->assertCreated()->assertJsonPath('dependents_count', 1)->assertJsonCount(1, 'dependents');

        // Đã hết giảm trừ từ tháng trước: vẫn trong danh sách nhưng không tính vào số người phụ thuộc.
        $res = $this->postJson("/api/employees/{$e->id}/dependents", [
            'full_name' => 'Mẹ A', 'relationship' => 'Mẹ', 'from_month' => '2025-01', 'to_month' => '2026-11',
        ])->assertCreated()->assertJsonPath('dependents_count', 1)->assertJsonCount(2, 'dependents');
        $this->assertSame(1, $e->fresh()->privateRecord->dependents);

        $mom = EmployeeDependent::where('full_name', 'Mẹ A')->first();
        $this->patchJson("/api/employee-dependents/{$mom->id}", ['to_month' => null])
            ->assertOk()->assertJsonPath('dependents_count', 2);
        $this->deleteJson("/api/employee-dependents/{$mom->id}")->assertOk()->assertJsonPath('dependents_count', 1);
        $this->assertSame(1, $e->fresh()->privateRecord->dependents);
    }

    public function test_validation(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs(User::factory()->role('hr')->create());
        $this->postJson("/api/employees/{$e->id}/dependents", [
            'full_name' => '', 'relationship' => 'Hàng xóm', 'from_month' => '2026-05', 'to_month' => '2026-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['full_name', 'relationship', 'to_month']);
    }

    public function test_non_hr_is_blocked(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs(User::factory()->role('manager')->create());
        $this->getJson("/api/employees/{$e->id}/dependents")->assertForbidden();
        $this->postJson("/api/employees/{$e->id}/dependents", ['full_name' => 'X', 'relationship' => 'Con'])->assertForbidden();
    }

    public function test_pit_payer_saved_in_private_record(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs(User::factory()->role('hr')->create());
        $this->putJson("/api/employees/{$e->id}/private", ['pit_payer' => 'company'])
            ->assertOk()->assertJsonPath('data.pit_payer', 'company');
        $this->putJson("/api/employees/{$e->id}/private", ['pit_payer' => 'sếp'])
            ->assertStatus(422)->assertJsonValidationErrors(['pit_payer']);
    }
}
