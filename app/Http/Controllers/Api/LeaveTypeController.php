<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LeaveTypeRequest;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Danh mục loại nghỉ. Ai đăng nhập cũng đọc được (chính sách leave_types_read = true của app cũ);
 * chỉ HR thêm/sửa/xoá (leave_types_write = is_hr) và cần quyền tương ứng ở nhóm Nghỉ phép.
 */
class LeaveTypeController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => LeaveType::ordered()->get()]);
    }

    public function store(LeaveTypeRequest $request): JsonResponse
    {
        $this->hrOnly($request);
        $t = LeaveType::create(array_filter($request->validated(), fn ($v) => $v !== null) + ['paid' => true, 'default_days' => 0,
            'sort_order' => (int) LeaveType::max('sort_order') + 1]);
        Audit::log('leave_types.create', $t, ['label' => $t->label]);

        return response()->json(['data' => $t->fresh()], 201);
    }

    public function update(LeaveTypeRequest $request, LeaveType $leaveType): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validated();
        foreach (['default_days' => 0, 'sort_order' => 0] as $k => $def) {
            if (array_key_exists($k, $data) && $data[$k] === null) {
                $data[$k] = $def;
            }
        }
        $leaveType->update($data);
        Audit::log('leave_types.update', $leaveType, ['label' => $leaveType->label]);

        return response()->json(['data' => $leaveType->fresh()]);
    }

    public function destroy(Request $request, LeaveType $leaveType): JsonResponse
    {
        $this->hrOnly($request);
        $used = LeaveRequest::where('type_key', $leaveType->key)->count();
        $bal = LeaveBalance::where('type_key', $leaveType->key)->count();
        if ($used || $bal) {
            return response()->json(['message' => "Loại nghỉ \"{$leaveType->label}\" đang được dùng ở {$used} đơn và {$bal} hạn mức — không xoá được."], 409);
        }
        $leaveType->delete();
        Audit::log('leave_types.delete', $leaveType, ['label' => $leaveType->label]);

        return response()->json(null, 204);
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR quản lý danh mục loại nghỉ.');
    }
}
