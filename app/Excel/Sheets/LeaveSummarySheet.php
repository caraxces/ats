<?php

namespace App\Excel\Sheets;

use App\Excel\Column;
use App\Excel\Sheet;
use App\Models\User;
use App\Services\LeaveSheet\AnnualSummary;
use App\Services\LeaveSheet\Parser;
use Illuminate\Support\Collection;

/** Tổng hợp phép năm (tab "Annual Leave <năm>" đọc từ Google Sheet) — chỉ xuất, lọc theo phạm vi người xem. */
final class LeaveSummarySheet extends Sheet
{
    /** @var array<string, mixed>|null */
    private ?array $summary = null;

    public function __construct(
        private readonly ?int $year = null,
        private readonly ?User $user = null,
        private readonly string $kind = 'annual',
    ) {}

    public static function entity(): string
    {
        return 'leave-summary';
    }

    public function label(): string
    {
        return (string) ($this->data()['tab'] ?? 'Annual Leave '.$this->resolvedYear());
    }

    public function stem(): string
    {
        return ($this->kind === 'unpaid' ? 'tong-hop-khong-luong-' : 'tong-hop-phep-nam-').$this->resolvedYear();
    }

    public function module(): string
    {
        return 'leave';
    }

    public function columns(): array
    {
        $data = $this->data();
        $numeric = $data['numeric'] ?? [];

        $columns = [];
        foreach ($data['columns'] ?? [] as $i => $h) {
            $columns[] = new Column((string) $h, 'c'.$i, ! empty($numeric[$i]) ? 'num' : 'string');
        }

        return $columns;
    }

    public function exportRows(): Collection
    {
        $data = $this->data();
        $u = $this->user ?? auth()->user();
        if (! $u) {
            return collect();
        }

        $cols = $data['columns'] ?? [];

        return collect(AnnualSummary::scopeRows($data['rows'] ?? [], $u))
            ->map(function (array $row) use ($cols) {
                $cells = $row['cells'] ?? [];
                $mapped = [];
                foreach ($cols as $i => $_) {
                    $mapped['c'.$i] = $cells[$i] ?? '';
                }

                return $mapped;
            })
            ->values();
    }

    private function resolvedYear(): int
    {
        return $this->year ?? (int) now(Parser::TZ)->year;
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $u = $this->user ?? auth()->user();

        return $this->summary ??= (new AnnualSummary)->get($this->resolvedYear(), fetch: (bool) $u?->isHr(), kind: $this->kind);
    }
}
