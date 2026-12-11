<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Bước 2 của chuyển dữ liệu: snapshot (từ hr:supabase-export) → MariaDB của hệ thống mới.
 * Chạy lại được nhiều lần: upsert theo id, giữ nguyên id gốc (đường dẫn file CV, liên kết giữ nguyên).
 * Nhập mọi bảng nghiệp vụ của app cũ. Không nhập: bản sao lưu cũ (backups — hệ thống mới tự sao lưu),
 * selftest_runs, allowed_domains (thay bằng hệ thống mời người dùng).
 *
 * User cũ (profiles) vào trạng thái "đã mời", chưa có mật khẩu; thư mời gửi vào ngày chuyển hẳn.
 * User đã có sẵn cùng email (vd admin tạo bằng hr:create-admin) được giữ nguyên tài khoản và mật khẩu.
 */
class ImportSupabase extends Command
{
    protected $signature = 'hr:import-supabase {dir : Thư mục snapshot} {--dry-run : Kiểm tra, không ghi gì}';

    protected $description = 'Nhập snapshot Supabase vào hệ thống mới (chạy lại được)';

    private string $dir;

    /** id user cũ (Supabase auth) → id user trong hệ thống mới. */
    private array $userMap = [];

    private array $report = [];

    public function handle(): int
    {
        $this->dir = rtrim($this->argument('dir'), '/');
        if (! is_file("{$this->dir}/manifest.json")) {
            $this->error("Không thấy snapshot ở {$this->dir} (thiếu manifest.json).");

            return self::FAILURE;
        }

        try {
            DB::transaction(function () {
                $this->roles();
                $this->stages();
                $this->employees();
                $this->users();
                $this->jobs();
                $this->candidates();
                $this->events();
                $this->people();
                if ($this->option('dry-run')) {
                    throw new DryRun;
                }
            });
        } catch (DryRun) {
            $this->warn('Chạy thử: đã kiểm tra toàn bộ, không ghi gì.');
        }

        if (! $this->option('dry-run')) {
            $this->files();
            Audit::log('system.import_supabase', 'import', ['snapshot' => basename($this->dir), 'counts' => $this->report]);
        }

        $this->table(['Mục', 'Trong snapshot', 'Đã nhập', 'Ghi chú'], $this->report);

        return self::SUCCESS;
    }

    private function read(string $table): array
    {
        $f = "{$this->dir}/tables/{$table}.json";

        return is_file($f) ? json_decode(file_get_contents($f), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /** timestamptz (UTC) của Postgres → giờ của ứng dụng, dạng MariaDB hiểu. */
    private function ts(?string $v): ?string
    {
        return $v ? CarbonImmutable::parse($v)->timezone(config('app.timezone'))->format('Y-m-d H:i:s') : null;
    }

    private function note(string $item, int $source, int $done, string $note = ''): void
    {
        $this->report[] = [$item, $source, $done, $note];
    }

    private function roles(): void
    {
        $roles = $this->read('roles');
        foreach ($roles as $r) {
            DB::table('roles')->upsert([[
                'key' => $r['key'], 'label' => $r['label'], 'base' => $r['base'], 'sort' => (int) $r['sort'],
                'is_system' => (bool) $r['is_system'], 'created_at' => $this->ts($r['created_at'] ?? null) ?? now(), 'updated_at' => now(),
            ]], ['key'], ['label', 'base', 'sort', 'is_system', 'updated_at']);
        }
        $this->note('Vai trò', count($roles), count($roles));

        $perms = array_values(array_filter($this->read('role_perms'),
            fn ($p) => Access::isModule($p['module']) && Access::isAction($p['action'])));
        foreach (array_chunk($perms, 200) as $chunk) {
            DB::table('role_perms')->upsert(array_map(fn ($p) => [
                'role_key' => $p['role_key'], 'module' => $p['module'], 'action' => $p['action'],
                'allowed' => (bool) $p['allowed'], 'created_at' => now(), 'updated_at' => now(),
            ], $chunk), ['role_key', 'module', 'action'], ['allowed', 'updated_at']);
        }
        $this->note('Ma trận quyền', count($this->read('role_perms')), count($perms));
    }

    private function stages(): void
    {
        $stages = $this->read('stages');
        foreach ($stages as $s) {
            DB::table('stages')->upsert([['key' => $s['key'], 'label' => $s['label'], 'sort_order' => (int) $s['sort_order']]],
                ['key'], ['label', 'sort_order']);
        }
        $this->note('Vòng tuyển', count($stages), count($stages));
    }

    private function users(): void
    {
        $profiles = $this->read('profiles');
        $lastSignIn = collect($this->read('auth_users'))->pluck('last_sign_in_at', 'id');
        $empName = collect($this->read('employees'))->pluck('full_name', 'id');
        $kept = 0;

        foreach ($profiles as $p) {
            $email = Str::lower(trim($p['email']));
            $existing = User::where('email', $email)->first();
            if ($existing) {
                // Tài khoản đã tạo ở hệ thống mới: giữ id, mật khẩu, trạng thái; chỉ bổ sung liên kết nhân sự.
                $this->userMap[$p['id']] = $existing->id;
                if (! $existing->employee_id && $p['employee_id']) {
                    $existing->forceFill(['employee_id' => $p['employee_id']])->saveQuietly();
                }
                $kept++;

                continue;
            }
            $name = Str::squish((string) ($p['full_name'] ?: ($empName[$p['employee_id']] ?? null) ?: Str::headline(Str::before($email, '@'))));
            DB::table('users')->upsert([[
                'id' => $p['id'], 'name' => $name, 'email' => $email, 'password' => null,
                'role_key' => $p['role'] ?: 'staff', 'status' => 'invited', 'employee_id' => $p['employee_id'],
                'last_login_at' => $this->ts($lastSignIn[$p['id']] ?? null),
                'created_at' => $this->ts($p['created_at']), 'updated_at' => $this->ts($p['updated_at'] ?? null) ?? now(),
            ]], ['id'], ['name', 'role_key', 'employee_id', 'updated_at']);
            $this->userMap[$p['id']] = $p['id'];
        }
        $this->note('Người dùng', count($profiles), count($profiles),
            $kept ? "{$kept} tài khoản đã có sẵn (giữ nguyên mật khẩu)" : 'trạng thái "đã mời", chưa gửi thư');
    }

    private function jobs(): void
    {
        $jobs = $this->read('jobs');
        foreach ($jobs as $j) {
            DB::table('jobs')->upsert([[
                'id' => $j['id'], 'title' => $j['title'], 'department' => $j['department'],
                'headcount' => $j['headcount'], 'location' => $j['location'], 'employment_type' => $j['employment_type'],
                'hiring_manager' => $j['hiring_manager'], 'salary_range' => $j['salary_range'],
                'target_date' => $j['target_date'], 'is_open' => (bool) $j['is_open'],
                'jd_summary' => $j['jd_summary'], 'jd_responsibilities' => $j['jd_responsibilities'],
                'jd_requirements' => $j['jd_requirements'], 'jd_benefits' => $j['jd_benefits'],
                'created_at' => $this->ts($j['created_at']), 'updated_at' => $this->ts($j['created_at']),
            ]], ['id']);
        }
        $this->note('Vị trí', count($jobs), count($jobs));
    }

    private function candidates(): void
    {
        $rows = $this->read('candidates');
        $jobIds = DB::table('jobs')->pluck('id')->flip();
        $stageKeys = DB::table('stages')->pluck('key')->flip();
        $orphanJob = 0;

        $out = [];
        foreach ($rows as $c) {
            $jobId = $c['job_id'] && isset($jobIds[$c['job_id']]) ? $c['job_id'] : null;
            if ($c['job_id'] && ! $jobId) {
                $orphanJob++;
            }
            $out[] = [
                'id' => $c['id'], 'full_name' => $c['full_name'], 'email' => $c['email'], 'phone' => $c['phone'],
                'current_title' => $c['current_title'], 'current_company' => $c['current_company'],
                'years_experience' => $c['years_experience'], 'source' => $c['source'], 'job_id' => $jobId,
                'stage' => isset($stageKeys[$c['stage']]) ? $c['stage'] : 'new',
                'status' => in_array($c['status'], ['active', 'rejected', 'withdrawn'], true) ? $c['status'] : 'active',
                'skills' => json_encode(array_values($c['skills'] ?? []), JSON_UNESCAPED_UNICODE),
                'cv_text' => $c['cv_text'] !== null ? mb_substr($c['cv_text'], 0, 20000) : null,
                'cv_path' => $c['cv_path'], 'cv_filename' => $c['cv_filename'],
                'stage_changed_at' => $this->ts($c['stage_changed_at']) ?? $this->ts($c['created_at']),
                'created_at' => $this->ts($c['created_at']), 'updated_at' => $this->ts($c['updated_at']),
            ];
        }
        // Ghi thẳng bằng query builder: không chạy observer, nên không sinh thêm sự kiện "created" trùng lặp.
        foreach (array_chunk($out, 100) as $chunk) {
            DB::table('candidates')->upsert($chunk, ['id']);
        }
        $this->note('Ứng viên', count($rows), count($out), $orphanJob ? "{$orphanJob} gắn vị trí không còn tồn tại → bỏ liên kết" : '');
    }

    private function events(): void
    {
        $rows = $this->read('candidate_events');
        $candIds = DB::table('candidates')->pluck('id')->flip();
        $out = [];
        foreach ($rows as $e) {
            if (! isset($candIds[$e['candidate_id']])) {
                continue;
            }
            $out[] = [
                // id cố định theo id cũ: chạy lại không nhân đôi lịch sử.
                'id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'supabase:candidate_events:'.$e['id'])->toString(),
                'candidate_id' => $e['candidate_id'], 'type' => $e['type'], 'body' => $e['body'],
                'from_stage' => $e['from_stage'], 'to_stage' => $e['to_stage'],
                'created_by' => $e['created_by'] ? ($this->userMap[$e['created_by']] ?? null) : null,
                'created_at' => $this->ts($e['created_at']),
            ];
        }
        foreach (array_chunk($out, 200) as $chunk) {
            DB::table('candidate_events')->upsert($chunk, ['id']);
        }
        $this->note('Lịch sử ứng viên', count($rows), count($out));
    }

    /** Nhân sự: 2 lượt — ghi hồ sơ trước, gắn quản lý trực tiếp sau (khoá ngoại trỏ vào chính bảng). */
    private function employees(): void
    {
        $rows = $this->read('employees');
        $ids = array_flip(array_column($rows, 'id'));
        $statuses = ['probation', 'active', 'left'];
        $col = fn (array $e, string $k) => $e[$k] ?? null; // snapshot cũ có thể thiếu cột (vd level, business_unit)
        $out = array_map(fn ($e) => [
            'id' => $e['id'], 'full_name' => Str::squish($e['full_name']), 'employee_code' => $col($e, 'employee_code') ?: null,
            'title' => $col($e, 'title'), 'level' => $col($e, 'level'), 'department' => $col($e, 'department'),
            'business_unit' => $col($e, 'business_unit'), 'email' => $col($e, 'email'), 'phone' => $col($e, 'phone'),
            'manager_id' => null, 'start_date' => $col($e, 'start_date'), 'employment_type' => $col($e, 'employment_type'),
            'status' => in_array($col($e, 'status'), $statuses, true) ? $e['status'] : 'active',
            'location' => $col($e, 'location'), 'note' => $col($e, 'note'),
            'created_at' => $this->ts($col($e, 'created_at')) ?? now(), 'updated_at' => $this->ts($col($e, 'updated_at')) ?? now(),
        ], $rows);
        foreach (array_chunk($out, 100) as $chunk) {
            DB::table('employees')->upsert($chunk, ['id'], array_diff(array_keys($chunk[0]), ['id', 'manager_id']));
        }
        foreach ($rows as $e) {
            DB::table('employees')->where('id', $e['id'])
                ->update(['manager_id' => isset($ids[$e['manager_id'] ?? '']) ? $e['manager_id'] : null]);
        }
        $this->note('Nhân sự', count($rows), count($out));
    }

    /** Hợp đồng, offer, nghỉ phép, onboarding, thử việc, nhắc việc. */
    private function people(): void
    {
        $emp = DB::table('employees')->pluck('id')->flip();
        $cand = DB::table('candidates')->pluck('id')->flip();
        $job = DB::table('jobs')->pluck('id')->flip();
        $user = fn ($id) => $id ? ($this->userMap[$id] ?? null) : null;
        $date = fn ($v) => $v ? substr($v, 0, 10) : null;

        $this->copy('contracts', 'Hợp đồng', fn ($r) => isset($emp[$r['employee_id']]) ? [
            'id' => $r['id'], 'employee_id' => $r['employee_id'], 'contract_no' => $r['contract_no'], 'type' => $r['type'],
            'start_date' => $r['start_date'], 'end_date' => $r['end_date'], 'signed_date' => $r['signed_date'],
            'base_salary' => $r['base_salary'], 'status' => $r['status'], 'file_path' => $r['file_path'], 'note' => $r['note'],
            'created_at' => $this->ts($r['created_at']),
        ] : null);

        $this->copy('offers', 'Offer', fn ($r) => [
            'id' => $r['id'], 'candidate_id' => isset($cand[$r['candidate_id'] ?? '']) ? $r['candidate_id'] : null,
            'job_id' => isset($job[$r['job_id'] ?? '']) ? $r['job_id'] : null,
            'candidate_name' => $r['candidate_name'], 'candidate_email' => $r['candidate_email'],
            'position_title' => $r['position_title'], 'department' => $r['department'], 'salary_gross' => $r['salary_gross'],
            'allowance' => $r['allowance'], 'start_date' => $r['start_date'], 'probation_months' => $r['probation_months'],
            'probation_salary_pct' => $r['probation_salary_pct'], 'work_location' => $r['work_location'],
            'work_time' => $r['work_time'], 'manager_name' => $r['manager_name'], 'signer_name' => $r['signer_name'],
            'signer_title' => $r['signer_title'], 'expires_on' => $r['expires_on'], 'status' => $r['status'],
            'note' => $r['note'], 'created_at' => $this->ts($r['created_at']), 'sent_at' => $this->ts($r['sent_at']),
        ]);

        $this->copy('leave_types', 'Loại nghỉ phép', fn ($r) => [
            'key' => $r['key'], 'label' => $r['label'], 'paid' => (bool) $r['paid'],
            'default_days' => $r['default_days'], 'sort_order' => (int) $r['sort_order'],
        ], ['key']);
        $types = DB::table('leave_types')->pluck('key')->flip();

        $this->copy('leave_requests', 'Đơn nghỉ phép', fn ($r) => isset($emp[$r['employee_id']], $types[$r['type_key']]) ? [
            'id' => $r['id'], 'employee_id' => $r['employee_id'], 'type_key' => $r['type_key'],
            'start_date' => $r['start_date'], 'end_date' => $r['end_date'], 'days' => $r['days'], 'reason' => $r['reason'],
            'status' => $r['status'], 'approver_name' => $r['approver_name'], 'decided_at' => $this->ts($r['decided_at']),
            'decision_note' => $r['decision_note'], 'created_by' => $user($r['created_by']), 'created_at' => $this->ts($r['created_at']),
        ] : null);

        $this->copy('leave_balances', 'Hạn mức phép', fn ($r) => isset($emp[$r['employee_id']], $types[$r['type_key']]) ? [
            'employee_id' => $r['employee_id'], 'year' => (int) $r['year'], 'type_key' => $r['type_key'],
            'days_total' => $r['days_total'], 'note' => $r['note'],
        ] : null, ['employee_id', 'year', 'type_key']);

        $this->copy('onboarding_items', 'Việc onboarding', fn ($r) => isset($emp[$r['employee_id']]) ? [
            'id' => $r['id'], 'employee_id' => $r['employee_id'], 'title' => $r['title'], 'owner_role' => $r['owner_role'],
            'due_date' => $r['due_date'], 'done' => (bool) $r['done'], 'done_at' => $this->ts($r['done_at']),
            'sort_order' => (int) $r['sort_order'], 'created_at' => $this->ts($r['created_at']),
        ] : null);

        $this->copy('probation_reviews', 'Đánh giá thử việc', fn ($r) => isset($emp[$r['employee_id']]) ? [
            'id' => $r['id'], 'employee_id' => $r['employee_id'], 'review_date' => $r['review_date'], 'reviewer' => $r['reviewer'],
            'scores' => json_encode($r['scores'] ?? (object) [], JSON_UNESCAPED_UNICODE), 'total' => $r['total'],
            'result' => $r['result'], 'strengths' => $r['strengths'], 'improvements' => $r['improvements'], 'note' => $r['note'],
            'created_at' => $this->ts($r['created_at']), 'confirmed_by' => $user($r['confirmed_by']),
            'confirmed_at' => $this->ts($r['confirmed_at']),
        ] : null);

        $this->copy('employee_private', 'Hồ sơ riêng', fn ($r) => isset($emp[$r['employee_id']]) ? [
            'employee_id' => $r['employee_id'], 'dob' => $r['dob'], 'gender' => $r['gender'], 'id_number' => $r['id_number'],
            'id_issued_on' => $r['id_issued_on'], 'id_issued_by' => $r['id_issued_by'], 'tax_code' => $r['tax_code'],
            'social_insurance_no' => $r['social_insurance_no'], 'bank_name' => $r['bank_name'], 'bank_account' => $r['bank_account'],
            'permanent_address' => $r['permanent_address'], 'current_address' => $r['current_address'],
            'emergency_contact' => $r['emergency_contact'], 'dependents' => (int) ($r['dependents'] ?? 0),
            'updated_at' => $this->ts($r['updated_at']) ?? now(),
        ] : null, ['employee_id']);

        $this->copy('employee_documents', 'Giấy tờ nhân sự', fn ($r) => isset($emp[$r['employee_id']]) ? [
            'id' => $r['id'], 'employee_id' => $r['employee_id'], 'doc_type' => $r['doc_type'], 'file_path' => $r['file_path'],
            'file_name' => $r['file_name'], 'note' => $r['note'], 'expires_on' => $r['expires_on'],
            'uploaded_at' => $this->ts($r['uploaded_at']) ?? now(), 'uploaded_by' => $user($r['uploaded_by']),
        ] : null);

        $this->copy('email_templates', 'Mẫu thư', fn ($r) => [
            'id' => $r['id'], 'key' => $r['key'], 'name' => $r['name'], 'subject' => $r['subject'], 'body' => $r['body'],
            'updated_at' => $this->ts($r['updated_at']) ?? now(),
        ], ['key']); // theo key: bản cài mới đã có mẫu mặc định (EmailTemplateSeeder) cùng key → mẫu thật thay vào

        $offerIds = DB::table('offers')->pluck('id')->flip();
        $this->copy('email_log', 'Nhật ký email', fn ($r) => [
            'id' => $r['id'], 'candidate_id' => isset($cand[$r['candidate_id'] ?? '']) ? $r['candidate_id'] : null,
            'employee_id' => isset($emp[$r['employee_id'] ?? '']) ? $r['employee_id'] : null,
            'offer_id' => isset($offerIds[$r['offer_id'] ?? '']) ? $r['offer_id'] : null,
            'template_key' => $r['template_key'], 'to_email' => $r['to_email'], 'cc_email' => $r['cc_email'],
            'subject' => $r['subject'], 'body' => $r['body'], 'channel' => $r['channel'], 'status' => $r['status'],
            'error' => $r['error'], 'created_at' => $this->ts($r['created_at']),
        ]);

        $this->copy('onboarding_templates', 'Mẫu onboarding', fn ($r) => [
            'id' => $r['id'], 'name' => $r['name'], 'department' => $r['department'], 'created_at' => $this->ts($r['created_at']),
        ]);
        $tpl = DB::table('onboarding_templates')->pluck('id')->flip();
        $this->copy('onboarding_template_items', 'Việc trong mẫu onboarding', fn ($r) => isset($tpl[$r['template_id']]) ? [
            'id' => $r['id'], 'template_id' => $r['template_id'], 'title' => $r['title'], 'owner_role' => $r['owner_role'],
            'day_offset' => (int) $r['day_offset'], 'sort_order' => (int) $r['sort_order'],
        ] : null);

        $this->copy('notifications', 'Nhắc việc', fn ($r) => [
            'id' => $r['id'], 'kind' => $r['kind'], 'title' => Str::limit($r['title'], 255, ''), 'body' => $r['body'],
            'due_date' => $date($r['due_date']), 'ref_table' => $r['ref_table'], 'ref_id' => $r['ref_id'],
            'status' => in_array($r['status'], ['open', 'done', 'dismissed'], true) ? $r['status'] : 'open',
            'created_at' => $this->ts($r['created_at']),
        ]);
    }

    /**
     * Chép một bảng: $map trả dòng đích, hoặc null để bỏ (vd tham chiếu tới bản ghi không còn).
     *
     * @param  array<int,string>  $key  cột khoá để upsert
     */
    private function copy(string $table, string $label, \Closure $map, array $key = ['id']): void
    {
        $src = $this->read($table);
        $out = array_values(array_filter(array_map($map, $src)));
        foreach (array_chunk($out, 200) as $chunk) {
            DB::table($table)->upsert($chunk, $key);
        }
        $skipped = count($src) - count($out);
        $this->note($label, count($src), count($out), $skipped ? "{$skipped} dòng trỏ tới bản ghi không còn → bỏ qua" : '');
    }

    /** Chép file CV / hồ sơ trong snapshot (nếu đã tải) vào kho riêng. */
    private function files(): void
    {
        $objects = is_file("{$this->dir}/storage_objects.json")
            ? json_decode(file_get_contents("{$this->dir}/storage_objects.json"), true) : [];
        $copied = 0;
        foreach (['cvs', 'hr-docs'] as $bucket) {
            $src = "{$this->dir}/files/{$bucket}";
            if (! is_dir($src)) {
                continue;
            }
            foreach (File::allFiles($src) as $f) {
                $dest = storage_path("app/private/{$bucket}/".$f->getRelativePathname());
                File::ensureDirectoryExists(dirname($dest));
                File::copy($f->getPathname(), $dest);
                $copied++;
            }
        }
        $this->note('File CV / hồ sơ', count($objects), $copied, $copied ? '' : 'chưa tải file (cần service_role key)');
    }
}

/** Dùng để huỷ transaction khi chạy thử. */
final class DryRun extends \RuntimeException {}
