<?php

namespace App\Http\Requests;

use App\Models\EmployeePrivate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PRIVATE_SPEC của app cũ (index.html:2011-2025). */
class EmployeePrivateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->only(EmployeePrivate::FIELDS))->map(function ($v) {
            if (! is_string($v)) {
                return $v;
            }
            $v = trim($v);

            return $v === '' ? null : $v;
        })->all());
    }

    public function rules(): array
    {
        $current = $this->route('employee')?->privateRecord?->gender;

        return [
            'dob' => ['nullable', 'date_format:Y-m-d'],
            'gender' => ['nullable', 'string', 'max:16', function ($attr, $value, $fail) use ($current) {
                if ($value !== null && ! in_array($value, EmployeePrivate::GENDERS, true) && $value !== $current) {
                    $fail('Giá trị :attribute không hợp lệ.');
                }
            }],
            'personal_email' => ['nullable', 'email', 'max:255'],
            'marital_status' => ['nullable', 'string', 'max:32', Rule::in(EmployeePrivate::MARITAL)],
            'id_number' => ['nullable', 'string', 'max:32'],
            'id_issued_on' => ['nullable', 'date_format:Y-m-d'],
            'id_issued_by' => ['nullable', 'string', 'max:255'],
            'tax_code' => ['nullable', 'string', 'max:32'], // giữ dạng chuỗi ("8123456789", số 0 đầu)
            'social_insurance_no' => ['nullable', 'string', 'max:32'],
            'health_insurance_place' => ['nullable', 'string', 'max:255'],
            'dependents' => ['nullable', 'integer', 'min:0', 'max:99'],
            'pit_payer' => ['nullable', Rule::in(array_keys(EmployeePrivate::PIT_PAYERS))],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_branch' => ['nullable', 'string', 'max:255'],
            'bank_account' => ['nullable', 'string', 'max:64'],
            'permanent_address' => ['nullable', 'string', 'max:2000'],
            'current_address' => ['nullable', 'string', 'max:2000'],
            'emergency_contact' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'dob' => 'ngày sinh', 'gender' => 'giới tính', 'personal_email' => 'email cá nhân',
            'marital_status' => 'tình trạng hôn nhân', 'id_number' => 'số CCCD/CMND', 'id_issued_on' => 'ngày cấp',
            'id_issued_by' => 'nơi cấp', 'tax_code' => 'mã số thuế cá nhân', 'social_insurance_no' => 'số sổ BHXH',
            'health_insurance_place' => 'nơi KCB ban đầu', 'dependents' => 'số người phụ thuộc', 'pit_payer' => 'người trả thuế TNCN',
            'bank_name' => 'ngân hàng', 'bank_branch' => 'chi nhánh ngân hàng', 'bank_account' => 'số tài khoản',
            'permanent_address' => 'hộ khẩu thường trú', 'current_address' => 'chỗ ở hiện tại',
            'emergency_contact' => 'liên hệ khẩn cấp',
        ];
    }
}
