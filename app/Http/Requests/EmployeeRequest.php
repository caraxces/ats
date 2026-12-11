<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\JobOpening;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** EMP_SPEC của app cũ (index.html:745-760). Quyền đã kiểm ở middleware perm:employees,* + controller (is_hr). */
class EmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Chuỗi rỗng từ form = không có giá trị; cắt khoảng trắng hai đầu như readFields của app cũ.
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
        $create = $this->isMethod('post');
        /** @var Employee|null $current */
        $current = $this->route('employee');

        // Ô chọn có giá trị đang lưu ngoài danh sách (nhập từ Excel) thì gửi lại đúng giá trị đó: vẫn nhận.
        $keepOrIn = fn (string $field, array $list) => function ($attr, $value, $fail) use ($current, $field, $list) {
            if ($value !== null && ! in_array($value, $list, true) && $value !== $current?->{$field}) {
                $fail('Giá trị :attribute không hợp lệ.');
            }
        };

        return [
            'full_name' => [...($create ? ['required'] : ['sometimes', 'required']), 'string', 'max:255'],
            'employee_code' => ['nullable', 'string', 'max:64',
                Rule::unique('employees', 'employee_code')->ignore($current?->getKey())],
            'title' => ['nullable', 'string', 'max:255'],
            'level' => ['nullable', 'string', 'max:64'], // tự do như app cũ (Excel ghi gì cũng giữ)
            'department' => ['nullable', 'string', 'max:255'],
            'business_unit' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'manager_id' => ['nullable', 'uuid', Rule::exists('employees', 'id')],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'employment_type' => ['nullable', 'string', 'max:32', $keepOrIn('employment_type', JobOpening::EMPLOYMENT_TYPES)],
            'status' => ['sometimes', 'required', Rule::in(Employee::STATUSES)],
            'location' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:20000'],
        ];
    }

    public function messages(): array
    {
        return ['employee_code.unique' => 'Mã nhân viên đã được dùng cho nhân sự khác.'];
    }

    public function attributes(): array
    {
        return [
            'full_name' => 'họ tên', 'employee_code' => 'mã nhân viên', 'title' => 'chức danh', 'level' => 'cấp bậc',
            'department' => 'phòng ban', 'business_unit' => 'ngành hàng / BU', 'email' => 'email công ty',
            'phone' => 'điện thoại', 'manager_id' => 'quản lý trực tiếp', 'start_date' => 'ngày vào làm',
            'employment_type' => 'loại hình', 'status' => 'trạng thái', 'location' => 'nơi làm việc', 'note' => 'ghi chú',
        ];
    }
}
