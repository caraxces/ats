<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Người phụ thuộc đăng ký giảm trừ gia cảnh thuế TNCN (chỉ HR xem/ghi). */
class EmployeeDependent extends Model
{
    use HasUuids;

    public const RELATIONSHIPS = ['Con', 'Vợ/Chồng', 'Cha', 'Mẹ', 'Khác'];

    protected $fillable = ['employee_id', 'full_name', 'relationship', 'dob', 'tax_code', 'id_number', 'from_month', 'to_month', 'note'];

    protected function casts(): array
    {
        return ['dob' => 'date:Y-m-d'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Còn được giảm trừ ở tháng hiện tại (chưa tới "đến tháng"). */
    public function isActive(): bool
    {
        $m = now()->format('Y-m');

        return (! $this->from_month || $this->from_month <= $m) && (! $this->to_month || $this->to_month >= $m);
    }
}
