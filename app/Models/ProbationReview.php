<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Đánh giá thử việc (app cũ: probation_reviews, index.html:1008-1047). */
class ProbationReview extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** Tiêu chí chấm điểm 1-5, giữ đúng khoá & nhãn CRITERIA của app cũ. */
    public const CRITERIA = [
        'chuyen_mon' => 'Chuyên môn / chất lượng công việc',
        'tien_do' => 'Tiến độ & khối lượng hoàn thành',
        'thai_do' => 'Thái độ, tinh thần trách nhiệm',
        'phoi_hop' => 'Phối hợp & giao tiếp',
        'tuan_thu' => 'Tuân thủ nội quy, giờ giấc',
    ];

    public const RESULTS = [
        'pass' => 'Đạt — ký chính thức',
        'extend' => 'Gia hạn thử việc',
        'fail' => 'Không đạt',
    ];

    protected $fillable = ['employee_id', 'review_date', 'reviewer', 'scores', 'total', 'result', 'strengths', 'improvements', 'note', 'confirmed_by', 'confirmed_at'];

    protected function casts(): array
    {
        return ['review_date' => 'date:Y-m-d', 'scores' => 'array', 'total' => 'float', 'confirmed_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** Điểm trung bình các tiêu chí đã chấm, làm tròn 1 chữ số (app cũ: round(mean×10)/10); chưa chấm → null. */
    public static function totalOf(array $scores): ?float
    {
        $vals = array_values(array_filter($scores, fn ($v) => $v !== null && $v !== ''));

        return $vals ? round(array_sum($vals) / count($vals), 1) : null;
    }
}
