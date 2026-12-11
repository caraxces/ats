<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Thêm/sửa loại nghỉ (bảng leave_types). Mã loại không đổi được sau khi tạo (đơn và hạn mức tham chiếu nó). */
class LeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // HR + perm:leave,create|edit kiểm ở LeaveTypeController
    }

    protected function prepareForValidation(): void
    {
        $data = collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)->all();
        if (is_string($data['key'] ?? null)) {
            $data['key'] = mb_strtolower(trim($data['key']));
        }
        $this->merge($data);
    }

    public function rules(): array
    {
        $create = $this->isMethod('post');

        return [
            'key' => $create ? ['required', 'string', 'max:32', 'regex:/^[a-z0-9_]+$/', Rule::unique('leave_types', 'key')] : ['prohibited'],
            'label' => [...($create ? ['required'] : ['sometimes', 'required']), 'string', 'max:255'],
            'paid' => ['sometimes', 'boolean'],
            'default_days' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999.9'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'key.regex' => 'Mã loại nghỉ chỉ gồm chữ thường không dấu, số và dấu gạch dưới (vd: annual).',
            'key.prohibited' => 'Không đổi được mã loại nghỉ đã tạo.',
        ];
    }

    public function attributes(): array
    {
        return ['key' => 'mã loại nghỉ', 'label' => 'tên loại nghỉ', 'paid' => 'có lương', 'default_days' => 'số ngày mặc định', 'sort_order' => 'thứ tự'];
    }
}
