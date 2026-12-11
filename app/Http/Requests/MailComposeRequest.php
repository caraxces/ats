<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Thư đã soạn (mở Gmail hoặc gửi từ máy chủ). Kiểm như app cũ + edge function send-email:
 * người nhận đúng định dạng, có tiêu đề; gửi từ máy chủ thì nội dung không được quá ngắn.
 */
class MailComposeRequest extends FormRequest
{
    public const EMAIL_RE = '/^[^@\s]+@[^@\s.]+\.[^@\s]+$/';

    /** Nội dung tối thiểu khi máy chủ gửi (send-email cũ: "ngan" bị từ chối, 20 ký tự được). */
    public const MIN_BODY = 10;

    public function authorize(): bool
    {
        return true; // perm:mail,create ở route + HR trong controller
    }

    protected function prepareForValidation(): void
    {
        $data = $this->all();
        foreach (['to', 'cc', 'subject', 'template_key'] as $k) {
            if (is_string($data[$k] ?? null)) {
                // Tiêu đề / địa chỉ một dòng: bỏ xuống dòng (chặn chèn header).
                $data[$k] = trim(preg_replace('/[\r\n]+/', ' ', $data[$k]));
                if ($data[$k] === '') {
                    $data[$k] = null;
                }
            }
        }
        foreach (['candidate_id', 'employee_id', 'offer_id'] as $k) {
            if (($data[$k] ?? null) === '') {
                $data[$k] = null;
            }
        }
        if (is_string($data['body'] ?? null)) {
            $data['body'] = str_replace("\r\n", "\n", $data['body']);
        }
        $this->merge($data);
    }

    public function rules(): array
    {
        $server = $this->routeIs('api.mail.send');

        return [
            'to' => ['required', 'string', 'max:254', 'regex:'.self::EMAIL_RE, ...($server ? ['email:rfc'] : [])],
            'cc' => ['nullable', 'string', 'max:500', function ($attr, $value, $fail) {
                foreach (self::splitAddresses($value) as $a) {
                    if (! preg_match(self::EMAIL_RE, $a) || ! filter_var($a, FILTER_VALIDATE_EMAIL)) {
                        $fail('CC có địa chỉ chưa hợp lệ: '.$a);

                        return;
                    }
                }
            }],
            'subject' => ['required', 'string', 'max:500'],
            'body' => $server ? ['required', 'string', 'min:'.self::MIN_BODY, 'max:50000'] : ['nullable', 'string', 'max:50000'],
            'template_key' => ['nullable', 'string', 'max:64'],
            'candidate_id' => ['nullable', 'uuid', Rule::exists('candidates', 'id')],
            'employee_id' => ['nullable', 'uuid', Rule::exists('employees', 'id')],
            'offer_id' => ['nullable', 'uuid', Rule::exists('offers', 'id')],
        ];
    }

    public function messages(): array
    {
        return [
            'to.required' => 'Email người nhận chưa hợp lệ.',
            'to.regex' => 'Email người nhận chưa hợp lệ.',
            'to.email' => 'Email người nhận chưa hợp lệ.',
            'subject.required' => 'Chưa có tiêu đề.',
            'body.required' => 'Nội dung thư đang trống.',
            'body.min' => 'Nội dung thư quá ngắn (tối thiểu '.self::MIN_BODY.' ký tự).',
        ];
    }

    public function attributes(): array
    {
        return ['to' => 'người nhận', 'cc' => 'CC', 'subject' => 'tiêu đề', 'body' => 'nội dung', 'template_key' => 'mẫu thư',
            'candidate_id' => 'ứng viên', 'employee_id' => 'nhân sự', 'offer_id' => 'offer'];
    }

    /** "a@x.com, b@y.com; c@z.com" → danh sách địa chỉ. */
    public static function splitAddresses(?string $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;]+/', (string) $s)), fn ($a) => $a !== ''));
    }
}
