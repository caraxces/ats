<?php

namespace App\Services;

use App\Excel\ImportError;
use App\Models\Employee;
use Illuminate\Support\Collection;

/**
 * Tra nhân sự theo họ tên cho Excel (cột "Quản lý trực tiếp", "Nhân sự") — chuyển từ pickOne của app cũ
 * (index.html:1267-1282): trùng tên thì báo lỗi thay vì lấy dòng đầu; ghi "Tên (mã NV)" hoặc "Tên [mã NV]" để tách.
 * Khi xuất: tên trùng với người khác thì ghi kèm "(mã NV)" để nhập lại được.
 */
final class EmployeeLookup
{
    /** @var Collection<int, Employee>|null nạp một lần cho cả file */
    private ?Collection $all = null;

    public function all(): Collection
    {
        return $this->all ??= Employee::orderBy('full_name')->get(['id', 'full_name', 'employee_code']);
    }

    public function pick(string $raw): string
    {
        $low = fn ($s) => mb_strtolower(trim((string) $s));
        $raw = trim($raw);
        $m = null;
        $hasTie = (bool) preg_match('/^(.*?)\s*[(\[]([^)\]]+)[)\]]\s*$/u', $raw, $m);
        $name = $low($hasTie ? $m[1] : $raw);
        $tie = $hasTie ? $low($m[2]) : null;

        $hits = $this->all()->filter(fn ($e) => $low($e->full_name) === $name);
        if ($tie !== null) {
            $hits = $hits->filter(fn ($e) => $low($e->employee_code) === $tie);
        }
        $hits = $hits->values();
        if ($hits->isEmpty()) {
            throw new ImportError("không tìm thấy nhân sự \"{$raw}\"");
        }
        if ($hits->count() > 1) {
            $opts = $hits->pluck('employee_code')->filter()->implode(' / ') ?: 'không có dữ liệu phân biệt';
            $first = $hits[0]->employee_code ?: '...';
            throw new ImportError("có {$hits->count()} nhân sự trùng tên \"{$raw}\" — ghi rõ dạng \"{$raw} ({$first})\". Đang có: {$opts}");
        }

        return $hits[0]->id;
    }

    public function display(?string $id): string
    {
        if (! $id) {
            return '';
        }
        $e = $this->all()->firstWhere('id', $id);
        if (! $e) {
            return '';
        }
        $same = $this->all()->filter(fn ($x) => mb_strtolower(trim($x->full_name)) === mb_strtolower(trim($e->full_name)))->count();

        return $same > 1 && $e->employee_code ? "{$e->full_name} ({$e->employee_code})" : $e->full_name;
    }
}
