<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quy tắc Nghỉ phép, chuyển từ RLS + trigger tg_leave_guard của Supabase và viewLeave/leaveForm/decideLeave
 * của app cũ (index.html:1843-1980).
 *
 * - Đọc (leave_hr, leave_scope_read): HR (vai trò gốc admin/hr) thấy hết; người khác thấy đơn của mình
 *   (users.employee_id) và của cấp dưới trực tiếp (employees.manager_id = hồ sơ của mình, một cấp).
 * - Sửa qua form: HR sửa mọi đơn; người khác chỉ sửa đơn của mình khi còn chờ duyệt, và sửa xong là chờ duyệt lại.
 * - Duyệt / từ chối: HR mọi đơn; người khác chỉ đơn của cấp dưới trực tiếp (leave_mgr_update); không ai
 *   (ngoài HR) tự duyệt đơn của chính mình.
 * - Đơn từ Google Form (2026-10-22): người có email nằm trong "Email cấp quản lý duyệt" của đơn (users.email hoặc email
 *   hồ sơ nhân sự đã gắn với tài khoản) cũng thấy và duyệt được đơn đó, dù manager_id chưa đặt. Vẫn không tự duyệt
 *   đơn của mình (so cả hồ sơ lẫn email người gửi).
 */
final class LeaveRules
{
    public const NO_EMPLOYEE = 'Chưa gắn hồ sơ nhân sự cho tài khoản này';

    /** Số ngày làm việc từ a tới b (tính cả hai đầu), bỏ thứ 7 và chủ nhật — workDays() của app cũ. */
    public static function workDays(string $a, string $b): int
    {
        $x = CarbonImmutable::parse(substr($a, 0, 10));
        $y = CarbonImmutable::parse(substr($b, 0, 10));
        $n = 0;
        for ($d = $x; $d->lte($y); $d = $d->addDay()) {
            if (! $d->isWeekend()) {
                $n++;
            }
        }

        return $n;
    }

    /** Lọc truy vấn đơn nghỉ theo phạm vi người xem. */
    public static function scope(Builder $q, User $u): Builder
    {
        if ($u->isHr()) {
            return $q;
        }
        $emails = self::myEmails($u);
        if (! $u->employee_id && ! $emails) {
            return $q->whereRaw('1 = 0');
        }

        return $q->where(function ($w) use ($u, $emails) {
            if ($u->employee_id) {
                $w->where('employee_id', $u->employee_id)->orWhereIn('employee_id', self::reportIds($u));
            }
            foreach ($emails as $e) {
                $w->orWhereRaw("approver_emails LIKE ? ESCAPE '!'", ['%"'.strtr($e, ['!' => '!!', '%' => '!%', '_' => '!_']).'"%']);
            }
        });
    }

    /** @var array<string, list<string>> */
    private static array $emailCache = [];

    /** Email của người dùng (chữ thường): tài khoản + hồ sơ nhân sự đã gắn. */
    public static function myEmails(User $u): array
    {
        $k = $u->id.'|'.$u->email.'|'.$u->employee_id;
        if (! isset(self::$emailCache[$k])) {
            $list = [strtolower(trim((string) $u->email))];
            if ($u->employee_id) {
                $list[] = strtolower(trim((string) Employee::whereKey($u->employee_id)->value('email')));
            }
            self::$emailCache = [$k => array_values(array_unique(array_filter($list)))]; // chỉ giữ người gần nhất
        }

        return self::$emailCache[$k];
    }

    /** Người dùng có tên trong danh sách email quản lý duyệt của đơn (đơn từ Form). */
    public static function isListedApprover(User $u, LeaveRequest $l): bool
    {
        $list = array_map(fn ($e) => strtolower((string) $e), (array) ($l->approver_emails ?? []));

        return $list && array_intersect($list, self::myEmails($u));
    }

    /** Đơn của chính người dùng: cùng hồ sơ, hoặc người gửi Form dùng email của họ. */
    public static function isOwn(User $u, LeaveRequest $l): bool
    {
        if ($u->employee_id && $l->employee_id === $u->employee_id) {
            return true;
        }

        return $l->submitter_email && in_array(strtolower($l->submitter_email), self::myEmails($u), true);
    }

    /** Hồ sơ cấp dưới trực tiếp của user (một cấp). */
    public static function reportIds(User $u): array
    {
        return $u->employee_id ? Employee::where('manager_id', $u->employee_id)->pluck('id')->all() : [];
    }

    public static function canSee(User $u, LeaveRequest $l): bool
    {
        return $u->isHr() || ($u->employee_id && ($l->employee_id === $u->employee_id
            || Employee::whereKey($l->employee_id)->where('manager_id', $u->employee_id)->exists()))
            || self::isListedApprover($u, $l);
    }

    /** Có được mở form sửa đơn này không (chưa xét quyền leave.edit). */
    public static function canEdit(User $u, LeaveRequest $l): bool
    {
        return $u->isHr() || ($u->employee_id && $l->employee_id === $u->employee_id && $l->status === 'pending');
    }

    /** Có được duyệt/từ chối đơn này không (chưa xét quyền leave.approve). */
    public static function canDecide(User $u, LeaveRequest $l, ?array $reportIds = null): bool
    {
        if ($u->isHr()) {
            return true;
        }
        if (self::isOwn($u, $l)) {
            return false;
        }
        if (self::isListedApprover($u, $l)) {
            return true;
        }
        if (! $u->employee_id) {
            return false;
        }

        return in_array($l->employee_id, $reportIds ?? self::reportIds($u), true);
    }

    /**
     * Hạn mức của một nhân sự trong năm: total = leave_balances, không có thì số ngày mặc định của loại;
     * used = tổng số ngày các đơn ĐÃ DUYỆT cùng loại có ngày bắt đầu trong năm (đơn vắt qua năm mới tính
     * trọn vào năm bắt đầu — như app cũ). Đơn từ Form vừa hưởng lương vừa không lương: chỉ tính phần hưởng lương
     * (paid_days); đơn tạo trong app không có paid_days → tính days.
     */
    public const USED_SQL = 'coalesce(hr_paid_days, paid_days, days)'; // HR chốt (sổ Data AL) > Form > tổng số ngày

    public static function balance(string $employeeId, int $year, string $typeKey = 'annual'): array
    {
        $b = LeaveBalance::where(['employee_id' => $employeeId, 'year' => $year, 'type_key' => $typeKey])->first();
        $total = $b ? (float) $b->days_total : (float) (LeaveType::find($typeKey)?->default_days ?? 0);
        $used = (float) LeaveRequest::where(['employee_id' => $employeeId, 'type_key' => $typeKey, 'status' => 'approved'])
            ->whereYear('start_date', $year)->sum(DB::raw(self::USED_SQL));

        return ['year' => $year, 'type_key' => $typeKey, 'total' => $total, 'used' => $used, 'left' => $total - $used];
    }
}
