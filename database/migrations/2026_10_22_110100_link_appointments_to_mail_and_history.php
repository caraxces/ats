<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nối Lịch hẹn vào lịch sử thư (email_log.appointment_id) và lịch sử ứng viên (loại sự kiện mới "appointment":
 * đặt lịch, đổi giờ, huỷ, kết quả, gửi thư mời). email_log.channel là chuỗi tự do nên kênh "gmail_api" không cần đổi schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_log', function (Blueprint $table) {
            $table->foreignUuid('appointment_id')->nullable()->after('offer_id')->constrained('appointments')->nullOnDelete();
        });

        Schema::table('candidate_events', function (Blueprint $table) {
            $table->enum('type', ['created', 'stage_change', 'status_change', 'note', 'appointment'])->change();
        });
    }

    public function down(): void
    {
        DB::table('candidate_events')->where('type', 'appointment')->delete();
        Schema::table('candidate_events', function (Blueprint $table) {
            $table->enum('type', ['created', 'stage_change', 'status_change', 'note'])->change();
        });
        Schema::table('email_log', function (Blueprint $table) {
            $table->dropConstrainedForeignId('appointment_id');
        });
    }
};
