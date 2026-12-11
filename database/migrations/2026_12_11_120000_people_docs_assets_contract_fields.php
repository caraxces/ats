<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mở rộng hồ sơ nhân sự: thêm năm cho giấy tờ, bảng tài sản bàn giao (employee_assets),
 * trạng thái "progress" và các trường chi tiết cho hợp đồng lao động.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->smallInteger('year')->nullable()->after('expires_on');
        });

        Schema::create('employee_assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('asset_type', 32); // laptop | desktop | sac | man_hinh | chuot | ban_phim | khac
            $table->string('brand')->nullable();
            $table->string('serial_no')->nullable();
            $table->string('asset_code')->nullable();
            $table->date('received_on');
            $table->date('returned_on')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index('employee_id');
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->string('status', 16)->default('active')->change();
            $table->date('doc_date')->nullable()->after('contract_no');
            $table->string('doc_name')->nullable()->after('doc_date');
            $table->string('category')->nullable()->after('type');
            $table->string('pic')->nullable()->after('category');
            $table->string('doc_seg')->nullable()->after('pic');
            $table->date('received_date')->nullable()->after('signed_date');
            $table->string('contract_title')->nullable()->after('received_date');
            $table->string('contract_dept')->nullable()->after('contract_title');
        });
    }

    public function down(): void
    {
        DB::table('contracts')->where('status', 'progress')->update(['status' => 'active']);

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn([
                'doc_date', 'doc_name', 'category', 'pic', 'doc_seg',
                'received_date', 'contract_title', 'contract_dept',
            ]);
            $table->enum('status', ['draft', 'active', 'expired', 'terminated'])->default('active')->change();
        });

        Schema::dropIfExists('employee_assets');

        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropColumn('year');
        });
    }
};
