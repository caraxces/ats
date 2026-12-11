<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Danh sách nhân sự rút gọn cho ô chọn (nghỉ phép, onboarding, thử việc, email…). Chỉ thông tin danh bạ,
 * không có dữ liệu riêng tư. Dùng chung cho mọi module, để module không phụ thuộc lẫn nhau.
 */
class EmployeeOptionsController extends Controller
{
    /** Cần quyền xem ở ít nhất một nhóm làm việc với nhân sự. */
    private const MODULES = ['employees', 'contracts', 'leave', 'onboarding', 'probation', 'mail', 'offers'];

    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        abort_unless(collect(self::MODULES)->contains(fn ($m) => $u->hasPerm($m, 'view')), 403,
            'Vai trò của bạn không xem được danh sách nhân sự.');

        return response()->json(['data' => Employee::orderBy('full_name')->get([
            'id', 'full_name', 'employee_code', 'title', 'department', 'email', 'manager_id', 'start_date', 'status',
        ])]);
    }
}
