<?php

namespace App\Services\LeaveSheet;

use App\Models\User;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleException;

/** Đọc Sheet bằng tài khoản Google của người đồng bộ (cần quyền sheets). */
final class GoogleSheetSource implements SheetSource
{
    public function __construct(public readonly GoogleApi $api, public readonly string $spreadsheetId) {}

    public static function fromSettings(?array $cfg = null): self
    {
        $cfg ??= Settings::get();
        if (empty($cfg['spreadsheet_id'])) {
            throw new GoogleException('Chưa cấu hình Google Sheet nghỉ phép (dán URL Sheet trong phần Đồng bộ Google Form).');
        }
        $u = Settings::syncUser($cfg);
        if (! $u instanceof User) {
            throw new GoogleException('Chưa chọn tài khoản Google để đồng bộ — HR bấm "Dùng tài khoản Google của tôi để đồng bộ".', needsReconnect: true);
        }

        return new self(GoogleApi::for($u, 'sheets'), $cfg['spreadsheet_id']);
    }

    public function values(string $tab): array
    {
        return $this->api->getValues($this->spreadsheetId, Parser::a1($tab));
    }

    public function writable(): bool
    {
        return true;
    }
}
