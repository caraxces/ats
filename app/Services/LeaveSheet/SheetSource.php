<?php

namespace App\Services\LeaveSheet;

/** Nơi đọc dữ liệu Sheet: Google Sheets thật, hoặc file CSV xuất ra (chạy thử không cần Google). */
interface SheetSource
{
    /**
     * Mọi dòng của tab (dòng 0 = tiêu đề). Ném GoogleException / RuntimeException nếu không đọc được.
     *
     * @return list<list<mixed>>
     */
    public function values(string $tab): array;

    /** Ghi được ngược lên Sheet không (CSV thì không). */
    public function writable(): bool;
}
