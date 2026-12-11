<?php

namespace Tests\Feature\Leave;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;

/**
 * Bối cảnh chung: một quản lý (boss) có hai cấp dưới trực tiếp (staffA, staffB); staffB có cấp dưới
 * (grand) — boss không thấy đơn của grand (chỉ một cấp). Một người ngoài (other).
 */
trait LeaveTestHelpers
{
    protected Employee $boss;

    protected Employee $staffA;

    protected Employee $staffB;

    protected Employee $grand;

    protected Employee $other;

    protected function setUpLeave(): void
    {
        $this->travelTo(now('Asia/Ho_Chi_Minh')->setDate(2026, 10, 21)->setTime(9, 0));
        LeaveType::seedDefaults();
        $this->boss = Employee::create(['full_name' => 'Sếp Lan', 'status' => 'active']);
        $this->staffA = Employee::create(['full_name' => 'An', 'status' => 'active', 'manager_id' => $this->boss->id]);
        $this->staffB = Employee::create(['full_name' => 'Bình', 'status' => 'probation', 'manager_id' => $this->boss->id]);
        $this->grand = Employee::create(['full_name' => 'Cường', 'status' => 'active', 'manager_id' => $this->staffB->id]);
        $this->other = Employee::create(['full_name' => 'Dũng', 'status' => 'active']);
    }

    protected function leave(Employee $e, array $attrs = []): LeaveRequest
    {
        return LeaveRequest::create($attrs + [
            'employee_id' => $e->id, 'type_key' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-04',
            'days' => 3, 'status' => 'pending',
        ]);
    }

    protected function userFor(?Employee $e, string $role = 'staff'): User
    {
        return User::factory()->role($role)->create(['employee_id' => $e?->id]);
    }

    protected function hr(?Employee $e = null): User
    {
        return $this->userFor($e, 'hr');
    }
}
