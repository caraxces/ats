<?php

namespace Database\Seeders;

use App\Models\LeaveType;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([RoleSeeder::class, StageSeeder::class, EmailTemplateSeeder::class]);
        LeaveType::seedDefaults(); // 7 loại nghỉ của Supabase + 4 loại của Google Form; không ghi đè loại đã có
    }
}
