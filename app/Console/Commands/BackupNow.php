<?php

namespace App\Console\Commands;

use App\Services\Backups;
use Illuminate\Console\Command;

/** Sao lưu toàn bộ dữ liệu (tự chạy 02:10 giờ Việt Nam mỗi ngày, xem routes/console.php). */
class BackupNow extends Command
{
    protected $signature = 'hr:backup';

    protected $description = 'Chụp bản sao lưu JSON toàn bộ dữ liệu nghiệp vụ vào ô ngày hôm nay (giữ 31 bản)';

    public function handle(Backups $backups): int
    {
        $r = $backups->make();
        $this->info(sprintf('Đã sao lưu %d dòng (%s KB) vào ô %d.', array_sum($r['row_counts']), $r['size_kb'], $r['slot']));

        return self::SUCCESS;
    }
}
