<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Mẫu thư: tên, tiêu đề, nội dung (văn bản thuần có biến {{...}}). Mã mẫu chỉ đặt lúc tạo. */
class EmailTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // quyền đã kiểm ở middleware perm:mail,* + HR trong controller
    }

    protected function prepareForValidation(): void
    {
        $data = collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)->all();
        if (is_string($data['key'] ?? null)) {
            // Không dấu, không khoảng trắng: "Thử việc KQ" → thu_viec_kq.
            $data['key'] = Str::slug($data['key'], '_') ?: null;
        }
        foreach (['name', 'subject'] as $k) {
            if (is_string($data[$k] ?? null)) {
                $data[$k] = trim(preg_replace('/[\r\n]+/', ' ', $data[$k]));
            }
        }
        $this->merge($data);
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $req = $creating ? ['required'] : ['sometimes', 'required'];
        $rules = [
            'name' => [...$req, 'string', 'max:255'],
            'subject' => [...$req, 'string', 'max:500'],
            'body' => [...$req, 'string', 'max:50000'],
        ];
        if ($creating) {
            $rules['key'] = ['required', 'string', 'max:64', Rule::unique('email_templates', 'key')];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return ['key' => 'mã mẫu', 'name' => 'tên mẫu', 'subject' => 'tiêu đề', 'body' => 'nội dung'];
    }
}
