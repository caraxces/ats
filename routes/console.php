<?php

use Illuminate\Support\Facades\Schedule;

/*
| Lịch chạy tự động. Trên Hostinger, cron mỗi phút gọi: php artisan schedule:run
*/

// Nhắc việc: 8h sáng giờ Việt Nam mỗi ngày (cron cũ bên Supabase: 0 1 * * * UTC).
Schedule::command('hr:refresh-reminders')->dailyAt('08:00')->timezone('Asia/Ho_Chi_Minh')->withoutOverlapping();

// Sao lưu: 02:10 giờ Việt Nam mỗi ngày (cron cũ bên Supabase: 10 19 * * * UTC), giữ 31 bản (mỗi ngày trong tháng một ô).
Schedule::command('hr:backup')->dailyAt('02:10')->timezone('Asia/Ho_Chi_Minh')->withoutOverlapping();

// Đồng bộ đơn nghỉ từ Google Form/Sheet (bỏ qua nếu HR tắt đồng bộ).
Schedule::command('hr:sync-leave-sheet')->everyFiveMinutes()->withoutOverlapping(10);
