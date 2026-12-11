<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bản sao lưu: 31 ô, ô = ngày trong tháng (giờ Việt Nam). Cột `data` là JSON toàn bộ dữ liệu — không trả ra danh sách. */
class Backup extends Model
{
    protected $primaryKey = 'slot';

    public $incrementing = false;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = ['slot', 'taken_at', 'row_counts', 'data', 'taken_by'];

    protected $hidden = ['data'];

    protected function casts(): array
    {
        return ['slot' => 'integer', 'taken_at' => 'datetime', 'row_counts' => 'array'];
    }

    public function taker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by');
    }
}
