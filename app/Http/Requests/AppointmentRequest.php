<?php

namespace App\Http\Requests;

use App\Models\Appointment;
use App\Services\Appointments;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Tạo / sửa lịch hẹn. Giờ nhập theo giờ VN ("2026-10-22T09:00"). Khách: tối đa 50, email hợp lệ, không trùng.
 * Quyền theo loại lịch (phỏng vấn: candidates.edit; loại khác: mail.create); sửa thì thêm người tổ chức / HR (controller).
 */
class AppointmentRequest extends FormRequest
{
    public const MAX_HOURS = 12;

    public function authorize(): bool
    {
        $kind = (string) $this->input('kind', 'interview');

        return Appointments::kindPerm($this->user(), array_key_exists($kind, Appointment::KINDS) ? $kind : 'other');
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException($this->input('kind', 'interview') === 'interview'
            ? 'Đặt lịch phỏng vấn cần quyền sửa ứng viên.' : 'Đặt lịch hẹn cần quyền tạo thư ở nhóm "Thư & Email".');
    }

    protected function prepareForValidation(): void
    {
        $d = $this->all();
        foreach (['title', 'location', 'description'] as $k) {
            if (is_string($d[$k] ?? null)) {
                $d[$k] = $k === 'description' ? trim(str_replace("\r\n", "\n", $d[$k])) : trim(preg_replace('/\s+/u', ' ', $d[$k]));
                if ($d[$k] === '') {
                    $d[$k] = null;
                }
            }
        }
        foreach (['candidate_id', 'job_id', 'employee_id'] as $k) {
            if (($d[$k] ?? null) === '') {
                $d[$k] = null;
            }
        }
        if (is_array($d['attendees'] ?? null)) {
            $seen = [];
            $out = [];
            foreach ($d['attendees'] as $x) {
                if (! is_array($x)) {
                    $out[] = $x; // để rule báo lỗi

                    continue;
                }
                $email = strtolower(trim((string) ($x['email'] ?? '')));
                if ($email === '' && trim((string) ($x['name'] ?? '')) === '') {
                    continue; // dòng trống
                }
                if ($email !== '' && isset($seen[$email])) {
                    continue; // trùng
                }
                $seen[$email] = true;
                $out[] = ['email' => $email, 'name' => trim((string) ($x['name'] ?? '')) ?: null, 'role' => $x['role'] ?? 'guest'];
            }
            $d['attendees'] = $out;
        }
        $this->merge($d);
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(array_keys(Appointment::KINDS))],
            'title' => ['nullable', 'required_unless:kind,interview', 'string', 'max:255'],
            'candidate_id' => ['nullable', 'required_if:kind,interview', 'uuid', Rule::exists('candidates', 'id')],
            'job_id' => ['nullable', 'uuid', Rule::exists('jobs', 'id')],
            'employee_id' => ['nullable', 'uuid', Rule::exists('employees', 'id')],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'location' => ['nullable', 'string', 'max:500'],
            'online' => ['sometimes', 'boolean'],
            'attendees' => ['nullable', 'array', 'max:'.Appointment::MAX_ATTENDEES],
            'attendees.*' => ['array'],
            'attendees.*.email' => ['required', 'string', 'max:254', 'regex:'.MailComposeRequest::EMAIL_RE, 'email:rfc'],
            'attendees.*.name' => ['nullable', 'string', 'max:255'],
            'attendees.*.role' => ['nullable', Rule::in(array_keys(Appointment::ROLES))],
            'description' => ['nullable', 'string', 'max:5000'],
            'send_updates' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->hasAny(['starts_at', 'ends_at'])) {
                return;
            }
            $s = Appointments::parseLocal($this->input('starts_at'));
            $e = Appointments::parseLocal($this->input('ends_at'));
            if ($s->diffInMinutes($e) > self::MAX_HOURS * 60) {
                $v->errors()->add('ends_at', 'Một lịch hẹn dài tối đa '.self::MAX_HOURS.' giờ.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'title.required_unless' => 'Cần nhập tiêu đề.',
            'candidate_id.required_if' => 'Lịch phỏng vấn cần chọn ứng viên.',
            'ends_at.after' => 'Giờ kết thúc phải sau giờ bắt đầu.',
            'attendees.max' => 'Tối đa '.Appointment::MAX_ATTENDEES.' khách mời.',
            'attendees.*.email.required' => 'Khách mời thứ :position chưa có email.',
            'attendees.*.email.regex' => 'Email khách mời chưa hợp lệ: :input',
            'attendees.*.email.email' => 'Email khách mời chưa hợp lệ: :input',
        ];
    }

    public function attributes(): array
    {
        return [
            'kind' => 'loại lịch', 'title' => 'tiêu đề', 'candidate_id' => 'ứng viên', 'job_id' => 'vị trí', 'employee_id' => 'nhân sự',
            'starts_at' => 'giờ bắt đầu', 'ends_at' => 'giờ kết thúc', 'location' => 'địa điểm', 'online' => 'họp trực tuyến',
            'attendees' => 'khách mời', 'attendees.*.email' => 'email khách mời', 'attendees.*.name' => 'tên khách mời',
            'attendees.*.role' => 'vai trò khách mời', 'description' => 'nội dung', 'send_updates' => 'gửi lời mời lịch',
        ];
    }
}
