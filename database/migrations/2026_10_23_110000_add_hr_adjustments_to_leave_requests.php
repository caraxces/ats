<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Số ngày HR chốt cho từng đơn (sổ "Data AL<năm>" trên Sheet: HR chỉnh số ngày hưởng lương / không lương sau khi duyệt,
 * vd tính vào phép dư năm trước, chuyển sang nghỉ ốm). Tách khỏi paid_days / unpaid_days của Form để đồng bộ Form
 * không bao giờ ghi đè chỉnh sửa của HR. Số ngày đã nghỉ = coalesce(hr_paid_days, paid_days, days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->decimal('hr_paid_days', 4, 1)->nullable()->after('unpaid_days');
            $table->decimal('hr_unpaid_days', 4, 1)->nullable()->after('hr_paid_days');
            $table->string('hr_adjust_note', 500)->nullable()->after('hr_unpaid_days');
            $table->timestamp('hr_adjusted_at')->nullable()->after('hr_adjust_note');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['hr_paid_days', 'hr_unpaid_days', 'hr_adjust_note', 'hr_adjusted_at']);
        });
    }
};
