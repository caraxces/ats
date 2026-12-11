<?php

namespace Tests\Feature\NewHire;

use App\Models\Employee;
use App\Models\OnboardingTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Dữ liệu dùng chung: một quản lý, hai nhân sự thử việc (một là cấp dưới của quản lý), một mẫu checklist. */
abstract class NewHireTestCase extends TestCase
{
    use RefreshDatabase;

    protected Employee $boss;

    protected Employee $newbie;

    protected Employee $other;

    protected OnboardingTemplate $tpl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Ho_Chi_Minh')->setDate(2026, 10, 21)->setTime(9, 0));
        $this->boss = Employee::create(['full_name' => 'Sếp Lan', 'department' => 'MKT', 'status' => 'active']);
        $this->newbie = Employee::create(['full_name' => 'Bình Mới', 'department' => 'MKT', 'status' => 'probation',
            'start_date' => '2026-10-01', 'manager_id' => $this->boss->id]);
        $this->other = Employee::create(['full_name' => 'An Khác', 'department' => 'ACC', 'status' => 'probation', 'start_date' => '2026-09-15']);

        $this->tpl = OnboardingTemplate::create(['name' => 'Onboarding chuẩn']);
        foreach ([['Gửi thư mời', 'HR', -7, 1], ['Tạo email', 'IT', -2, 2], ['Ký hợp đồng', 'HR', 0, 3],
            ['Giao mục tiêu', 'Manager', 2, 4], ['Check-in tuần 2', 'Manager', 14, 5]] as [$t, $o, $d, $s]) {
            $this->tpl->items()->create(['title' => $t, 'owner_role' => $o, 'day_offset' => $d, 'sort_order' => $s]);
        }
    }

    protected function hr(): User
    {
        return User::factory()->role('hr')->create();
    }

    /** User vai trò gốc staff gắn với hồ sơ nhân sự. */
    protected function staffOf(Employee $e): User
    {
        return User::factory()->create(['employee_id' => $e->id]);
    }

    protected function managerOf(Employee $e): User
    {
        return User::factory()->role('manager')->create(['employee_id' => $e->id]);
    }
}
