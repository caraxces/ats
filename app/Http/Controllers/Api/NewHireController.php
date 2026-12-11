<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OnboardingTemplate;
use App\Models\ProbationReview;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tab "Nhân sự mới" — chuyển từ viewNewHires/probDue/obStat/lastReview của app cũ (index.html:831-909).
 * Mọi vai trò gọi được: phần nào không có quyền xem thì trả rỗng (app cũ: RLS trả mảng rỗng, không lỗi).
 */
class NewHireController extends Controller
{
    /** Không có hợp đồng thử việc thì hạn thử việc = ngày vào làm + 60 ngày (probDue). */
    public const DEFAULT_PROBATION_DAYS = 60;

    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        $today = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $canOb = $u->hasPerm('onboarding', 'view');
        $canPr = $u->hasPerm('probation', 'view');

        // Thẻ = nhân sự đang thử việc trong phạm vi người xem (HR: tất cả; khác: mình + cấp dưới trực tiếp).
        $employees = collect();
        if ($u->hasPerm('employees', 'view') && ($canOb || $canPr)) {
            $employees = NewHireScope::apply($u, DB::table('employees'), 'id')
                ->where('status', 'probation')->orderBy('full_name')
                ->get(['id', 'full_name', 'employee_code', 'title', 'level', 'department', 'business_unit', 'email',
                    'manager_id', 'start_date']);
        }
        $ids = $employees->pluck('id')->all();

        $items = $canOb && $ids
            ? DB::table('onboarding_items')->whereIn('employee_id', $ids)->get(['employee_id', 'done', 'due_date'])->groupBy('employee_id')
            : collect();

        $reviews = $canPr ? $this->reviews($u) : collect();
        $lastByEmp = $reviews->groupBy('employee_id')->map(fn (Collection $rs) => $rs->first());

        $probContracts = $ids ? $this->probationContracts($ids) : collect();
        $canConfirm = NewHireScope::canConfirm($u);

        $cards = $employees->map(function ($e) use ($items, $lastByEmp, $probContracts, $today, $canConfirm) {
            $its = $items->get($e->id, collect());
            $done = $its->filter(fn ($i) => (bool) $i->done)->count();
            $late = $its->filter(fn ($i) => ! $i->done && $i->due_date && substr($i->due_date, 0, 10) < $today)->count();
            $complete = $its->count() > 0 && $done === $its->count();
            $last = $lastByEmp->get($e->id);

            return [
                ...(array) $e,
                'start_date' => $e->start_date ? substr($e->start_date, 0, 10) : null,
                'prob_due' => $this->probDue($e, $probContracts->get($e->id)),
                'ob' => ['total' => $its->count(), 'done' => $done, 'late' => $late, 'complete' => $complete],
                'last_review' => $last ? [
                    'id' => $last->id, 'review_date' => $last->review_date?->format('Y-m-d'), 'total' => $last->total,
                    'result' => $last->result, 'confirmed_at' => $last->confirmed_at?->toIso8601String(),
                ] : null,
                'can_confirm' => $canConfirm && $complete && $last && $last->result === 'pass',
            ];
        })->values();

        return response()->json([
            'today' => $today,
            'employees' => $cards,
            'reviews' => $reviews->map(fn (ProbationReview $r) => self::reviewRow($r))->values(),
            'templates' => OnboardingTemplate::with('items')->orderBy('name')->get(),
            'criteria' => ProbationReview::CRITERIA,
            'results' => ProbationReview::RESULTS,
            'can' => self::can($u),
        ]);
    }

    /** Quyền thao tác để giao diện ẩn/hiện nút — server vẫn kiểm lại ở từng API. */
    public static function can(User $u): array
    {
        $hr = $u->isHr();

        return [
            'see_onboarding' => $u->hasPerm('onboarding', 'view'),
            'see_reviews' => $u->hasPerm('probation', 'view'),
            'onboarding_create' => $hr && $u->hasPerm('onboarding', 'create'),
            // Tick việc: HR với mọi nhân sự; người khác chỉ việc của chính mình (ob_items_self_update).
            'onboarding_tick' => $u->hasPerm('onboarding', 'edit'),
            'onboarding_edit' => $hr && $u->hasPerm('onboarding', 'edit'),
            'onboarding_delete' => $hr && $u->hasPerm('onboarding', 'delete'),
            'review_create' => $hr && $u->hasPerm('probation', 'create'),
            'review_edit' => $hr && $u->hasPerm('probation', 'edit'),
            'review_delete' => $hr && $u->hasPerm('probation', 'delete'),
            'confirm' => NewHireScope::canConfirm($u),
            'my_employee_id' => $u->employee_id,
        ];
    }

    /** Đánh giá trong phạm vi, mới nhất trước (app cũ: order review_date desc). */
    private function reviews(User $u): Collection
    {
        return NewHireScope::apply($u, ProbationReview::query())
            ->with(['employee:id,full_name,status', 'confirmer:id,name'])
            ->orderByDesc('review_date')->orderByDesc('created_at')->get();
    }

    public static function reviewRow(ProbationReview $r): array
    {
        return [
            ...$r->only(['id', 'employee_id', 'reviewer', 'scores', 'total', 'result', 'strengths', 'improvements', 'note', 'confirmed_by']),
            'review_date' => $r->review_date?->format('Y-m-d'),
            'confirmed_at' => $r->confirmed_at?->toIso8601String(),
            'employee_name' => $r->employee?->full_name,
            'employee_status' => $r->employee?->status,
            'confirmed_by_name' => $r->confirmer?->name,
        ];
    }

    /**
     * Hợp đồng thử việc mới nhất (theo ngày hiệu lực) có ngày hết hạn, mỗi nhân sự một dòng.
     * Chỉ dùng ngày hết hạn để tính hạn thử việc, không trả dữ liệu hợp đồng.
     */
    private function probationContracts(array $ids): Collection
    {
        return DB::table('contracts')->whereIn('employee_id', $ids)->where('type', 'thu_viec')->whereNotNull('end_date')
            ->orderByRaw('start_date is null')->orderByDesc('start_date')->get(['employee_id', 'end_date'])
            ->groupBy('employee_id')->map(fn (Collection $c) => $c->first());
    }

    private function probDue(object $e, ?object $contract): ?string
    {
        if ($contract) {
            return substr($contract->end_date, 0, 10);
        }

        return $e->start_date
            ? CarbonImmutable::parse(substr($e->start_date, 0, 10))->addDays(self::DEFAULT_PROBATION_DAYS)->toDateString()
            : null;
    }
}
