<?php

namespace App\Http\Requests;

use App\Models\Contract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** CON_SPEC của app cũ (index.html:966-976). */
class ContractRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->all())->map(function ($v) {
            if (! is_string($v)) {
                return $v;
            }
            $v = trim($v);

            return $v === '' ? null : $v;
        })->all());
    }

    public function rules(): array
    {
        $req = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            'employee_id' => [...$req, 'uuid', Rule::exists('employees', 'id')],
            'contract_no' => ['nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'required', Rule::in(array_keys(Contract::TYPES))],
            'status' => ['sometimes', 'required', Rule::in(array_keys(Contract::STATUSES))],
            'signed_date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'], // trống = không xác định thời hạn
            'base_salary' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'note' => ['nullable', 'string', 'max:20000'],
        ];
    }

    public function messages(): array
    {
        return ['employee_id.required' => 'Chọn nhân sự.'];
    }

    public function attributes(): array
    {
        return [
            'employee_id' => 'nhân sự', 'contract_no' => 'số hợp đồng', 'type' => 'loại hợp đồng', 'status' => 'trạng thái',
            'signed_date' => 'ngày ký', 'start_date' => 'ngày hiệu lực', 'end_date' => 'ngày hết hạn',
            'base_salary' => 'lương cơ bản', 'note' => 'ghi chú',
        ];
    }
}
