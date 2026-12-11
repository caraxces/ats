<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Các bảng còn lại của app cũ — chép đúng cấu trúc Supabase (dump schema 2026-10-21). */
return new class extends Migration
{
    public function up(): void
    {
        // Hồ sơ riêng (chỉ HR): CCCD, MST, BHXH, ngân hàng, địa chỉ… — một dòng mỗi nhân sự.
        Schema::create('employee_private', function (Blueprint $table) {
            $table->foreignUuid('employee_id')->primary()->constrained('employees')->cascadeOnDelete();
            $table->date('dob')->nullable();
            $table->string('gender', 16)->nullable();
            $table->string('id_number', 32)->nullable();
            $table->date('id_issued_on')->nullable();
            $table->string('id_issued_by')->nullable();
            $table->string('tax_code', 32)->nullable();
            $table->string('social_insurance_no', 32)->nullable();
            $table->string('bank_name')->nullable();
            $table->string('bank_account', 64)->nullable();
            $table->text('permanent_address')->nullable();
            $table->text('current_address')->nullable();
            $table->text('emergency_contact')->nullable();
            $table->integer('dependents')->default(0);
            $table->timestamp('updated_at')->useCurrent();
        });

        // Giấy tờ nhân sự (file ở storage/app/private/hr-docs/{employee_id}/…).
        Schema::create('employee_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('doc_type', 32)->default('khac');
            $table->string('file_path', 500);
            $table->string('file_name');
            $table->text('note')->nullable();
            $table->date('expires_on')->nullable();
            $table->timestamp('uploaded_at')->useCurrent();
            $table->uuid('uploaded_by')->nullable();
            $table->index('employee_id');
        });

        Schema::create('email_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 64)->unique();
            $table->string('name');
            $table->string('subject', 500);
            $table->longText('body');
            $table->timestamp('updated_at')->useCurrent();
        });

        Schema::create('email_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('candidate_id')->nullable()->constrained('candidates')->nullOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignUuid('offer_id')->nullable()->constrained('offers')->nullOnDelete();
            $table->string('template_key', 64)->nullable();
            $table->string('to_email', 500);
            $table->string('cc_email', 500)->nullable();
            $table->string('subject', 500);
            $table->longText('body');
            // App cũ: gmail (mở Gmail soạn sẵn) | resend (gửi qua máy chủ). Hệ thống mới gửi qua SMTP: smtp.
            $table->string('channel', 16)->default('gmail');
            $table->enum('status', ['draft', 'opened_in_gmail', 'sent', 'failed'])->default('opened_in_gmail');
            $table->text('error')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('onboarding_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('department')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('onboarding_template_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('template_id')->constrained('onboarding_templates')->cascadeOnDelete();
            $table->string('title');
            $table->string('owner_role')->nullable();
            $table->integer('day_offset')->default(0);
            $table->integer('sort_order')->default(0);
        });

        // Sao lưu: 31 ô, ô = ngày trong tháng (ghi đè ô cũ cùng ngày), như make_backup() của Supabase.
        Schema::create('backups', function (Blueprint $table) {
            $table->unsignedTinyInteger('slot')->primary(); // 1..31
            $table->timestamp('taken_at')->useCurrent();
            $table->json('row_counts');
            $table->longText('data');
            $table->uuid('taken_by')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['backups', 'onboarding_template_items', 'onboarding_templates', 'email_log', 'email_templates',
            'employee_documents', 'employee_private'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
