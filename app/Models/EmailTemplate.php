<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Mẫu thư (offer letter, mời phỏng vấn, từ chối…). Nội dung dùng biến {{ten_bien}}, xem App\Services\MailTemplates. */
class EmailTemplate extends Model
{
    use HasUuids;

    public const CREATED_AT = null;

    /** Mẫu mà chương trình dùng trực tiếp (offer letter, mặc định khi soạn thư cho ứng viên) — không cho xoá. */
    public const SYSTEM_KEYS = ['offer_letter', 'interview_invite', 'rejection'];

    protected $fillable = ['key', 'name', 'subject', 'body'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    public function isSystem(): bool
    {
        return in_array($this->key, self::SYSTEM_KEYS, true);
    }

    public static function byKey(?string $key): ?self
    {
        return $key ? static::where('key', $key)->first() : null;
    }
}
