<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kết nối Google theo từng người dùng (OAuth, ứng dụng Internal của helidirect.com) và bảng cấu hình chung.
 * Token được mã hoá bằng APP_KEY (cast encrypted), không bao giờ trả ra API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_accounts', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('google_email');
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestamp('expires_at')->nullable();
            $table->text('scopes');
            $table->timestamp('connected_at')->useCurrent();
            $table->timestamp('last_used_at')->nullable();
            $table->text('last_error')->nullable();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('google_accounts');
    }
};
