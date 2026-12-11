<?php

use App\Models\LeaveType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Đồng bộ đơn nghỉ từ Google Form / Sheet "Time Off Request (Responses)".
 *
 * - leave_requests: thêm các trường của Form (nguồn, giờ, ngày hưởng lương / không lương / công tác, làm thêm giờ,
 *   quyền lợi phụ nữ, email quản lý duyệt…). Đơn tạo trong app giữ nguyên (source = app, các cột mới để trống).
 *   `days` decimal(4,1) đủ (tối đa trên Sheet thật là 8).
 * - leave_sheet_rows: bảng tạm mỗi dòng Sheet một bản ghi, khoá nguồn ổn định = hash(tab | timestamp | email)
 *   (không dùng số dòng), để chạy lại không nhân đôi, biết dòng nào bị sửa / bị xoá / chưa khớp nhân sự.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->string('source', 8)->default('app');
            $table->string('source_ref', 64)->nullable()->unique();
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->decimal('paid_days', 4, 1)->nullable();
            $table->decimal('unpaid_days', 4, 1)->nullable();
            $table->decimal('trip_days', 4, 1)->nullable();
            $table->decimal('ot_hours', 5, 2)->nullable();
            $table->string('ot_kind', 100)->nullable();
            $table->string('ot_pay', 100)->nullable();
            $table->string('women_benefit', 100)->nullable();
            $table->string('paid_kind', 100)->nullable();      // nguyên văn "Loại nghỉ hưởng lương" trên Form
            $table->string('unpaid_reason', 255)->nullable();
            $table->string('trip_reason', 255)->nullable();
            $table->string('other_reason', 255)->nullable();
            $table->string('form_department', 64)->nullable();
            $table->string('submitter_email')->nullable();
            $table->text('approver_emails')->nullable();       // JSON mảng email thường, đã chuẩn hoá
            $table->timestamp('submitted_at')->nullable();
            $table->index('source');
        });

        Schema::create('leave_sheet_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('source_key', 64)->unique();
            $table->string('tab', 100);
            $table->unsignedInteger('row_number')->nullable();
            $table->json('raw')->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->string('match_status', 16)->default('unmatched')->index(); // imported|unmatched|ignored|removed|error
            $table->foreignUuid('leave_request_id')->nullable()->constrained('leave_requests')->nullOnDelete();
            $table->string('emp_code', 64)->nullable();
            $table->string('emp_email')->nullable();
            $table->string('emp_name')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->text('error')->nullable();
            $table->json('warnings')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('ignored_at')->nullable();
            $table->uuid('ignored_by')->nullable();
            $table->boolean('writeback_pending')->default(false)->index();
            $table->text('writeback_error')->nullable();
            $table->timestamp('written_back_at')->nullable();
            $table->timestamps();
            $table->index(['tab', 'row_number']);
        });

        // Loại nghỉ có trên Form mà danh mục chưa có (không đụng loại đã có).
        DB::table('leave_types')->insertOrIgnore(LeaveType::FORM_TYPES);
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_sheet_rows');
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropUnique(['source_ref']);
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'source_ref', 'start_time', 'end_time', 'paid_days', 'unpaid_days', 'trip_days',
                'ot_hours', 'ot_kind', 'ot_pay', 'women_benefit', 'paid_kind', 'unpaid_reason', 'trip_reason', 'other_reason',
                'form_department', 'submitter_email', 'approver_emails', 'submitted_at']);
        });
    }
};
