<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;

/** Hợp đồng lao động (chỉ HR; nhân sự đã gắn tài khoản xem được hợp đồng của chính mình). */
class Contract extends Model
{
    use HasUuids, SoftDeletes;

    public const UPDATED_AT = null;

    /** Loại hợp đồng — nhãn đúng CONTRACT_TYPES của app cũ. */
    public const TYPES = [
        'thu_viec' => 'Thử việc',
        'xd_12' => 'Xác định 12 tháng',
        'xd_24' => 'Xác định 24 tháng',
        'khong_xd' => 'Không xác định thời hạn',
        'thoi_vu' => 'Thời vụ / dịch vụ',
    ];

    public const STATUSES = [
        'draft' => 'Nháp',
        'active' => 'Hiệu lực',
        'progress' => 'Progress',
        'expired' => 'Hết hạn',
        'terminated' => 'Đã chấm dứt',
    ];

    /** Cột suy ra từ employee khi xuất Excel — bỏ qua khi Importer::write() nạp lại. */
    public const IMPORT_IGNORED = ['emp_code', 'emp_title', 'emp_department'];

    protected $fillable = [
        'employee_id', 'contract_no', 'doc_date', 'doc_name', 'type', 'category', 'pic', 'doc_seg',
        'start_date', 'end_date', 'signed_date', 'received_date', 'contract_title', 'contract_dept',
        'base_salary', 'status', 'file_path', 'file_name', 'file_uploaded_at', 'note',
    ];

    protected $hidden = ['file_path'];

    protected $appends = ['has_file'];

    protected function casts(): array
    {
        return [
            'doc_date' => 'date:Y-m-d', 'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d',
            'signed_date' => 'date:Y-m-d', 'received_date' => 'date:Y-m-d',
            'base_salary' => 'integer',
            'file_uploaded_at' => 'datetime',
        ];
    }

    public function fill(array $attributes): static
    {
        return parent::fill(Arr::except($attributes, self::IMPORT_IGNORED));
    }

    /** Có file đính kèm trên kho (không lộ file_path ra JSON). */
    protected function hasFile(): Attribute
    {
        return Attribute::get(fn () => filled($this->file_path));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Phạm vi đọc theo RLS cũ: contracts_rw (is_hr) + contracts_self_read (employee_id = my_employee_id).
     * HR xem toàn bộ khi có quyền contracts.view; mọi người luôn xem được hợp đồng của chính mình.
     */
    public function scopeVisibleTo(Builder $q, User $u): Builder
    {
        if ($u->isHr() && $u->hasPerm('contracts', 'view')) {
            return $q;
        }

        return $u->employee_id ? $q->where('employee_id', $u->employee_id) : $q->whereRaw('1 = 0');
    }

    /** Hết hạn null = không xác định thời hạn: xếp cuối (app cũ: order end_date, nullsFirst false). */
    public function scopeOrderByEnd(Builder $q): Builder
    {
        return $q->orderByRaw('end_date is null')->orderBy('end_date')->orderBy('id');
    }
}
