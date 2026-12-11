<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nhân sự, hợp đồng, offer, nghỉ phép, onboarding, thử việc, nhắc việc — chép đúng cấu trúc bảng của
 * Supabase (dump schema ngày 2026-10-21). Tạo trước để Tổng quan và lệnh chuyển dữ liệu dùng được;
 * màn hình nhập/sửa của từng bảng làm ở module tương ứng.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('full_name');
            $table->string('employee_code', 64)->nullable()->unique(); // NULL được lặp, như unique có điều kiện bên Postgres
            $table->string('title')->nullable();
            $table->string('level', 64)->nullable();
            $table->string('department')->nullable()->index();
            $table->string('business_unit')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->uuid('manager_id')->nullable()->index();
            $table->date('start_date')->nullable();
            $table->string('employment_type', 32)->nullable();
            $table->enum('status', ['probation', 'active', 'left'])->default('active');
            $table->string('location')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->foreign('manager_id')->references('id')->on('employees')->nullOnDelete();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('contract_no')->nullable();
            $table->string('type', 32)->default('thu_viec'); // thu_viec | xd_12 | xd_24 | khong_xd | thoi_vu
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable()->index();
            $table->date('signed_date')->nullable();
            $table->decimal('base_salary', 12, 0)->nullable();
            $table->enum('status', ['draft', 'active', 'expired', 'terminated'])->default('active');
            $table->string('file_path', 500)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('offers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('candidate_id')->nullable()->constrained('candidates')->nullOnDelete();
            $table->foreignUuid('job_id')->nullable()->constrained('jobs')->nullOnDelete();
            $table->string('candidate_name');
            $table->string('candidate_email')->nullable();
            $table->string('position_title');
            $table->string('department')->nullable();
            $table->decimal('salary_gross', 12, 0)->nullable();
            $table->string('allowance')->nullable();
            $table->date('start_date')->nullable();
            $table->decimal('probation_months', 3, 1)->nullable()->default(2);
            $table->integer('probation_salary_pct')->nullable()->default(85);
            $table->string('work_location')->nullable();
            $table->string('work_time')->nullable();
            $table->string('manager_name')->nullable();
            $table->string('signer_name')->nullable();
            $table->string('signer_title')->nullable();
            $table->date('expires_on')->nullable();
            $table->enum('status', ['draft', 'sent', 'accepted', 'declined', 'expired'])->default('draft');
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('sent_at')->nullable();
        });

        Schema::create('leave_types', function (Blueprint $table) {
            $table->string('key', 32)->primary();
            $table->string('label');
            $table->boolean('paid')->default(true);
            $table->decimal('default_days', 4, 1)->default(0);
            $table->integer('sort_order')->default(0);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('type_key', 32);
            $table->foreign('type_key')->references('key')->on('leave_types');
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('days', 4, 1)->default(1);
            $table->text('reason')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending')->index();
            $table->string('approver_name')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['employee_id', 'start_date']);
        });

        Schema::create('leave_balances', function (Blueprint $table) {
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->integer('year');
            $table->string('type_key', 32);
            $table->foreign('type_key')->references('key')->on('leave_types');
            $table->decimal('days_total', 5, 1)->default(0);
            $table->text('note')->nullable();
            $table->primary(['employee_id', 'year', 'type_key']);
        });

        Schema::create('onboarding_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('title');
            $table->string('owner_role')->nullable();
            $table->date('due_date')->nullable();
            $table->boolean('done')->default(false);
            $table->timestamp('done_at')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['employee_id', 'sort_order']);
        });

        Schema::create('probation_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('review_date');
            $table->string('reviewer')->nullable();
            $table->json('scores')->nullable();
            $table->decimal('total', 4, 1)->nullable();
            $table->enum('result', ['pass', 'extend', 'fail'])->nullable();
            $table->text('strengths')->nullable();
            $table->text('improvements')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->uuid('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
        });

        // Nhắc việc (Tổng quan). Mỗi (loại, bản ghi, hạn) chỉ một dòng, như unique index bên Supabase.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 32);       // contract_expiring | probation_due | onboarding_overdue | offer_expiring | leave_pending
            $table->string('title');
            $table->text('body')->nullable();
            $table->date('due_date')->nullable();
            $table->string('ref_table', 64)->nullable();
            $table->uuid('ref_id')->nullable();
            $table->enum('status', ['open', 'done', 'dismissed'])->default('open');
            $table->uuid('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['kind', 'ref_id', 'due_date']);
            $table->index(['status', 'due_date']);
        });
    }

    public function down(): void
    {
        foreach (['notifications', 'probation_reviews', 'onboarding_items', 'leave_balances', 'leave_requests',
            'leave_types', 'offers', 'contracts'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('employees', fn (Blueprint $table) => $table->dropForeign(['manager_id']));
        Schema::dropIfExists('employees');
    }
};
