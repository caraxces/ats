<?php

namespace App\Http\Requests;

use App\Models\HrPost;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HrPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)->all());
        if ($this->has('pinned')) {
            $this->merge(['pinned' => filter_var($this->input('pinned'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false]);
        }
    }

    public function rules(): array
    {
        $req = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];
        $bound = $this->route('hrPost');
        $kind = $this->input('kind', $bound instanceof HrPost ? $bound->kind : null);

        $rules = [
            'kind' => $this->isMethod('post') ? ['required', Rule::in(HrPost::KINDS)] : ['prohibited'],
            'title' => [...$req, 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:50000'],
            'start_date' => [...$req, 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'pinned' => ['sometimes', 'boolean'],
        ];

        $kind = $kind ?? $this->input('kind');
        if ($kind === 'policy') {
            $rules['code'] = [...$req, 'string', 'max:64'];
            $rules['pinned'] = ['prohibited'];
        } elseif ($kind === 'notice') {
            $rules['code'] = ['prohibited'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            'code' => 'mã', 'title' => 'tiêu đề', 'body' => 'nội dung', 'start_date' => 'ngày bắt đầu',
            'end_date' => 'ngày kết thúc', 'kind' => 'loại', 'pinned' => 'ghim',
        ];
    }
}