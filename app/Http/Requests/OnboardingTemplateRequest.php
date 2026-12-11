<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class OnboardingTemplateRequest extends FormRequest
{
    /** Quyền ma trận ở middleware perm:onboarding,*; ghi mẫu chỉ HR/Quản trị (RLS ob_templates_rw của app cũ). */
    public function authorize(): bool
    {
        return (bool) $this->user()?->isHr();
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException('Chỉ HR/Quản trị được sửa mẫu checklist onboarding.');
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');
        if (is_array($items)) {
            // Dòng trống hoàn toàn (giao diện thêm dòng nhưng chưa gõ) thì bỏ qua.
            $items = array_values(array_filter($items, fn ($it) => is_array($it)
                && collect($it)->except(['sort_order', 'day_offset'])->filter(fn ($v) => trim((string) $v) !== '')->isNotEmpty()));
            $this->merge(['items' => $items]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('post') ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'department' => ['sometimes', 'nullable', 'string', 'max:255'],
            'items' => ['sometimes', 'array', 'max:200'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.owner_role' => ['nullable', 'string', 'max:255'],
            'items.*.day_offset' => ['nullable', 'integer', 'min:-365', 'max:730'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:-100000', 'max:100000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'tên mẫu', 'department' => 'phòng ban', 'items' => 'danh sách việc',
            'items.*.title' => 'việc cần làm', 'items.*.owner_role' => 'người phụ trách',
            'items.*.day_offset' => 'số ngày so với ngày bắt đầu', 'items.*.sort_order' => 'thứ tự',
        ];
    }
}
