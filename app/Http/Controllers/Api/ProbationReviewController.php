<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProbationReviewRequest;
use App\Models\Employee;
use App\Models\OnboardingItem;
use App\Models\ProbationReview;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Đánh giá thử việc + "Xác nhận hoàn tất" — chuyển từ openReviewForm/confirmProbation (index.html:848-860, 1016-1047).
 * Đọc: HR tất cả; người khác mình + cấp dưới trực tiếp (probation_scope_read). Ghi: HR (probation_rw) + quyền ma trận.
 */
class ProbationReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = NewHireScope::apply($request->user(), ProbationReview::query())
            ->with(['employee:id,full_name,status', 'confirmer:id,name'])
            ->when($request->query('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->orderByDesc('review_date')->orderByDesc('created_at')->get();

        return response()->json(['data' => $rows->map(fn ($r) => NewHireController::reviewRow($r))->values()]);
    }

    public function store(ProbationReviewRequest $request): JsonResponse
    {
        $data = $this->payload($request->validated());
        $data['review_date'] ??= CarbonImmutable::now(config('app.timezone'))->toDateString();
        $data['scores'] ??= [];
        $data['total'] = ProbationReview::totalOf($data['scores']);
        $r = ProbationReview::create($data);
        Audit::log('probation.create', $r, ['employee_id' => $r->employee_id, 'result' => $r->result, 'total' => $r->total]);

        return response()->json(['data' => NewHireController::reviewRow($r->fresh(['employee', 'confirmer']))], 201);
    }

    public function update(ProbationReviewRequest $request, ProbationReview $review): JsonResponse
    {
        $data = $this->payload($request->validated());
        if (array_key_exists('review_date', $data) && $data['review_date'] === null) {
            unset($data['review_date']); // cột NOT NULL: để trống = giữ ngày cũ
        }
        if (array_key_exists('scores', $data)) {
            $data['scores'] ??= [];
            $data['total'] = ProbationReview::totalOf($data['scores']);
        }
        $before = $review->only(['result', 'total']);
        $review->update($data);
        Audit::log('probation.update', $review, ['from' => $before, 'to' => $review->only(['result', 'total'])]);

        return response()->json(['data' => NewHireController::reviewRow($review->fresh(['employee', 'confirmer']))]);
    }

    public function destroy(Request $request, ProbationReview $review): JsonResponse
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR/Quản trị được xoá đánh giá thử việc.');
        $review->delete();
        Audit::log('probation.delete', $review, ['employee_id' => $review->employee_id, 'review_date' => $review->review_date?->format('Y-m-d')]);

        return response()->json(null, 204);
    }

    /**
     * "Xác nhận hoàn tất": checklist xong + đánh giá mới nhất là "Đạt" → ghi người/lúc xác nhận vào đánh giá đó
     * và chuyển nhân sự sang Chính thức (probation → active), trong một giao dịch.
     * Quyền: probation.approve (route) + employees.edit + vai trò HR — đúng những gì DB cũ đòi hỏi cho hai lệnh ghi
     * (tg_probation_guard, probation_rw; employees_rw + trigger perm_employees), nhưng kiểm trước khi ghi
     * để không còn cảnh đánh giá đã "xác nhận" mà nhân sự vẫn thử việc.
     */
    public function confirm(Request $request, Employee $employee): JsonResponse
    {
        $u = $request->user();
        abort_unless(NewHireScope::canConfirm($u), 403,
            'Xác nhận hoàn tất cần vai trò HR/Quản trị có quyền duyệt thử việc và sửa hồ sơ nhân sự.');

        return DB::transaction(function () use ($u, $employee) {
            $emp = Employee::whereKey($employee->id)->lockForUpdate()->first();
            if ($emp->status !== 'probation') {
                return response()->json(['message' => 'Nhân sự này không còn trong thời gian thử việc.'], 422);
            }
            $items = OnboardingItem::where('employee_id', $emp->id)->get(['done']);
            if ($items->isEmpty() || $items->contains(fn ($i) => ! $i->done)) {
                return response()->json(['message' => 'Checklist onboarding chưa xong'], 422);
            }
            $last = ProbationReview::where('employee_id', $emp->id)
                ->orderByDesc('review_date')->orderByDesc('created_at')->first();
            if (! $last) {
                return response()->json(['message' => 'Chưa có đánh giá thử việc'], 422);
            }
            if ($last->result !== 'pass') {
                return response()->json(['message' => 'Đánh giá chưa đạt — chưa chuyển nhóm được'], 422);
            }

            $last->update(['confirmed_by' => $u->id, 'confirmed_at' => now()]);
            $emp->update(['status' => 'active']);
            Audit::log('probation.confirm', $last, ['employee_id' => $emp->id, 'full_name' => $emp->full_name, 'total' => $last->total]);

            return response()->json(['message' => 'Đã chuyển sang Hồ sơ nhân sự', 'employee' => $emp->only(['id', 'full_name', 'status'])]);
        });
    }

    /** Chỉ các trường được phép ghi; người/lúc xác nhận chỉ đặt qua confirm(). */
    private function payload(array $v): array
    {
        return collect($v)->only(['employee_id', 'review_date', 'reviewer', 'result', 'scores', 'strengths', 'improvements', 'note'])
            ->map(fn ($s, $k) => $k === 'scores' && is_array($s) ? array_map('intval', $s) : $s)->all();
    }
}
