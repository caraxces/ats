<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\OnboardingItem;
use App\Models\OnboardingTemplate;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Checklist onboarding của từng nhân sự — chuyển từ openOnboarding của app cũ (index.html:911-953).
 * Quyền ma trận kiểm ở route (perm:onboarding,*); phạm vi/vai trò (RLS cũ) kiểm ở đây.
 */
class OnboardingController extends Controller
{
    private const ATTRS = ['title' => 'việc cần làm', 'owner_role' => 'người phụ trách', 'due_date' => 'hạn',
        'sort_order' => 'thứ tự', 'template_id' => 'mẫu', 'start_date' => 'mốc ngày bắt đầu', 'done' => 'trạng thái'];

    public function index(Request $request, Employee $employee): JsonResponse
    {
        abort_unless(NewHireScope::covers($request->user(), $employee->id), 403,
            'Bạn chỉ xem được checklist của chính mình và cấp dưới trực tiếp.');

        return response()->json(['data' => $this->items($employee), 'employee' => $employee->only(['id', 'full_name', 'start_date', 'status'])]);
    }

    /** "Áp dụng mẫu": hạn mỗi việc = mốc ngày bắt đầu + day_offset; mốc mặc định = ngày vào làm, không có thì hôm nay. */
    public function apply(Request $request, Employee $employee): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validate([
            'template_id' => ['required', 'uuid', 'exists:onboarding_templates,id'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
        ], [], self::ATTRS);

        $tpl = OnboardingTemplate::with('items')->findOrFail($data['template_id']);
        if ($tpl->items->isEmpty()) {
            return response()->json(['message' => 'Mẫu này chưa có việc nào'], 422);
        }
        $base = $data['start_date'] ?? $employee->start_date?->format('Y-m-d')
            ?? CarbonImmutable::now(config('app.timezone'))->toDateString();
        $baseDate = CarbonImmutable::parse($base);

        $created = DB::transaction(function () use ($employee, $tpl, $baseDate) {
            // Khoá theo nhân sự: bấm hai lần / hai người cùng áp mẫu không sinh checklist trùng.
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            if (OnboardingItem::where('employee_id', $employee->id)->exists()) {
                return null;
            }
            foreach ($tpl->items as $it) {
                OnboardingItem::create([
                    'employee_id' => $employee->id, 'title' => $it->title, 'owner_role' => $it->owner_role,
                    'due_date' => $baseDate->addDays($it->day_offset)->toDateString(), 'sort_order' => $it->sort_order,
                ]);
            }

            return $tpl->items->count();
        });
        if ($created === null) {
            return response()->json(['message' => 'Nhân sự này đã có checklist. Xoá checklist cũ trước khi áp mẫu khác.'], 422);
        }
        Audit::log('onboarding.apply', $employee, ['template' => $tpl->name, 'items' => $created, 'start_date' => $base]);

        return response()->json(['data' => $this->items($employee), 'message' => "Đã tạo {$created} việc"], 201);
    }

    /** Thêm một việc lẻ vào checklist. */
    public function store(Request $request, Employee $employee): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validate($this->rules(true), [], self::ATTRS);
        $data['sort_order'] ??= (int) OnboardingItem::where('employee_id', $employee->id)->max('sort_order') + 1;
        $item = OnboardingItem::create($data + ['employee_id' => $employee->id]);

        return response()->json(['data' => $item->fresh()], 201);
    }

    /**
     * Tick / bỏ tick (done_at = lúc tick, bỏ tick thì xoá) — HR với mọi nhân sự, người khác chỉ việc của chính mình.
     * Sửa nội dung việc (tên, phụ trách, hạn, thứ tự): chỉ HR.
     */
    public function update(Request $request, OnboardingItem $item): JsonResponse
    {
        $u = $request->user();
        $data = $request->validate($this->rules(false) + ['done' => ['sometimes', 'boolean']], [], self::ATTRS);
        if (! $u->isHr()) {
            abort_unless($u->employee_id && $item->employee_id === $u->employee_id, 403,
                'Bạn chỉ đánh dấu được việc onboarding của chính mình.');
            abort_if(array_diff(array_keys($data), ['done']), 403, 'Chỉ HR sửa được nội dung việc onboarding.');
        }
        if (array_key_exists('sort_order', $data) && $data['sort_order'] === null) {
            unset($data['sort_order']); // cột NOT NULL: để trống = giữ thứ tự cũ
        }
        if (array_key_exists('done', $data)) {
            $data['done_at'] = $data['done'] ? ($item->done ? $item->done_at : now()) : null;
        }
        $item->update($data);

        return response()->json(['data' => $item->fresh()]);
    }

    public function destroy(Request $request, OnboardingItem $item): JsonResponse
    {
        $this->hrOnly($request);
        $item->delete();
        Audit::log('onboarding.delete_item', $item, ['employee_id' => $item->employee_id, 'title' => $item->title]);

        return response()->json(null, 204);
    }

    /** "Xoá checklist": xoá toàn bộ việc onboarding của nhân sự. */
    public function clear(Request $request, Employee $employee): JsonResponse
    {
        $this->hrOnly($request);
        $n = OnboardingItem::where('employee_id', $employee->id)->delete();
        Audit::log('onboarding.clear', $employee, ['full_name' => $employee->full_name, 'items' => $n]);

        return response()->json(null, 204);
    }

    private function items(Employee $employee)
    {
        return OnboardingItem::where('employee_id', $employee->id)->orderBy('sort_order')->orderBy('created_at')->get();
    }

    private function rules(bool $create): array
    {
        return [
            'title' => [$create ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'owner_role' => ['sometimes', 'nullable', 'string', 'max:255'],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:-100000', 'max:100000'],
        ];
    }

    /** App cũ: ghi onboarding_items chỉ HR/Quản trị (RLS ob_items_rw dùng is_hr()). */
    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR/Quản trị được tạo hoặc xoá việc onboarding.');
    }
}
