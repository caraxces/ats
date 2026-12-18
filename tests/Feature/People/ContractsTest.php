<?php

namespace Tests\Feature\People;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hợp đồng lao động + selftest D4, D5. */
class ContractsTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    public function test_d4_create_with_defaults_and_order(): void
    {
        $e = Employee::create(['full_name' => 'Nguyễn Văn A']);
        $this->actingAs($this->hr());
        $end = now('Asia/Ho_Chi_Minh')->addDays(20)->toDateString();
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'contract_no' => 'HD-2026-001', 'end_date' => $end, 'base_salary' => 15000000])
            ->assertCreated()
            ->assertJsonPath('data.type', 'thu_viec')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.end_date', $end)
            ->assertJsonPath('data.base_salary', 15000000)
            ->assertJsonPath('data.employee.full_name', 'Nguyễn Văn A');
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'type' => 'khong_xd', 'end_date' => null])->assertCreated();
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'type' => 'xd_12', 'end_date' => '2026-01-31'])->assertCreated();

        // Hết hạn gần nhất trước, "không xác định" cuối.
        $this->assertSame(['xd_12', 'thu_viec', 'khong_xd'], collect($this->getJson('/api/contracts')->assertOk()->json('data'))->pluck('type')->all());
        $this->assertTrue(AuditLog::where('action', 'contracts.create')->exists());
    }

    public function test_d5_invalid_status_type_and_employee_required(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'status' => 'lost'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'type' => 'xd_36'])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->postJson('/api/contracts', ['type' => 'xd_12'])->assertStatus(422)->assertJsonPath('errors.employee_id.0', 'Chọn nhân sự.');
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'base_salary' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('base_salary');
    }

    public function test_update_and_delete(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $this->patchJson("/api/contracts/{$c->id}", ['status' => 'terminated', 'end_date' => ''])
            ->assertOk()->assertJsonPath('data.status', 'terminated')->assertJsonPath('data.end_date', null);
        $this->deleteJson("/api/contracts/{$c->id}")->assertNoContent();
        $this->assertNull(Contract::find($c->id));
        $this->assertNotNull(Contract::withTrashed()->find($c->id));   // chỉ cất vào lưu trữ
        $this->assertTrue(AuditLog::where('action', 'contracts.delete')->where('subject_id', $c->id)->exists());

        // Hồ sơ nhân sự vẫn thấy hợp đồng đã lưu trữ, và khôi phục được.
        $this->getJson("/api/employees/{$e->id}")->assertOk()->assertJsonCount(1, 'contracts')
            ->assertJsonPath('contracts.0.id', $c->id);
        $this->postJson("/api/contracts/{$c->id}/restore")->assertOk()->assertJsonPath('data.deleted_at', null);
        $this->assertNotNull(Contract::find($c->id));
        $this->postJson("/api/contracts/{$c->id}/restore")->assertNotFound();
    }

    public function test_one_employee_keeps_many_contracts(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $this->actingAs($this->hr());
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'start_date' => '2025-01-01', 'end_date' => '2025-03-01'])->assertCreated();
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'start_date' => '2025-03-02', 'end_date' => '2026-03-01'])->assertCreated();
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'start_date' => '2026-03-02'])->assertCreated();
        $this->getJson("/api/contracts?employee_id={$e->id}")->assertOk()->assertJsonCount(3, 'data');
        $this->getJson("/api/employees/{$e->id}")->assertOk()->assertJsonCount(3, 'contracts');
    }

    public function test_patch_with_employee_present_or_empty(): void
    {
        $a = Employee::create(['full_name' => 'A']);
        $b = Employee::create(['full_name' => 'B']);
        $c = Contract::create(['employee_id' => $a->id]);
        $this->actingAs($this->hr());
        $this->patchJson("/api/contracts/{$c->id}", ['employee_id' => $b->id, 'type' => 'xd_24', 'status' => 'draft'])
            ->assertOk()->assertJsonPath('data.employee_id', $b->id)->assertJsonPath('data.type', 'xd_24');
        $this->patchJson("/api/contracts/{$c->id}", ['employee_id' => ''])
            ->assertStatus(422)->assertJsonPath('errors.employee_id.0', 'Chọn nhân sự.');
        $this->patchJson("/api/contracts/{$c->id}", ['type' => ''])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->assertSame($b->id, $c->fresh()->employee_id);
    }

    public function test_staff_sees_only_own_contract_and_cannot_write(): void
    {
        $me = Employee::create(['full_name' => 'Tôi']);
        $other = Employee::create(['full_name' => 'Người khác']);
        $mine = Contract::create(['employee_id' => $me->id]);
        $theirs = Contract::create(['employee_id' => $other->id]);

        // Ma trận mặc định: staff không có contracts.view, nhưng RLS contracts_self_read vẫn cho xem của mình.
        $staff = User::factory()->role('staff')->create(['employee_id' => $me->id]);
        $this->actingAs($staff);
        $this->assertSame([$mine->id], collect($this->getJson('/api/contracts')->assertOk()->json('data'))->pluck('id')->all());
        $this->getJson("/api/contracts/{$mine->id}")->assertOk();
        $this->getJson("/api/contracts/{$theirs->id}")->assertNotFound();
        $this->patchJson("/api/contracts/{$mine->id}", ['base_salary' => 99])->assertForbidden();
        $this->postJson('/api/contracts', ['employee_id' => $me->id])->assertForbidden();

        // Chưa gắn hồ sơ nhân sự: danh sách rỗng (không lỗi).
        $this->actingAs(User::factory()->role('staff')->create());
        $this->getJson('/api/contracts')->assertOk()->assertJsonCount(0, 'data');

        // Quản lý có quyền contracts.* trong ma trận nhưng không phải HR: không thấy, không ghi được.
        $mgr = $this->userWithPerms(['contracts.view', 'contracts.create', 'contracts.edit', 'contracts.delete'], 'manager');
        $this->actingAs($mgr)->getJson('/api/contracts')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/contracts', ['employee_id' => $me->id])->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->deleteJson("/api/contracts/{$theirs->id}")->assertForbidden();
    }

    public function test_hr_needs_matrix_perms(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $hr = $this->userWithPerms(['contracts.view'], 'hr');
        $this->actingAs($hr)->getJson('/api/contracts')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/contracts', ['employee_id' => $e->id])->assertForbidden();
        $this->patchJson("/api/contracts/{$c->id}", ['note' => 'x'])->assertForbidden();
        $this->deleteJson("/api/contracts/{$c->id}")->assertForbidden();

        // HR không có contracts.view: chỉ còn phạm vi "của chính mình".
        $hrNoView = $this->userWithPerms(['contracts.create'], 'hr');
        $this->actingAs($hrNoView)->getJson('/api/contracts')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_detail_fields_round_trip_and_progress_status(): void
    {
        $e = Employee::create(['full_name' => 'A', 'title' => 'Kế toán', 'department' => 'Tài chính']);
        $this->actingAs($this->hr());
        $fields = [
            'doc_date' => '2026-10-01', 'doc_name' => 'Contract 1 (Resign)', 'category' => 'Labor', 'pic' => 'Chị Hoa',
            'doc_seg' => 'HCM', 'received_date' => '2026-10-05', 'contract_title' => 'Accountant', 'contract_dept' => 'Finance',
        ];
        $res = $this->postJson('/api/contracts', ['employee_id' => $e->id, 'contract_no' => 'HD-7', 'status' => 'progress'] + $fields)
            ->assertCreated()->assertJsonPath('data.status', 'progress');
        foreach ($fields as $k => $v) {
            $res->assertJsonPath("data.{$k}", $v);
        }
        $c = Contract::findOrFail($res->json('data.id'));
        $this->assertSame('progress', $c->status);

        $patch = ['doc_date' => '2026-11-02', 'doc_name' => 'Contract 2', 'category' => 'Annex', 'pic' => 'Anh Nam',
            'doc_seg' => 'HN', 'received_date' => '2026-11-03', 'contract_title' => 'Senior Accountant', 'contract_dept' => 'Finance 2'];
        $res = $this->patchJson("/api/contracts/{$c->id}", $patch + ['status' => 'expired'])->assertOk()->assertJsonPath('data.status', 'expired');
        foreach ($patch as $k => $v) {
            $res->assertJsonPath("data.{$k}", $v);
        }
        $this->patchJson("/api/contracts/{$c->id}", ['status' => 'progress', 'received_date' => ''])->assertOk()
            ->assertJsonPath('data.status', 'progress')->assertJsonPath('data.received_date', null);
        $this->assertSame('progress', $c->fresh()->status);

        $this->getJson("/api/contracts/{$c->id}")->assertOk()->assertJsonPath('data.doc_name', 'Contract 2')->assertJsonPath('data.contract_dept', 'Finance 2');
    }

    public function test_detail_field_validation(): void
    {
        $e = Employee::create(['full_name' => 'A']);
        $c = Contract::create(['employee_id' => $e->id]);
        $this->actingAs($this->hr());
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'doc_date' => '01/10/2026'])->assertStatus(422)->assertJsonValidationErrors('doc_date');
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'received_date' => '2026-13-01'])->assertStatus(422)->assertJsonValidationErrors('received_date');
        $this->patchJson("/api/contracts/{$c->id}", ['doc_date' => '2026/10/01'])->assertStatus(422)->assertJsonValidationErrors('doc_date');
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'doc_name' => str_repeat('x', 256)])->assertStatus(422)->assertJsonValidationErrors('doc_name');
        $this->assertSame(1, Contract::count());
        $this->assertNull($c->fresh()->doc_date);
    }

    public function test_same_contract_no_allowed_and_list_includes_employee_title_department(): void
    {
        $e = Employee::create(['full_name' => 'A', 'employee_code' => 'NV1', 'title' => 'Kế toán', 'department' => 'Tài chính']);
        $this->actingAs($this->hr());
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'contract_no' => 'HD-1', 'doc_name' => 'Contract 1'])->assertCreated()
            ->assertJsonPath('data.employee.title', 'Kế toán');
        $this->postJson('/api/contracts', ['employee_id' => $e->id, 'contract_no' => 'HD-1', 'doc_name' => 'SubContract 1'])->assertCreated();
        $this->assertSame(2, Contract::where('contract_no', 'HD-1')->count());

        $rows = collect($this->getJson('/api/contracts')->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing(['Contract 1', 'SubContract 1'], $rows->pluck('doc_name')->all());
        foreach ($rows as $r) {
            $this->assertSame(['NV1', 'Kế toán', 'Tài chính'], [$r['employee']['employee_code'], $r['employee']['title'], $r['employee']['department']]);
        }
    }
}
