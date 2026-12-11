<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\NewHireForm;
use App\Models\User;
use App\Services\AiSettings;
use App\Services\NewHireFormAi;
use App\Support\Audit;
use App\Support\NewHireForms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bài kiểm tra & biểu mẫu của nhân sự mới (tab Nhân sự mới). Phạm vi đọc như checklist onboarding
 * (HR: tất cả; người khác: mình + cấp dưới trực tiếp). Làm bài: chính nhân sự đó, hoặc HR làm hộ.
 * Đáp án & chấm: chỉ tài khoản người chấm (config services.newhire_forms.grader, vd HR Manager), không tự chấm bài mình.
 * Nhân viên làm bài không cần đăng nhập ở trang /bai-kiem-tra (PublicNewHireFormController).
 */
class NewHireFormController extends Controller
{
    /** Phiếu đã nộp (mọi nhân sự trong phạm vi, kể cả đã chính thức) — mới nhất trước, cho bảng ở tab Nhân sự mới. */
    public function recent(Request $request): JsonResponse
    {
        $rows = NewHireScope::apply($request->user(), NewHireForm::query())->with('employee:id,full_name')
            ->where('status', '!=', 'draft')->orderByDesc('created_at')->limit(300)
            ->get(['id', 'employee_id', 'form_code', 'status', 'score', 'grades', 'respondent_email', 'created_at']);

        return response()->json(['data' => $rows]);
    }

    public function index(Request $request, Employee $employee): JsonResponse
    {
        $u = $request->user();
        $this->mustSee($u, $employee);
        $grader = self::canGrade($u, $employee);

        return response()->json([
            'forms' => NewHireForms::forViewer($grader),
            'responses' => NewHireForm::where('employee_id', $employee->id)->orderByDesc('created_at')->get()
                ->each(fn ($r) => $grader ? $r->makeVisible('ai_review') : null),
            'can' => ['fill' => self::canFill($u, $employee), 'grade' => $grader,
                'delete' => $u->isHr() && $u->hasPerm('onboarding', 'delete'), 'ai' => $grader && AiSettings::key() !== null],
        ]);
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        $u = $request->user();
        $this->mustSee($u, $employee);
        abort_unless(self::canFill($u, $employee), 403, 'Chỉ chính nhân sự này hoặc HR được làm bài.');
        $data = $request->validate(['form_code' => ['required', Rule::in(array_keys(NewHireForms::all()))]]);
        $form = NewHireForms::get($data['form_code']);

        $row = new NewHireForm(['employee_id' => $employee->id, 'form_code' => $form['code'], 'status' => 'draft', 'filled_by' => $u->id]);
        self::fill($request, $row, $form);
        Audit::log('newhire_forms.create', $row, ['employee_id' => $employee->id, 'form_code' => $form['code']]);

        return response()->json(['data' => $row->fresh()], 201);
    }

    /** Một lệnh cho cả làm bài (answers, submit) và chấm (grades, grader_note) — mỗi phần kiểm quyền riêng. */
    public function update(Request $request, NewHireForm $form): JsonResponse
    {
        $u = $request->user();
        $employee = $form->employee;
        $this->mustSee($u, $employee);
        $def = NewHireForms::get($form->form_code) ?? abort(422, 'Biểu mẫu không còn tồn tại.');

        $answering = $request->hasAny(['answers', 'submit']);
        $grading = $request->hasAny(['grades', 'grader_note']);
        if ($answering) {
            abort_unless(self::canFill($u, $employee), 403, 'Chỉ chính nhân sự này hoặc HR được sửa bài làm.');
            abort_if($form->status === 'graded' && ! $u->isHr(), 422, 'Bài đã được chấm, không sửa được nữa.');
        }
        if ($grading) {
            abort_unless(self::canGrade($u, $employee), 403, 'Chỉ người phụ trách chấm bài (HR Manager) được chấm.');
        }

        if ($answering) {
            self::fill($request, $form, $def);
        }
        if ($grading) {
            $g = $request->validate([
                'grades' => ['sometimes', 'array', 'max:'.count($def['items'])],
                'grades.*' => ['nullable', 'boolean'],
                'grader_note' => ['nullable', 'string', 'max:5000'],
            ]);
            if (isset($g['grades']) && $def['kind'] !== 'test') {
                throw ValidationException::withMessages(['grades' => 'Biểu mẫu này không chấm đúng / sai.']);
            }
            $grades = array_key_exists('grades', $g) ? array_map(fn ($v) => $v === null ? null : (bool) $v, array_values($g['grades'])) : ($form->grades ?? []);
            $form->fill([
                'grades' => $grades,
                'grader_note' => array_key_exists('grader_note', $g) ? $g['grader_note'] : $form->grader_note,
                'score' => NewHireForms::score($def, $form->answers ?? [], $grades),
                'status' => 'graded', 'graded_by' => $u->id, 'graded_at' => now(),
            ])->save();
            Audit::log('newhire_forms.grade', $form, ['employee_id' => $employee->id, 'form_code' => $form->form_code, 'score' => $form->score]);
        }

        return response()->json(['data' => $form->fresh()]);
    }

    /** Claude so câu trả lời với đáp án → gợi ý Đúng / Một phần / Sai cho người chấm. Không tự chấm điểm. */
    public function aiReview(Request $request, NewHireForm $form, NewHireFormAi $ai): JsonResponse
    {
        $u = $request->user();
        $employee = $form->employee;
        $this->mustSee($u, $employee);
        abort_unless(self::canGrade($u, $employee), 403, 'Chỉ người phụ trách chấm bài (HR Manager) được dùng AI chấm thử.');
        $def = NewHireForms::get($form->form_code) ?? abort(422, 'Biểu mẫu không còn tồn tại.');
        abort_if($def['kind'] !== 'test', 422, 'AI chỉ so đáp án cho bài kiểm tra.');
        abort_if($form->status === 'draft', 422, 'Bài chưa nộp.');
        abort_if(AiSettings::key() === null, 422, 'Chưa cấu hình Claude API (Phân quyền → Tích hợp).');

        $review = $ai->review($def, $form->answers ?? []) ?? abort(503, 'Claude chưa trả lời được — thử lại sau ít phút.');
        $form->forceFill(['ai_review' => $review])->save();
        Audit::log('newhire_forms.ai_review', $form, ['employee_id' => $employee->id, 'form_code' => $form->form_code, 'model' => $review['model']]);

        return response()->json(['data' => $review]);
    }

    public function destroy(Request $request, NewHireForm $form): JsonResponse
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR được xoá bài làm.');
        $form->delete();
        Audit::log('newhire_forms.delete', $form, ['employee_id' => $form->employee_id, 'form_code' => $form->form_code]);

        return response()->json(null, 204);
    }

    /** Kiểm & ghi câu trả lời theo đúng loại từng mục của biểu mẫu. */
    public static function fill(Request $request, NewHireForm $row, array $def): void
    {
        $n = count($def['items']);
        $d = $request->validate([
            'answers' => ['sometimes', 'array', 'max:'.$n],
            'answers.*' => ['nullable', 'array'],
            'answers.*.a' => ['nullable', 'string', 'max:5000'],
            'answers.*.s' => ['nullable', 'integer', 'between:1,5'],
            'answers.*.q' => ['nullable', 'string', 'max:500'],
            'submit' => ['sometimes', 'boolean'],
        ], [], ['answers.*.a' => 'câu trả lời', 'answers.*.s' => 'điểm', 'answers.*.q' => 'câu hỏi']);

        if (array_key_exists('answers', $d)) {
            $answers = [];
            foreach ($def['items'] as $i => $item) {
                $in = $d['answers'][$i] ?? [];
                $type = $item['type'] ?? 'key';
                $answers[] = array_filter([
                    'a' => trim((string) ($in['a'] ?? '')) ?: null,
                    's' => $type === 'scale' && isset($in['s']) ? (int) $in['s'] : null,
                    'q' => $type === 'custom' ? (trim((string) ($in['q'] ?? '')) ?: null) : null,
                ], fn ($v) => $v !== null);
            }
            if ($row->exists && $row->answers !== $answers) {
                $row->ai_review = null; // gợi ý cũ không còn khớp bài làm
            }
            $row->answers = $answers;
        }
        $row->answers ??= [];
        if (! empty($d['submit']) && $row->status === 'draft') {
            $row->status = 'submitted';
            $row->submitted_at = now();
        }
        $row->score = NewHireForms::score($def, $row->answers, $row->grades ?? []);
        $row->save();
    }

    private function mustSee(User $u, Employee $e): void
    {
        abort_unless($u->hasPerm('onboarding', 'view') && NewHireScope::covers($u, $e->id), 404);
    }

    public static function canFill(User $u, Employee $e): bool
    {
        return $u->employee_id === $e->id || ($u->isHr() && $u->hasPerm('onboarding', 'create'));
    }

    public static function canGrade(User $u, Employee $e): bool
    {
        $grader = (string) config('services.newhire_forms.grader');

        return $grader !== '' && strcasecmp($u->email, $grader) === 0 && $u->employee_id !== $e->id;
    }
}
