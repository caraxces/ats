<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Loại nghỉ phép (app cũ: leave_types). Ai cũng đọc được; chỉ HR thêm/sửa/xoá. */
class LeaveType extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['key', 'label', 'paid', 'default_days', 'sort_order'];

    /** Danh mục mặc định — đúng dữ liệu Supabase (đối chiếu 2026-10-21). Phép năm 12 ngày (selftest I1). */
    public const DEFAULTS = [
        ['key' => 'annual', 'label' => 'Phép năm', 'paid' => true, 'default_days' => 12, 'sort_order' => 1],
        ['key' => 'sick', 'label' => 'Nghỉ ốm (có BHXH)', 'paid' => true, 'default_days' => 30, 'sort_order' => 2],
        ['key' => 'unpaid', 'label' => 'Nghỉ không lương', 'paid' => false, 'default_days' => 0, 'sort_order' => 3],
        ['key' => 'wedding', 'label' => 'Nghỉ cưới', 'paid' => true, 'default_days' => 3, 'sort_order' => 4],
        ['key' => 'bereavement', 'label' => 'Nghỉ tang', 'paid' => true, 'default_days' => 3, 'sort_order' => 5],
        ['key' => 'maternity', 'label' => 'Thai sản', 'paid' => true, 'default_days' => 180, 'sort_order' => 6],
        ['key' => 'wfh', 'label' => 'Làm việc từ xa', 'paid' => true, 'default_days' => 0, 'sort_order' => 7],
        // Thêm khi đồng bộ Google Form nghỉ phép (2026-10-22) — các lựa chọn có trên Form mà danh mục cũ chưa có.
        ...self::FORM_TYPES,
    ];

    /** Loại nghỉ mới theo Google Form "Time Off Request" (migration 2026_10_22_120000 cũng chèn vào DB đang chạy). */
    public const FORM_TYPES = [
        ['key' => 'women_benefit', 'label' => 'Quyền lợi phụ nữ', 'paid' => true, 'default_days' => 0, 'sort_order' => 8],
        ['key' => 'comp_off', 'label' => 'Nghỉ bù', 'paid' => true, 'default_days' => 0, 'sort_order' => 9],
        ['key' => 'business_trip', 'label' => 'Công tác', 'paid' => true, 'default_days' => 0, 'sort_order' => 10],
        ['key' => 'overtime', 'label' => 'Làm thêm giờ', 'paid' => true, 'default_days' => 0, 'sort_order' => 11],
    ];

    /** Loại không tính bằng ngày nghỉ — số ngày được phép bằng 0 (giờ làm thêm, thời gian quyền lợi phụ nữ). */
    public const ZERO_DAY_TYPES = ['overtime', 'women_benefit'];

    protected function casts(): array
    {
        return ['paid' => 'boolean', 'default_days' => 'float', 'sort_order' => 'integer'];
    }

    /** Thêm các loại mặc định còn thiếu (không đụng loại đã có). Gọi từ seeder. */
    public static function seedDefaults(): void
    {
        DB::table('leave_types')->insertOrIgnore(self::DEFAULTS);
    }

    public static function ordered()
    {
        return static::orderBy('sort_order')->orderBy('label');
    }
}
