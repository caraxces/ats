<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Phạm vi dữ liệu nhân sự, chuyển từ RLS của Supabase:
 *  - employees_read: has_perm('employees','view') → middleware perm:employees,view
 *  - employees_rw / emp_private_hr / emp_docs_hr / contracts_rw: is_hr() (vai trò gốc admin|hr) — cộng với
 *    trigger tg_enforce_perm (create|edit|delete theo ma trận) → middleware perm + requireHr()
 *  - contracts_self_read: employee_id = my_employee_id() → Contract::visibleTo()
 *  - ob_items_self_read / probation_scope_read: chính mình hoặc cấp dưới trực tiếp → canSeeProgress()
 */
final class EmployeeAccess
{
    public static function requireHr(User $u, string $message = 'Chỉ HR/Quản trị được thêm, sửa, xoá hồ sơ nhân sự.'): void
    {
        if (! $u->isHr()) {
            throw new HttpResponseException(response()->json(['message' => $message, 'code' => 'forbidden'], 403));
        }
    }

    /** Onboarding & đánh giá thử việc của một nhân sự: HR, chính người đó, hoặc quản lý trực tiếp. */
    public static function canSeeProgress(User $u, Employee $e): bool
    {
        return $u->isHr() || ($u->employee_id !== null
            && ($u->employee_id === $e->id || $u->employee_id === $e->manager_id));
    }
}
