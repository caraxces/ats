<?php

namespace App\Models;

use App\Services\EmployeePhotos;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Hồ sơ nhân sự. Màn hình nhập/sửa thuộc module Hồ sơ nhân sự. */
class Employee extends Model
{
    use HasUuids;

    public const STATUSES = ['probation', 'active', 'left'];

    public const STATUS_LABELS = ['probation' => 'Thử việc', 'active' => 'Chính thức', 'left' => 'Đã nghỉ'];

    /** Lựa chọn của ô "Cấp bậc" (app cũ). Giá trị khác (nhập từ Excel) vẫn được giữ nguyên. */
    public const LEVELS = ['Director', 'Manager', 'Leader', 'Staff', 'Intern'];

    protected $fillable = [
        'full_name', 'employee_code', 'title', 'level', 'department', 'business_unit', 'email', 'phone',
        'manager_id', 'start_date', 'employment_type', 'status', 'location', 'note',
    ];

    /** Đường dẫn file nội bộ — chỉ API ảnh đọc. */
    protected $hidden = ['photo_path'];

    protected $appends = ['photo_url'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d'];
    }

    /**
     * Bất biến kiểm ở mọi đường ghi (form, Excel): mã nhân viên không trùng người khác (unique index bên
     * Supabase), không tự làm quản lý của mình, không tạo vòng lặp quản lý (app cũ chỉ cảnh báo ở sơ đồ).
     * Ném ValidationException → 422, và huỷ cả lần nhập Excel (chạy trong transaction).
     */
    protected static function booted(): void
    {
        static::saving(function (Employee $e) {
            if ($e->isDirty('employee_code') && $e->employee_code !== null && $e->employee_code !== '') {
                $other = static::where('employee_code', $e->employee_code)
                    ->when($e->exists, fn ($q) => $q->whereKeyNot($e->getKey()))->first(['id', 'full_name']);
                if ($other) {
                    throw ValidationException::withMessages(['employee_code' => "Mã nhân viên \"{$e->employee_code}\" đã dùng cho nhân sự {$other->full_name}."]);
                }
            }
            if ($e->isDirty('manager_id') && $e->manager_id !== null && $e->exists) {
                $chain = $e->managerChain($e->manager_id);
                if ($chain !== null) {
                    throw ValidationException::withMessages(['manager_id' => $chain]);
                }
            }
        });
    }

    /** Đi ngược chuỗi quản lý từ $managerId; gặp lại chính nhân sự này → mô tả vòng lặp, không thì null. */
    private function managerChain(string $managerId): ?string
    {
        if ($managerId === $this->getKey()) {
            return "{$this->full_name} không thể là quản lý trực tiếp của chính mình.";
        }
        $names = [$this->full_name];
        $seen = [];
        $cur = $managerId;
        while ($cur !== null && ! isset($seen[$cur])) {
            $seen[$cur] = true;
            $m = static::whereKey($cur)->first(['id', 'full_name', 'manager_id']);
            if (! $m) {
                return null;
            }
            $names[] = $m->full_name;
            if ($m->manager_id === $this->getKey()) {
                $names[] = $this->full_name;

                return 'Quản lý trực tiếp tạo thành vòng lặp: '.implode(' → ', $names).'.';
            }
            $cur = $m->manager_id;
        }

        return null; // vòng lặp có sẵn phía trên, không chứa nhân sự này
    }

    /** Xếp theo tên kiểu tiếng Việt (Đ sau D), không phụ thuộc collation của DB (SQLite/MariaDB/Postgres khác nhau). */
    public static function sortByName(Collection $rows): Collection
    {
        if (! class_exists(\Collator::class)) {
            return $rows->values();
        }
        $coll = new \Collator('vi_VN');

        return $rows->sort(fn ($a, $b) => $coll->compare((string) $a->full_name, (string) $b->full_name) ?: strcmp((string) $a->id, (string) $b->id))->values();
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function privateRecord(): HasOne
    {
        return $this->hasOne(EmployeePrivate::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(EmployeeAsset::class);
    }

    /** Thư mục giấy tờ trên đĩa (storage/app/private/hr-docs/{id}). */
    public function docsFolder(): string
    {
        return 'hr-docs/'.$this->getKey();
    }

    /** URL API có ?v= để trình duyệt cache được nhưng đổi khi thay ảnh. */
    protected function photoUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            if (! $this->photo_path) {
                return null;
            }
            $v = EmployeePhotos::versionFromPath($this->photo_path);
            if ($v === null) {
                return null;
            }

            return '/api/employees/'.$this->getKey().'/photo?v='.$v;
        });
    }
}
