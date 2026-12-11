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

    /** Loại giấy tờ nhân sự, đúng thứ tự hiển thị. */
    public const TYPES = [
        'cccd' => 'CCCD',
        'hinh_anh' => 'Hình ảnh',
        'so_yeu' => 'Sơ yếu lý lịch (CV)',
        'kham_sk_xin_viec' => 'Khám sức khỏe xin việc',
        'kham_suc_khoe' => 'Khám sức khỏe định kỳ',
        'bang_cap' => 'Bằng cấp / Chứng nhận',
        'danh_gia_pv' => 'Đánh giá phỏng vấn',
        'danh_gia_tv' => 'Đánh giá thử việc',
        'job_offer' => 'Job Offer',
        'bien_ban_ts' => 'Biên bản nhận tài sản',
        'hop_dong' => 'Hợp đồng đã ký',
        'bhxh' => 'Giấy tờ BHXH',
        'khac' => 'Khác',
    ];

    protected $fillable = ['employee_id', 'doc_type', 'file_path', 'file_name', 'note', 'expires_on', 'year', 'uploaded_at', 'uploaded_by'];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['expires_on' => 'date:Y-m-d', 'year' => 'integer', 'uploaded_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
