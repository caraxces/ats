<?php

namespace App\Http\Requests;

use App\Models\LeaveRequest;
use App\Services\LeaveRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/** Form tạo/sửa đơn nghỉ (leaveForm của app cũ, index.html:1931-1958). */
class LeaveFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // quyền module ở middleware perm:leave,*; phạm vi bản ghi ở LeaveController
    }

    protected function prepareForValidation(): void
    {
        // App cũ kiểm việc này trước mọi thứ khác: tài khoản chưa gắn hồ sơ thì không có đơn "của mình".
        $u = $this->user();
        if (! $u->isHr() && ! $u->employee_id) {
            throw new HttpResponseException(response()->json(['message' => LeaveRules::NO_EMPLOYEE, 'code' => 'no_employee'], 422));
        }
        $this->merge(collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)->all());
    }

    public function rules(): array
    {
        $hr = $this->user()->isHr();

        return [
            // Người không phải HR luôn tạo/sửa đơn cho chính mình — trường này bị bỏ qua.
            'employee_id' => $hr ? ['required', 'uuid', Rule::exists('employees', 'id')] : ['nullable'],
            'type_key' => ['required', 'string', Rule::exists('leave_types', 'key')],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'days' => ['nullable', 'numeric', 'min:0', 'max:999.9'],
            'reason' => ['nullable', 'string', 'max:5000'],
            // Chỉ HR đổi trạng thái qua form (app cũ: ô "Trạng thái" chỉ HR thấy khi sửa).
            'status' => $hr ? ['sometimes', 'nullable', Rule::in(array_keys(LeaveRequest::STATUSES))] : ['nullable'],
        ];
    }

    public function messages(): array
    {
        return [
            'start_date.required' => 'Chọn ngày bắt đầu và kết thúc',
            'end_date.required' => 'Chọn ngày bắt đầu và kết thúc',
            'end_date.after_or_equal' => 'Ngày kết thúc phải sau ngày bắt đầu',
            'type_key.exists' => 'Loại nghỉ không có trong danh mục.',
            'employee_id.required' => 'Chọn nhân sự.',
        ];
    }

    public function attributes(): array
    {
        return [
            'employee_id' => 'nhân sự', 'type_key' => 'loại nghỉ', 'start_date' => 'từ ngày', 'end_date' => 'đến ngày',
            'days' => 'số ngày', 'reason' => 'lý do', 'status' => 'trạng thái',
        ];
    }
}
