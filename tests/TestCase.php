<?php

namespace Tests;

use App\Models\Role;
use App\Models\RolePerm;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Mọi test có sẵn 4 vai trò hệ thống + ma trận quyền mặc định. */
    protected bool $seed = true;

    /**
     * User thuộc một vai trò tuỳ chỉnh chỉ có đúng các quyền liệt kê ("candidates.view", …),
     * để test logic kiểm quyền mà không phụ thuộc ma trận mặc định (HR có thể chỉnh bất cứ lúc nào).
     */
    protected function userWithPerms(array $perms, string $base = 'manager'): User
    {
        $key = 'test_'.substr(md5(implode(',', $perms).$base), 0, 10);
        Role::firstOrCreate(['key' => $key], ['label' => 'Vai trò test', 'base' => $base, 'sort' => 999, 'is_system' => false]);
        foreach ($perms as $p) {
            [$module, $action] = explode('.', $p);
            RolePerm::updateOrCreate(['role_key' => $key, 'module' => $module, 'action' => $action], ['allowed' => true]);
        }

        return User::factory()->role($key)->create();
    }
}
