<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeeRequest;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\OnboardingItem;
use App\Models\ProbationReview;
use App\Models\User;
use App\Services\EmployeeAccess;
use App\Services\EmployeePhotos;
use App\Services\HrDocFiles;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Danh bạ nhân sự — chuyển từ viewPeople/openEmployee của app cũ (index.html:743-810). */
class EmployeeController extends Controller
{
    /** Mọi trạng thái (thử việc, chính thức, đã nghỉ), xếp theo tên như app cũ. */
    public function index(): JsonResponse
    {
        return response()->json(['data' => Employee::sortByName(Employee::orderBy('full_name')->orderBy('id')->get())]);
    }

    /** Hồ sơ + các mục chỉ đọc của drawer: hợp đồng, tiến độ onboarding, đánh giá thử việc (lọc theo phạm vi). */
    public function show(Request $request, Employee $employee): JsonResponse
    {
        $u = $request->user();
        $progress = EmployeeAccess::canSeeProgress($u, $employee);

        $items = $progress ? OnboardingItem::where('employee_id', $employee->id)->get(['done']) : collect();
        $reviews = $progress
            ? ProbationReview::where('employee_id', $employee->id)->orderByDesc('review_date')
                ->get(['id', 'review_date', 'total', 'result'])
            : collect();

        return response()->json([
            'data' => $employee,
            'contracts' => Contract::withTrashed()->visibleTo($u)->where('employee_id', $employee->id)->orderByEnd()->get(),
            'onboarding' => $progress ? ['total' => $items->count(), 'done' => $items->where('done', true)->count()] : null,
            'reviews' => $progress ? $reviews : null,
        ]);
    }

    public function store(EmployeeRequest $request): JsonResponse
    {
        EmployeeAccess::requireHr($request->user());
        // Form "Thêm nhân sự" của app cũ mặc định Thử việc (DB mặc định là active).
        $e = Employee::create($request->validated() + ['status' => 'probation']);
        Audit::log('employees.create', $e, ['full_name' => $e->full_name]);

        return response()->json(['data' => $e->fresh()], 201);
    }

    public function update(EmployeeRequest $request, Employee $employee): JsonResponse
    {
        EmployeeAccess::requireHr($request->user());
        $before = $employee->only(['status', 'manager_id']);
        $employee->update($request->validated());
        if ($employee->wasChanged()) {
            $meta = ['fields' => array_values(array_diff(array_keys($employee->getChanges()), ['updated_at']))];
            if ($employee->wasChanged('status')) {
                $meta['status'] = ['from' => $before['status'], 'to' => $employee->status];
            }
            Audit::log('employees.update', $employee, $meta);
        }

        return response()->json(['data' => $employee->fresh()]);
    }

    /**
     * Xoá nhân sự: hợp đồng, hồ sơ riêng, giấy tờ, onboarding, thử việc, nghỉ phép xoá theo (cascade như Supabase);
     * cấp dưới về "không có quản lý"; tài khoản đang gắn thì bỏ gắn (profiles.employee_id ON DELETE SET NULL);
     * dọn thư mục hr-docs/{id} (app cũ: purgeFiles).
     */
    public function destroy(Request $request, Employee $employee, HrDocFiles $files, EmployeePhotos $photos): JsonResponse
    {
        EmployeeAccess::requireHr($request->user());
        // Xoá nhân sự sẽ xoá lây hợp đồng (kể cả bản đã lưu trữ): người đã có hợp đồng thì chỉ chuyển "Đã nghỉ".
        if (Contract::withTrashed()->where('employee_id', $employee->id)->exists()) {
            return response()->json(['message' => 'Nhân sự này đã có hợp đồng nên không xoá được. Hãy chuyển trạng thái sang Đã nghỉ để giữ lại hồ sơ.'], 422);
        }
        $meta = ['full_name' => $employee->full_name, 'employee_code' => $employee->employee_code, 'email' => $employee->email];
        $id = $employee->id;
        DB::transaction(function () use ($employee) {
            User::where('employee_id', $employee->id)->update(['employee_id' => null]);
            $employee->delete();
        });
        $files->purge($id);
        $photos->purge($id);
        Audit::log('employees.delete', $employee, $meta);

        return response()->json(null, 204);
    }
}
