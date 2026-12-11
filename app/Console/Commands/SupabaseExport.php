<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Bước 1 của chuyển dữ liệu: đọc Supabase (chỉ đọc) → snapshot JSON trong storage/app/private/imports/.
 * Chạy ở máy có pdo_pgsql (máy local); server Hostinger không có driver Postgres.
 * Snapshot chứa dữ liệu cá nhân: không commit, xoá sau khi đã nhập xong.
 */
class SupabaseExport extends Command
{
    protected $signature = 'hr:supabase-export {--no-files : Không tải file CV / hồ sơ}';

    protected $description = 'Xuất dữ liệu Supabase cũ ra snapshot JSON (chỉ đọc)';

    /** Mọi bảng nghiệp vụ của app cũ — xuất hết, kể cả bảng của module chưa chuyển, để không mất gì. */
    public const TABLES = [
        'allowed_domains', 'backups', 'candidate_events', 'candidates', 'contracts', 'email_log', 'email_templates',
        'employee_documents', 'employee_private', 'employees', 'jobs', 'leave_balances', 'leave_requests',
        'leave_types', 'notifications', 'offers', 'onboarding_items', 'onboarding_template_items',
        'onboarding_templates', 'probation_reviews', 'profiles', 'role_perms', 'roles', 'stages',
    ];

    public const BUCKETS = ['cvs', 'hr-docs'];

    public function handle(): int
    {
        $db = DB::connection('supabase');
        try {
            // Mọi giao dịch trong phiên này đều chỉ đọc: không câu lệnh nào ghi được vào Supabase.
            $db->statement('set session characteristics as transaction read only');
            $version = $db->selectOne('select version() as v')->v;
        } catch (\Throwable $e) {
            $this->error('Không kết nối được Supabase: '.$e->getMessage());

            return self::FAILURE;
        }

        $dir = storage_path('app/private/imports/supabase-'.now()->format('Ymd-His'));
        mkdir($dir.'/tables', 0700, true);
        $this->info("Supabase: {$version}");

        $manifest = ['exported_at' => now()->toIso8601String(), 'tables' => [], 'files' => []];
        foreach ([...array_map(fn ($t) => ['public', $t], self::TABLES), ['auth', 'users']] as [$schema, $table]) {
            $sql = $schema === 'auth'
                ? 'select coalesce(json_agg(t), \'[]\') as j from (select id, email, created_at, last_sign_in_at from auth.users) t'
                : "select coalesce(json_agg(t), '[]') as j from {$schema}.\"{$table}\" t";
            $rows = json_decode($db->selectOne($sql)->j, true);
            $name = $schema === 'auth' ? 'auth_users' : $table;
            file_put_contents("{$dir}/tables/{$name}.json", json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $manifest['tables'][$name] = count($rows);
        }

        // Danh mục file trong storage (chỉ siêu dữ liệu).
        $objects = json_decode($db->selectOne(
            "select coalesce(json_agg(t), '[]') as j from (select bucket_id, name, (metadata->>'size')::bigint as size,
             metadata->>'mimetype' as mimetype, created_at from storage.objects where bucket_id in ('cvs','hr-docs')) t"
        )->j, true);
        file_put_contents("{$dir}/storage_objects.json", json_encode($objects, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        if (! $this->option('no-files')) {
            $manifest['files'] = $this->downloadFiles($dir, $objects);
        }

        file_put_contents("{$dir}/manifest.json", json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        chmod($dir, 0700);

        $this->table(['Bảng', 'Số dòng'], collect($manifest['tables'])->map(fn ($n, $t) => [$t, $n])->values()->all());
        $this->line("Snapshot: {$dir}");

        return self::SUCCESS;
    }

    /** Tải file qua Storage API của Supabase (cần service_role key). Trả số file theo kho. */
    private function downloadFiles(string $dir, array $objects): array
    {
        $url = rtrim((string) config('services.supabase.url'), '/');
        $key = (string) config('services.supabase.service_key');
        if ($url === '' || $key === '') {
            $this->warn('Chưa có SUPABASE_URL / SUPABASE_SERVICE_KEY: bỏ qua tải file ('.count($objects).' file). Danh mục đã lưu trong storage_objects.json.');

            return ['skipped' => count($objects)];
        }

        $done = [];
        $bar = $this->output->createProgressBar(count($objects));
        foreach ($objects as $o) {
            $path = implode('/', array_map('rawurlencode', explode('/', $o['name'])));
            $res = Http::withToken($key)->withHeaders(['apikey' => $key])->timeout(60)
                ->get("{$url}/storage/v1/object/authenticated/{$o['bucket_id']}/{$path}");
            if ($res->successful()) {
                $target = "{$dir}/files/{$o['bucket_id']}/{$o['name']}";
                @mkdir(dirname($target), 0700, true);
                file_put_contents($target, $res->body());
                $done[$o['bucket_id']] = ($done[$o['bucket_id']] ?? 0) + 1;
            } else {
                $this->newLine();
                $this->error("Không tải được {$o['bucket_id']}/{$o['name']}: HTTP {$res->status()}");
            }
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();

        return $done;
    }
}
