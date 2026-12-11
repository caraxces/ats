<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lịch sử email soạn từ app (bảng `email_log`, giữ tên như Supabase). */
class EmailLog extends Model
{
    use HasUuids;

    protected $table = 'email_log';

    public const UPDATED_AT = null;

    /**
     * gmail = mở Gmail soạn sẵn · gmail_api = máy chủ gửi bằng Gmail của người dùng (đã kết nối Google)
     * · smtp = máy chủ gửi qua Laravel Mail · resend = kênh gửi của app cũ (chỉ còn trong dữ liệu cũ).
     */
    public const CHANNELS = ['gmail', 'gmail_api', 'smtp', 'resend'];

    public const STATUSES = ['draft' => 'Nháp', 'opened_in_gmail' => 'Đã mở Gmail', 'sent' => 'Đã gửi', 'failed' => 'Lỗi'];

    protected $fillable = [
        'candidate_id', 'employee_id', 'offer_id', 'template_key', 'to_email', 'cc_email', 'subject', 'body',
        'channel', 'status', 'error', 'created_by',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
