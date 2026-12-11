<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeeDependentRequest;
use App\Models\Employee;
use App\Models\EmployeeDependent;
use App\Models\EmployeePrivate;
use App\Services\EmployeeAccess;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Người phụ thuộc (giảm trừ gia cảnh thuế TNCN) trong "Hồ sơ & giấy tờ" — chỉ HR/Quản trị, như hồ sơ riêng.
 * Mỗi lần thêm/sửa/xoá, "Số người phụ thuộc" của hồ sơ riêng được đếm lại từ danh sách (người còn hiệu lực).
 */
class EmployeeDependentController extends Controller
{
    private const HR_ONLY = 'Người phụ thuộc chỉ HR/Quản trị xem và sửa được.';

    public function index(Request $request, Employee $employee): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);

        return response()->json($this->payload($employee->id));
    }

    public function store(EmployeeDependentRequest $request, Employee $employee): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $d = EmployeeDependent::create(['employee_id' => $employee->id] + $request->validated());
        // Chỉ ghi id, không ghi tên/CCCD (dữ liệu cá nhân).
        Audit::log('employees.dependent_create', $employee, ['dependent_id' => $d->id]);

        return response()->json($this->sync($employee->id), 201);
    }

    public function update(EmployeeDependentRequest $request, EmployeeDependent $dependent): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $dependent->update($request->validated());
        if ($dependent->wasChanged()) {
            Audit::log('employees.dependent_update', $dependent->employee ?? 'employee', [
                'dependent_id' => $dependent->id, 'fields' => array_values(array_diff(array_keys($dependent->getChanges()), ['updated_at'])),
            ]);
        }

        return response()->json($this->sync($dependent->employee_id));
    }

    public function destroy(Request $request, EmployeeDependent $dependent): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $employee = $dependent->employee;
        $dependent->delete();
        Audit::log('employees.dependent_delete', $employee ?? 'employee', ['dependent_id' => $dependent->id]);

        return response()->json($this->sync($dependent->employee_id));
    }

    /** Đếm lại số người phụ thuộc còn hiệu lực vào hồ sơ riêng (tạo hồ sơ riêng nếu chưa có). */
    private function sync(string $employeeId): array
    {
        $count = EmployeeDependent::where('employee_id', $employeeId)->get()->filter->isActive()->count();
        $priv = EmployeePrivate::firstOrNew(['employee_id' => $employeeId]);
        $priv->dependents = $count;
        $priv->save();

        return $this->payload($employeeId) + ['dependents_count' => $count];
    }

    private function payload(string $employeeId): array
    {
        return ['dependents' => EmployeeDependent::where('employee_id', $employeeId)->orderBy('created_at')->get()];
    }
}
