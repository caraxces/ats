<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\RolePerm;
use App\Support\Access;
use Illuminate\Database\Seeder;

/**
 * 4 vai trò hệ thống + ma trận quyền mặc định, đúng như Supabase (đối chiếu ngày 2026-10-21).
 * Chạy lại được (không ghi đè quyền đã chỉnh). Lệnh chuyển dữ liệu chép ma trận thật đè lên.
 */
class RoleSeeder extends Seeder
{
    /** Quyền mặc định theo vai trò gốc; '*' = mọi hành động. */
    private const DEFAULTS = [
        'hr' => [
            'candidates' => '*', 'jobs' => '*', 'offers' => '*', 'employees' => '*', 'contracts' => '*',
            'leave' => '*', 'onboarding' => '*', 'probation' => '*', 'mail' => '*', 'reports' => '*',
            'backups' => '*', 'settings' => '*', 'posts' => '*',
        ],
        'manager' => [
            'candidates' => ['view', 'create', 'edit', 'comment'], 'jobs' => ['view', 'create', 'edit', 'comment'],
            'offers' => ['view', 'create', 'edit', 'comment'], 'employees' => ['view', 'create', 'edit', 'comment'],
            'leave' => ['view', 'create', 'edit', 'approve', 'comment'], 'onboarding' => ['view', 'create', 'edit', 'comment'],
            'probation' => ['view', 'create', 'edit', 'comment'], 'mail' => ['view', 'create', 'edit', 'comment'],
            'reports' => ['view', 'create', 'edit', 'comment'], 'posts' => ['view'],
        ],
        'staff' => [
            'jobs' => ['view'], 'employees' => ['view', 'comment'], 'leave' => ['view', 'create', 'edit', 'comment'],
            'onboarding' => ['view', 'comment'], 'posts' => ['view'],
        ],
    ];

    private const LABELS = [
        'admin' => 'Quản trị (toàn quyền)', 'hr' => 'Nhân sự (HR)', 'manager' => 'Quản lý', 'staff' => 'Nhân viên',
    ];

    public function run(): void
    {
        $sort = 10;
        foreach (array_keys(Access::BASES) as $key) {
            Role::firstOrCreate(['key' => $key], ['label' => self::LABELS[$key], 'base' => $key, 'sort' => $sort, 'is_system' => true]);
            $sort += 10;
        }

        foreach (self::DEFAULTS as $role => $modules) {
            if (RolePerm::where('role_key', $role)->exists()) {
                continue; // đã có cấu hình (do người dùng chỉnh hoặc đã chuyển dữ liệu)
            }
            foreach (Access::MODULES as $m => $_) {
                $allowedActions = $modules[$m] ?? [];
                foreach (Access::ACTIONS as $a => $__) {
                    RolePerm::create([
                        'role_key' => $role, 'module' => $m, 'action' => $a,
                        'allowed' => $allowedActions === '*' || in_array($a, (array) $allowedActions, true),
                    ]);
                }
            }
        }
    }
}
