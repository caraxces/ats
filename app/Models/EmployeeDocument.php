<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Giấy tờ scan của nhân sự — chỉ HR/Quản trị (RLS emp_docs_hr).
 * file_path giữ định dạng kho `hr-docs` bên Supabase: "{employee_id}/{epoch_ms}-{tên đã làm sạch}";
 * trên đĩa `local` nằm ở "hr-docs/{file_path}".
 */
class EmployeeDocument extends Model
{
    use HasUuids;

    public $timestamps = false;

    /** DOC_TYPES của app cũ, đúng thứ tự. */
    public const TYPES = [
        'cccd' => 'CCCD/CMND',
        'hop_dong' => 'Hợp đồng đã ký',
        'bang_cap' => 'Bằng cấp / chứng chỉ',
        'so_yeu' => 'Sơ yếu lý lịch',
        'kham_suc_khoe' => 'Giấy khám sức khoẻ',
        'bhxh' => 'Giấy tờ BHXH',
        'khac' => 'Khác',
    ];

    protected $fillable = ['employee_id', 'doc_type', 'file_path', 'file_name', 'note', 'expires_on', 'uploaded_at', 'uploaded_by'];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['expires_on' => 'date:Y-m-d', 'uploaded_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
