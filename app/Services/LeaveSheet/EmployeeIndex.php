<?php

namespace App\Services\LeaveSheet;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Khớp người gửi Form với hồ sơ nhân sự: mã NV (bỏ khoảng trắng/tab, không phân biệt hoa thường) → employees.employee_code;
 * không có thì email → employees.email, rồi users.email (tài khoản đã gắn hồ sơ); rồi mã gõ sai tiền tố nhưng đúng
 * phần "HD-<3 chữ số>" (vd "VMM-HD-054", "NVM-HD-029" → VNM-HD-054 / 029, chỉ khi số đó là duy nhất);
 * rồi họ tên (không phân biệt hoa thường / dấu, chỉ khi tên là duy nhất — vd mã gõ thiếu "VNM-HD-01" hoặc gõ tên vào ô mã);
 * cuối cùng là gắn tay của HR (aliases).
 */
final class EmployeeIndex
{
    /** @var array<string, ?string> "HD-054" → employee_id (null = nhiều người trùng số) */
    private array $bySuffix = [];

    /**
     * @param  array<string, string>  $byCode
     * @param  array<string, string>  $byEmail
     * @param  array<string, string>  $aliases
     * @param  array<string, ?string>  $byName  tên đã chuẩn hoá → employee_id (null = trùng tên)
     * @param  array<string, string>  $nameOf  employee_id → tên đã chuẩn hoá
     */
    public function __construct(private array $byCode, private array $byEmail, private array $aliases, private array $byName = [], private array $nameOf = [])
    {
        foreach ($byCode as $code => $id) {
            if ($sfx = self::suffix($code)) {
                $this->bySuffix[$sfx] = array_key_exists($sfx, $this->bySuffix) ? null : $id;
            }
        }
    }

    private static function suffix(string $code): ?string
    {
        return preg_match('/^[A-Z]{2,4}-?(HD)-?(\d{3})$/', $code, $m) ? 'HD-'.$m[2] : null;
    }

    /** "Nguyễn Phạm  Thanh Vy" → "NGUYEN PHAM THANH VY". */
    public static function nameKey(?string $name): ?string
    {
        $n = trim(preg_replace('/\s+/u', ' ', Str::upper(Str::ascii((string) $name))));

        return mb_strlen($n) >= 5 ? $n : null;
    }

    public static function load(array $aliases = []): self
    {
        $byCode = [];
        $byEmail = [];
        $byName = [];
        $nameOf = [];
        foreach (Employee::query()->get(['id', 'employee_code', 'email', 'full_name']) as $e) {
            if ($n = self::nameKey($e->full_name)) {
                $byName[$n] = array_key_exists($n, $byName) ? null : $e->id;
                $nameOf[$e->id] = $n;
            }
            if ($c = Parser::code($e->employee_code)) {
                $byCode[$c] = $e->id;
            }
            if ($m = Parser::email($e->email)) {
                $byEmail[$m] ??= $e->id;
            }
        }
        foreach (User::query()->whereNotNull('employee_id')->get(['email', 'employee_id']) as $u) {
            if ($m = Parser::email($u->email)) {
                $byEmail[$m] ??= $u->employee_id;
            }
        }

        return new self($byCode, $byEmail, $aliases, $byName, $nameOf);
    }

    /**
     * Cách khớp: code | email | fuzzy | name | alias | code_conflict (mã là của người khác nhưng họ tên trên Form khớp
     * duy nhất một nhân sự khác → theo họ tên, vd gõ nhầm mã đồng nghiệp).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function match(?string $code, ?string $email, ?string $name = null): array
    {
        if ($code && isset($this->byCode[$code])) {
            $id = $this->byCode[$code];
            $n = self::nameKey($name);
            $other = $n ? ($this->byName[$n] ?? null) : null;
            if ($other && $other !== $id && ($this->nameOf[$id] ?? null) !== $n) {
                return [$other, 'code_conflict'];
            }

            return [$id, 'code'];
        }
        if ($code && isset($this->aliases['code:'.$code])) {
            return [$this->aliases['code:'.$code], 'alias'];
        }
        if ($email && isset($this->byEmail[$email])) {
            return [$this->byEmail[$email], 'email'];
        }
        if ($code && ($sfx = self::suffix($code)) && ($id = $this->bySuffix[$sfx] ?? null)) {
            return [$id, 'fuzzy'];
        }
        if (($n = self::nameKey($name)) && ($id = $this->byName[$n] ?? null)) {
            return [$id, 'name'];
        }
        if ($email && isset($this->aliases['email:'.$email])) {
            return [$this->aliases['email:'.$email], 'alias'];
        }

        return [null, null];
    }
}
