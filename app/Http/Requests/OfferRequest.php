<?php

namespace App\Http\Requests;

use App\Models\Offer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Form offer (OFFER_SPEC của app cũ, index.html:1440-1458). */
class OfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // quyền đã kiểm ở middleware perm:offers,* + HR trong controller
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v))->all());
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $req = $creating ? ['required'] : ['sometimes', 'required'];
        $text = ['nullable', 'string', 'max:255'];

        $rules = [
            'candidate_name' => [...$req, 'string', 'max:255'],
            'candidate_email' => ['nullable', 'string', 'max:255', 'regex:/^[^@\s]+@[^@\s.]+\.[^@\s]+$/'],
            'position_title' => [...$req, 'string', 'max:255'],
            'department' => $text,
            'salary_gross' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'allowance' => $text,
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'probation_months' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'probation_salary_pct' => ['nullable', 'integer', 'min:0', 'max:100'],
            'work_location' => $text,
            'work_time' => $text,
            'manager_name' => $text,
            'signer_name' => $text,
            'signer_title' => $text,
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => [$creating ? 'nullable' : 'sometimes', Rule::in(array_keys(Offer::STATUSES))],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
        // Liên kết ứng viên / vị trí chỉ gán lúc tạo (app cũ giữ nguyên giá trị gốc khi sửa).
        if ($creating) {
            $rules['candidate_id'] = ['nullable', 'uuid', Rule::exists('candidates', 'id')];
            $rules['job_id'] = ['nullable', 'uuid', Rule::exists('jobs', 'id')];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['candidate_email.regex' => 'Email ứng viên chưa hợp lệ.'];
    }

    public function attributes(): array
    {
        return [
            'candidate_name' => 'tên ứng viên', 'candidate_email' => 'email ứng viên', 'position_title' => 'vị trí',
            'department' => 'phòng ban', 'salary_gross' => 'lương chính thức', 'allowance' => 'phụ cấp',
            'start_date' => 'ngày bắt đầu', 'probation_months' => 'thời gian thử việc', 'probation_salary_pct' => 'lương thử việc (%)',
            'work_location' => 'nơi làm việc', 'work_time' => 'thời gian làm việc', 'manager_name' => 'quản lý trực tiếp',
            'signer_name' => 'người ký', 'signer_title' => 'chức vụ người ký', 'expires_on' => 'hạn phản hồi',
            'status' => 'trạng thái', 'note' => 'ghi chú', 'candidate_id' => 'ứng viên', 'job_id' => 'vị trí tuyển dụng',
        ];
    }
}
