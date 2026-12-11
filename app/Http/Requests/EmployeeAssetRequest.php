<?php

namespace App\Http\Requests;

use App\Models\EmployeeAsset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Tài sản bàn giao; employee_id lấy từ route, không nhận từ body. */
class EmployeeAssetRequest extends FormRequest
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
        $stored = $this->route('asset');
        $stored = $stored instanceof EmployeeAsset ? $stored : null;
        $received = ['date_format:Y-m-d'];
        $returned = ['nullable', 'date_format:Y-m-d'];
        // PATCH chỉ gửi một trong hai ngày thì so với giá trị đang lưu.
        if ($this->has('received_on')) {
            $returned[] = 'after_or_equal:received_on';
            if ($stored?->returned_on && ! $this->has('returned_on')) {
                $received[] = 'before_or_equal:'.$stored->returned_on->format('Y-m-d');
            }
        } elseif ($stored?->received_on) {
            $returned[] = 'after_or_equal:'.$stored->received_on->format('Y-m-d');
        }

        return [
            'asset_type' => [...$req, Rule::in(array_keys(EmployeeAsset::TYPES))],
            'brand' => ['nullable', 'string', 'max:255'],
            'serial_no' => ['nullable', 'string', 'max:255'],
            'asset_code' => ['nullable', 'string', 'max:255'],
            'received_on' => [...$req, ...$received],
            'returned_on' => $returned,
            'note' => ['nullable', 'string', 'max:20000'],
        ];
    }

    public function messages(): array
    {
        return [
            'asset_type.required' => 'Chọn loại tài sản.',
            'received_on.required' => 'Nhập ngày nhận tài sản.',
            'received_on.before_or_equal' => 'Ngày nhận không được sau ngày trả.',
            'returned_on.after_or_equal' => 'Ngày trả không được trước ngày nhận.',
        ];
    }

    public function attributes(): array
    {
        return [
            'asset_type' => 'loại tài sản', 'brand' => 'hãng', 'serial_no' => 'số seri', 'asset_code' => 'mã tài sản',
            'received_on' => 'ngày nhận', 'returned_on' => 'ngày trả', 'note' => 'ghi chú',
        ];
    }
}
