<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pool nhân sự dự phòng ("Giữ hồ sơ"): đánh dấu ứng viên đáng giữ lại cho đợt tuyển sau, độc lập với vòng / trạng thái
 * (ứng viên đã loại vì hết suất vẫn giữ được). Lịch sử ứng viên có thêm loại sự kiện "pool".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->timestamp('pool_at')->nullable()->index()->after('stage_changed_at');
            $table->uuid('pool_by')->nullable()->after('pool_at'); // như created_by: không khoá ngoại (user bị xoá vẫn giữ dấu)
            $table->text('pool_note')->nullable()->after('pool_by');
            $table->json('pool_tags')->nullable()->after('pool_note');
            $table->date('pool_review_on')->nullable()->after('pool_tags');
        });

        Schema::table('candidate_events', function (Blueprint $table) {
            $table->enum('type', ['created', 'stage_change', 'status_change', 'note', 'appointment', 'pool'])->change();
        });
    }

    public function down(): void
    {
        DB::table('candidate_events')->where('type', 'pool')->delete();
        Schema::table('candidate_events', function (Blueprint $table) {
            $table->enum('type', ['created', 'stage_change', 'status_change', 'note', 'appointment'])->change();
        });
        Schema::table('candidates', function (Blueprint $table) {
            $table->dropIndex(['pool_at']);
            $table->dropColumn(['pool_at', 'pool_by', 'pool_note', 'pool_tags', 'pool_review_on']);
        });
    }
};
