<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Phạm vi dữ liệu của "Nhân sự mới", chuyển từ RLS của app cũ:
 *  - onboarding_items, probation_reviews: HR/Quản trị đọc tất cả; người khác chỉ đọc của chính mình
 *    và của cấp dưới trực tiếp (ob_items_self_read, probation_scope_read — một cấp, theo employees.manager_id).
 *  - Ghi: chỉ HR (ob_items_rw, probation_rw, ob_templates_rw dùng is_hr()), riêng tick việc onboarding
 *    của chính mình thì nhân viên được làm (ob_items_self_update). Trên đó là quyền ma trận (trigger perm_*).
 */
final class NewHireScope
{
    /** Lọc một truy vấn theo cột employee_id (hoặc id nếu $column = 'id' trên bảng employees). */
    public static function apply(User $u, $query, string $column = 'employee_id')
    {
        if ($u->isHr()) {
            return $query;
        }
        if (! $u->employee_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($column, self::teamIds($u));
    }

    /** Một nhân sự có nằm trong phạm vi đọc của user không. */
    public static function covers(User $u, string $employeeId): bool
    {
        return $u->isHr() || ($u->employee_id && in_array($employeeId, self::teamIds($u), true));
    }

    /** Chính mình + cấp dưới trực tiếp. */
    public static function teamIds(User $u): array
    {
        if (! $u->employee_id) {
            return [];
        }

        return DB::table('employees')->where('manager_id', $u->employee_id)->pluck('id')
            ->prepend($u->employee_id)->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** Xác nhận hoàn tất thử việc: probation.approve + sửa hồ sơ nhân sự, và là HR (RLS ghi của cả hai bảng). */
    public static function canConfirm(User $u): bool
    {
        return $u->isHr() && $u->hasPerm('probation', 'approve') && $u->hasPerm('employees', 'edit');
    }
}
