<?php

namespace App\Http\Requests;

use App\Models\JobOpening;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class JobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // quyền đã kiểm ở middleware perm:jobs,*
    }

    protected function prepareForValidation(): void
    {
        // Chuỗi rỗng từ form = không có giá trị.
        $this->merge(collect($this->all())->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)->all());
    }

    public function rules(): array
    {
        // Mảng quy tắc: mỗi phần tử một quy tắc ('sometimes|required' trong mảng sẽ không được hiểu → lỗi 500).
        $req = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];
        $jobId = $this->route('job')?->id;

        return [
            'title' => [...$req, 'string', 'max:255'],
            'title_en' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'dept_code' => ['nullable', 'string', 'max:16'],
            'position_no' => ['nullable', 'string', 'size:2', 'regex:/^\d{2}$/'],
            'level_code' => ['nullable', 'string', 'max:16'],
            'position_code' => ['nullable', 'string', 'max:64', Rule::unique('jobs', 'position_code')->ignore($jobId)],
            'report_to' => ['nullable', 'string', 'max:255'],
            'started_on' => ['nullable', 'date_format:Y-m-d'],
            'ended_on' => ['nullable', 'date_format:Y-m-d'],
            'country' => ['nullable', Rule::in(JobOpening::COUNTRIES)],
            'position_status' => ['nullable', Rule::in(JobOpening::POSITION_STATUSES)],
            'headcount' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'location' => ['nullable', 'string', 'max:255'],
            'employment_type' => ['nullable', Rule::in(JobOpening::EMPLOYMENT_TYPES)],
            'hiring_manager' => ['nullable', 'string', 'max:255'],
            'salary_range' => ['nullable', 'string', 'max:255'],
            'target_date' => ['nullable', 'date_format:Y-m-d'],
            'is_open' => ['sometimes', 'boolean'],
            'jd_summary' => ['nullable', 'string', 'max:20000'],
            'jd_responsibilities' => ['nullable', 'string', 'max:20000'],
            'jd_requirements' => ['nullable', 'string', 'max:20000'],
            'jd_benefits' => ['nullable', 'string', 'max:20000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'title' => 'vị trí công việc',
            'title_en' => 'job position',
            'department' => 'bộ phận',
            'dept_code' => 'dept',
            'position_no' => 'no',
            'level_code' => 'level',
            'position_code' => 'mã vị trí',
            'report_to' => 'report to',
            'started_on' => 'ngày bắt đầu',
            'ended_on' => 'ngày kết thúc',
            'country' => 'quốc gia',
            'position_status' => 'trạng thái vị trí',
            'headcount' => 'số lượng cần tuyển',
            'location' => 'nơi làm việc',
            'employment_type' => 'loại hình',
            'target_date' => 'hạn tuyển xong',
        ];
    }
}