<?php

namespace App\Http\Requests;

use App\Models\EmployeeDependent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Người phụ thuộc; employee_id lấy từ route, không nhận từ body. */
class EmployeeDependentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v))->all());
    }

    public function rules(): array
    {
        $req = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];
        $month = ['nullable', 'date_format:Y-m'];

        return [
            'full_name' => [...$req, 'string', 'max:255'],
            'relationship' => [...$req, Rule::in(EmployeeDependent::RELATIONSHIPS)],
            'dob' => ['nullable', 'date_format:Y-m-d'],
            'tax_code' => ['nullable', 'string', 'max:32'],
            'id_number' => ['nullable', 'string', 'max:32'],
            'from_month' => $month,
            'to_month' => [...$month, ...($this->filled('from_month') ? ['after_or_equal:from_month'] : [])],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'full_name.required' => 'Nhập họ tên người phụ thuộc.',
            'relationship.required' => 'Chọn quan hệ.',
            'to_month.after_or_equal' => 'Đến tháng không được trước từ tháng.',
        ];
    }

    public function attributes(): array
    {
        return [
            'full_name' => 'họ tên', 'relationship' => 'quan hệ', 'dob' => 'ngày sinh', 'tax_code' => 'MST người phụ thuộc',
            'id_number' => 'số CCCD', 'from_month' => 'từ tháng', 'to_month' => 'đến tháng', 'note' => 'ghi chú',
        ];
    }
}
