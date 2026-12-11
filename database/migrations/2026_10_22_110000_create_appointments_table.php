<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lịch hẹn: phỏng vấn / họp / onboarding / đánh giá thử việc… Đồng bộ (tuỳ chọn) sang Google Calendar của người tổ chức.
 * Giờ lưu theo múi giờ ứng dụng (Asia/Ho_Chi_Minh), như mọi cột datetime khác của hệ thống.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 16)->default('interview'); // interview | meeting | onboarding | probation | other
            $table->string('title');
            $table->foreignUuid('candidate_id')->nullable()->constrained('candidates')->nullOnDelete();
            $table->foreignUuid('job_id')->nullable()->constrained('jobs')->nullOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->dateTime('starts_at')->index();
            $table->dateTime('ends_at');
            $table->string('location', 500)->nullable();
            $table->boolean('online')->default(false);
            $table->string('meet_url', 500)->nullable();
            // [{email, name, role: candidate|interviewer|guest, response_status?}]
            $table->json('attendees')->nullable();
            // ",a@x.com,b@y.com," — để lọc "lịch mình là khách" bằng LIKE, không phụ thuộc hàm JSON của từng CSDL.
            $table->text('attendee_emails')->nullable();
            $table->text('description')->nullable();
            $table->foreignUuid('organizer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('google_event_id')->nullable();
            $table->string('google_ical_uid')->nullable();
            $table->string('google_html_link', 1000)->nullable();
            $table->boolean('calendar_synced')->default(false);
            $table->text('sync_error')->nullable();
            $table->boolean('send_updates')->default(true); // Google gửi lời mời / cập nhật lịch cho khách
            $table->unsignedInteger('sequence')->default(0); // số lần đổi giờ — dùng cho file .ics
            $table->string('status', 16)->default('scheduled'); // scheduled | done | cancelled | no_show
            $table->text('result_note')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('attendees_refreshed_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at']);
            $table->index(['candidate_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
