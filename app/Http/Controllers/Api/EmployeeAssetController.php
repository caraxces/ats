<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeeAssetRequest;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Services\EmployeeAccess;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tài sản bàn giao cho nhân sự (laptop, sạc, màn hình…) — chỉ HR/Quản trị đọc và ghi, giống "Hồ sơ & giấy tờ".
 * Quyền create|edit|delete theo ma trận employees qua middleware perm.
 */
class EmployeeAssetController extends Controller
{
    private const HR_ONLY = 'Tài sản bàn giao chỉ HR/Quản trị xem và sửa được.';

    public function index(Request $request, Employee $employee): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);

        return response()->json(['assets' => $this->assets($employee->id)]);
    }

    public function store(EmployeeAssetRequest $request, Employee $employee): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $asset = EmployeeAsset::create(['employee_id' => $employee->id] + $request->validated());
        Audit::log('employees.asset_create', $employee,
            ['asset_id' => $asset->id, 'asset_type' => $asset->asset_type, 'asset_code' => $asset->asset_code]);

        return response()->json(['data' => $asset->fresh(), 'assets' => $this->assets($employee->id)], 201);
    }

    public function update(EmployeeAssetRequest $request, EmployeeAsset $asset): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $asset->update($request->validated());
        if ($asset->wasChanged()) {
            Audit::log('employees.asset_update', $asset->employee ?? 'employee', [
                'asset_id' => $asset->id, 'fields' => array_values(array_diff(array_keys($asset->getChanges()), ['updated_at'])),
            ]);
        }

        return response()->json(['data' => $asset->fresh(), 'assets' => $this->assets($asset->employee_id)]);
    }

    public function destroy(Request $request, EmployeeAsset $asset): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $employee = $asset->employee;
        $asset->delete();
        Audit::log('employees.asset_delete', $employee ?? 'employee',
            ['asset_id' => $asset->id, 'asset_type' => $asset->asset_type, 'asset_code' => $asset->asset_code]);

        return response()->json(['message' => 'Đã xoá', 'assets' => $this->assets($asset->employee_id)]);
    }

    /** Nhận gần nhất lên trước. */
    private function assets(string $employeeId)
    {
        return EmployeeAsset::where('employee_id', $employeeId)->orderByDesc('received_on')->orderByDesc('created_at')->get();
    }
}
