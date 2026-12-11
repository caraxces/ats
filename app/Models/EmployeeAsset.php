<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tài sản bàn giao cho nhân sự (chỉ HR xem/ghi). */
class EmployeeAsset extends Model
{
    use HasUuids;

    public const TYPES = [
        'laptop' => 'Laptop',
        'desktop' => 'Desktop',
        'sac' => 'Sạc (charger)',
        'man_hinh' => 'Màn hình',
        'chuot' => 'Chuột',
        'ban_phim' => 'Bàn phím',
        'khac' => 'Khác',
    ];

    protected $fillable = ['employee_id', 'asset_type', 'brand', 'serial_no', 'asset_code', 'received_on', 'returned_on', 'note'];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d', 'returned_on' => 'date:Y-m-d'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
