<?php

namespace App\Console\Commands;

use App\Services\Reminders;
use Illuminate\Console\Command;

/** Quét nhắc việc (chạy tự động 8h sáng mỗi ngày, xem routes/console.php). */
class RefreshReminders extends Command
{
    protected $signature = 'hr:refresh-reminders';

    protected $description = 'Quét hợp đồng, thử việc, onboarding, offer, nghỉ phép để tạo / đóng nhắc việc';

    public function handle(Reminders $reminders): int
    {
        $this->info('Đang mở: '.$reminders->refresh().' việc cần xử lý.');

        return self::SUCCESS;
    }
}
