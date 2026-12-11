<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Một bài làm (kiểm tra / báo cáo / góp ý) của nhân sự mới — định nghĩa câu hỏi ở App\Support\NewHireForms. */
class NewHireForm extends Model
{
    use HasUuids;

    protected $table = 'newhire_forms';

    protected $fillable = ['employee_id', 'form_code', 'answers', 'grades', 'score', 'status', 'grader_note',
        'filled_by', 'respondent_email', 'graded_by', 'submitted_at', 'graded_at', 'ai_review'];

    /** Gợi ý AI so với đáp án: chỉ trả cho người chấm (makeVisible ở controller). */
    protected $hidden = ['ai_review'];

    protected function casts(): array
    {
        return ['answers' => 'array', 'grades' => 'array', 'score' => 'float', 'ai_review' => 'array', 'submitted_at' => 'datetime', 'graded_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
