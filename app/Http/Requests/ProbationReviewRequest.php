<?php

namespace App\Http\Requests;

use App\Models\ProbationReview;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Phiếu đánh giá thử việc — trường & tiêu chí như openReviewForm của app cũ (index.html:1016-1047). */
class ProbationReviewRequest extends FormRequest
{
    /** Quyền ma trận ở middleware perm:probation,*; ghi đánh giá chỉ HR/Quản trị (RLS probation_rw của app cũ). */
    public function authorize(): bool
    {
        return (bool) $this->user()?->isHr();
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException('Chỉ HR/Quản trị được tạo hoặc sửa đánh giá thử việc.');
    }

    protected function prepareForValidation(): void
    {
        $data = collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)->all();
        if (is_array($data['scores'] ?? null)) {
            // Tiêu chí bỏ trống = chưa chấm (không lưu), như app cũ.
            $data['scores'] = array_filter($data['scores'], fn ($v) => $v !== null && ! (is_string($v) && trim($v) === ''));
        }
        $this->merge($data);
    }

    public function rules(): array
    {
        $create = $this->isMethod('post');

        return [
            'employee_id' => [$create ? 'required' : 'sometimes', 'required', 'uuid', 'exists:employees,id'],
            'review_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'reviewer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'result' => ['sometimes', 'nullable', Rule::in(array_keys(ProbationReview::RESULTS))],
            'scores' => ['sometimes', 'nullable', 'array:'.implode(',', array_keys(ProbationReview::CRITERIA))],
            'scores.*' => ['integer', 'between:1,5'],
            'strengths' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'improvements' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'employee_id' => 'nhân sự', 'review_date' => 'ngày đánh giá', 'reviewer' => 'người đánh giá',
            'result' => 'kết luận', 'scores' => 'điểm', 'strengths' => 'điểm mạnh', 'improvements' => 'cần cải thiện',
            'note' => 'ghi chú',
            ...collect(ProbationReview::CRITERIA)->mapWithKeys(fn ($l, $k) => ["scores.$k" => mb_strtolower($l)])->all(),
        ];
    }

    public function messages(): array
    {
        return ['employee_id.required' => 'Chọn nhân sự'];
    }
}
