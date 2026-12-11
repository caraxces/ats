<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hồ sơ cá nhân nhạy cảm (CCCD, MST, BHXH, ngân hàng, địa chỉ) — chỉ HR/Quản trị (RLS emp_private_hr). */
class EmployeePrivate extends Model
{
    protected $table = 'employee_private';

    protected $primaryKey = 'employee_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public const CREATED_AT = null;

    public const GENDERS = ['Nam', 'Nữ', 'Khác'];

    /** Người trả thuế TNCN. */
    public const PIT_PAYERS = ['company' => 'Công ty', 'employee' => 'Nhân viên tự nộp'];

    public const MARITAL = ['Độc thân', 'Có gia đình', 'Ly hôn', 'Goá'];

    /** Các trường của PRIVATE_SPEC (app cũ + danh bạ HR). */
    public const FIELDS = [
        'dob', 'gender', 'personal_email', 'marital_status', 'id_number', 'id_issued_on', 'id_issued_by',
        'tax_code', 'social_insurance_no', 'health_insurance_place', 'dependents', 'pit_payer', 'bank_name', 'bank_branch',
        'bank_account', 'permanent_address', 'current_address', 'emergency_contact',
    ];

    protected $fillable = ['employee_id', ...self::FIELDS];

    protected function casts(): array
    {
        return ['dob' => 'date:Y-m-d', 'id_issued_on' => 'date:Y-m-d', 'dependents' => 'integer', 'updated_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
