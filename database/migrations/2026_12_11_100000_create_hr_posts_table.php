<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Chính sách & thông báo nội bộ (cùng bảng, phân biệt bằng kind). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 16); // policy | notice
            $table->string('code', 64)->nullable();
            $table->string('title');
            $table->text('body')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('pinned')->default(false);
            $table->string('file_path', 500)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['kind', 'start_date']);
            $table->index(['kind', 'pinned']);
        });

        $this->seedPostPerms();
    }

    /** Thêm quyền module posts cho mọi vai trò đang có (admin/hr toàn quyền, còn lại chỉ xem). */
    private function seedPostPerms(): void
    {
        $roles = DB::table('roles')->select('key', 'base')->get();
        foreach ($roles as $role) {
            $full = in_array($role->base, ['admin', 'hr'], true);
            foreach (array_keys(Access::ACTIONS) as $action) {
                DB::table('role_perms')->updateOrInsert(
                    ['role_key' => $role->key, 'module' => 'posts', 'action' => $action],
                    ['allowed' => $full || $action === 'view'],
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('role_perms')->where('module', 'posts')->delete();
        Schema::dropIfExists('hr_posts');
    }
};