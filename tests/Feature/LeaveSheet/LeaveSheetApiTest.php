<?php

namespace Tests\Feature\LeaveSheet;

use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Models\User;
use App\Services\LeaveSheet\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** API cấu hình / đồng bộ / gắn nhân sự / nhập hạn mức — chỉ HR. Dữ liệu giả. */
class LeaveSheetApiTest extends TestCase
{
    use RefreshDatabase, SheetFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSheet();
    }

    public function test_only_hr_can_use_the_sheet_api(): void
    {
        $staff = User::factory()->role('staff')->create();
        $this->actingAs($staff)->getJson('/api/leave-sheet')->assertForbidden();
        $this->actingAs($this->sepUser)->postJson('/api/leave-sheet/sync')->assertForbidden();
        $viewer = $this->userWithPerms(['leave.view'], 'hr');
        $this->actingAs($viewer)->getJson('/api/leave-sheet')->assertOk();
        $this->actingAs($viewer)->putJson('/api/leave-sheet', ['tab_current' => 'X'])->assertForbidden(); // cần leave.edit
    }

    public function test_config_parses_url_and_sets_sync_user_and_defaults(): void
    {
        Settings::put(['sync_user_id' => null, 'cutover_at' => null] + Settings::get());
        $hr2 = User::factory()->role('hr')->create();
        $r = $this->actingAs($hr2)->putJson('/api/leave-sheet', [
            'url' => 'https://docs.google.com/spreadsheets/d/'.self::SHEET_ID.'/edit#gid=0',
            'tab_current' => 'Form Responses', 'tab_history' => 'Form Responses 2025', 'use_me' => true, 'enabled' => true,
        ])->assertOk()->assertJsonPath('config.spreadsheet_id', self::SHEET_ID)
            ->assertJsonPath('config.notify_managers', false)->assertJsonPath('config.notify_employee', false)
            ->assertJsonPath('sync_user.id', $hr2->id)->assertJsonPath('sync_user.sheets', false);
        $this->assertSame('2026-10-21 09:00:00', $r->json('config.cutover_at')); // mặc định = lúc lưu
        $this->assertArrayNotHasKey('aliases', $r->json('config'));

        $this->putJson('/api/leave-sheet', ['url' => 'https://example.com/x', 'tab_current' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->putJson('/api/leave-sheet', ['tab_current' => 'A', 'tab_history' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('tab_history');
        $this->putJson('/api/leave-sheet', ['tab_current' => 'Form Responses', 'cutover_at' => '2026-10-01T08:00'])
            ->assertOk()->assertJsonPath('config.cutover_at', '2026-10-01 08:00:00');
    }

    public function test_sync_without_google_scope_is_reported_and_recorded(): void
    {
        $hr2 = User::factory()->role('hr')->create();
        Settings::put(['sync_user_id' => $hr2->id] + Settings::get());
        $this->actingAs($this->hrUser)->postJson('/api/leave-sheet/sync')->assertUnprocessable()
            ->assertJsonPath('needs_reconnect', true)->assertJsonPath('state.ok', false);
    }

    public function test_connection_check_lists_tabs_rows_and_status_columns(): void
    {
        $this->addRow();
        $r = $this->actingAs($this->hrUser)->postJson('/api/leave-sheet/test')->assertOk();
        $r->assertJsonPath('tabs', ['Form Responses', 'Form Responses 2025'])
            ->assertJsonPath('checked.0.rows', 1)->assertJsonPath('checked.0.approver_column', 'X')
            ->assertJsonPath('checked.0.status_columns.0.column', 'Y')->assertJsonPath('checked.0.status_columns.3.column', 'AB')
            ->assertJsonPath('checked.1.missing', ['Người duyệt', 'Thời điểm duyệt', 'Ghi chú duyệt']); // tab 2025 chỉ còn cột Y
        $this->assertSame([], $this->writes); // kiểm tra không ghi gì
    }

    public function test_sync_now_and_assign_unmatched_with_remember_and_ignore_restore(): void
    {
        $this->addRow(['code' => 'VNM-HD-777', 'email' => 'la@example.com', 'name' => 'Người Lạ']);
        $this->addRow(['ts' => '2026-10-20 09:00:00', 'code' => 'VNM-HD-777', 'email' => 'la@example.com', 'name' => 'Người Lạ', 'sd' => '2026-11-09', 'ed' => '2026-11-09']);
        $this->addRow(['ts' => '2026-10-20 10:00:00', 'code' => 'VNM-HD-555', 'email' => 'ai@example.com', 'name' => 'Ai Đó']);
        $this->actingAs($this->hrUser)->postJson('/api/leave-sheet/sync')->assertOk()
            ->assertJsonPath('stats.unmatched', 3)->assertJsonPath('counts.unmatched', 3)->assertJsonPath('state.ok', true);

        $rows = $this->getJson('/api/leave-sheet/rows')->assertOk()->json('data');
        $this->assertCount(3, $rows);
        $first = collect($rows)->firstWhere('emp_code', 'VNM-HD-777');
        $this->postJson("/api/leave-sheet/rows/{$first['id']}/assign", ['employee_id' => $this->binh->id, 'remember' => true])
            ->assertOk()->assertJsonPath('imported', 2);
        $this->assertSame(2, LeaveRequest::where('employee_id', $this->binh->id)->count());
        $this->postJson("/api/leave-sheet/rows/{$first['id']}/assign", ['employee_id' => $this->binh->id])->assertStatus(409);

        // Đơn mới cùng mã ở lần sau khớp luôn (HR đã gắn)
        $this->addRow(['ts' => '2026-10-20 12:00:00', 'code' => 'VNM-HD-777', 'email' => 'la@example.com', 'sd' => '2026-11-16', 'ed' => '2026-11-16']);
        $this->postJson('/api/leave-sheet/sync')->assertOk()->assertJsonPath('stats.new', 1)->assertJsonPath('stats.by_match.alias', 3);

        $other = collect($rows)->firstWhere('emp_code', 'VNM-HD-555');
        $this->postJson("/api/leave-sheet/rows/{$other['id']}/ignore")->assertOk()->assertJsonPath('data.status', 'ignored');
        $this->postJson('/api/leave-sheet/sync')->assertOk()->assertJsonPath('stats.ignored', 1)->assertJsonPath('stats.unmatched', 0);
        $this->postJson("/api/leave-sheet/rows/{$other['id']}/restore")->assertOk();
        $this->postJson('/api/leave-sheet/sync')->assertOk()->assertJsonPath('stats.unmatched', 1);
        $this->assertSame(0, $this->getJson('/api/leave-sheet/rows?status=ignored')->assertOk()->json('data') ? 1 : 0);
    }

    public function test_manual_writeback_retry_endpoint(): void
    {
        $this->addRow();
        $this->actingAs($this->hrUser)->postJson('/api/leave-sheet/sync')->assertOk();
        $l = LeaveRequest::first();
        $this->failWrites = 'quota';
        $this->postJson("/api/leave-requests/{$l->id}/decide", ['status' => 'approved'])->assertOk();
        $row = LeaveSheetRow::first();
        $this->assertSame(1, $this->getJson('/api/leave-sheet')->json('counts.writeback_pending'));
        $this->getJson('/api/leave-sheet/rows?status=writeback')->assertOk()->assertJsonPath('data.0.id', $row->id);
        $this->postJson("/api/leave-sheet/rows/{$row->id}/writeback")->assertUnprocessable();
        $this->failWrites = null;
        $this->postJson("/api/leave-sheet/rows/{$row->id}/writeback")->assertOk()->assertJsonPath('ok', true);
    }

    public function test_balance_import_preview_compares_and_apply_writes(): void
    {
        $head = array_fill(0, 29, '');
        array_splice($head, 0, 6, ['Employee Code', 'Employee Name', 'Dept', 'Tittle', 'Category', 'Joined Date']);
        $head[14] = 'TOTAL.2026';
        $head[15] = 'TAKEN.AL2026';
        $head[16] = 'BALANCE.AL2026';
        $head[17] = '2601';
        $row = fn ($code, $total, $taken) => array_replace(array_fill(0, 17, ''), [0 => $code, 1 => 'Giả', 14 => $total, 15 => $taken, 16 => $total - $taken]);
        $this->tabs['Annual Leave 2026'] = [['BẢNG PHÉP 2026 (giả)'], [], $head,
            $row("VNM-HD-901\t", 14, 1.5), $row('VNM-HD-902', 12, 0), $row('VNM-HD-999', 12, 2), ['', 'TỔNG', '', '', '', '', '', '', '', '', '', '', '', '', 38]];
        // hệ thống: An có 1 ngày phép năm đã duyệt
        $this->addRow(['ts' => '2026-10-10 08:00:00']);
        $this->actingAs($this->hrUser)->postJson('/api/leave-sheet/sync')->assertOk();

        $r = $this->postJson('/api/leave-sheet/balances', ['year' => 2026])->assertOk();
        $r->assertJsonPath('matched', 2)->assertJsonPath('unmatched', 1)->assertJsonPath('diff', 1)
            ->assertJsonPath('rows.0.total', 14)->assertJsonPath('rows.0.system_used', 1)->assertJsonPath('rows.0.taken_diff', 0.5);
        $this->assertSame(0, LeaveBalance::count());

        $this->postJson('/api/leave-sheet/balances', ['year' => 2026, 'apply' => true])->assertOk()->assertJsonPath('imported', 2);
        $this->assertSame(14.0, LeaveBalance::where(['employee_id' => $this->an->id, 'year' => 2026, 'type_key' => 'annual'])->value('days_total'));
        $this->postJson('/api/leave-sheet/balances', ['year' => 2025])->assertUnprocessable(); // không có tab 2025
    }

    public function test_balance_import_reads_entitlement_not_total_taken_and_adds_used_carryover(): void
    {
        // Bố cục thật của tab "Annual Leave 2026": TOTAL.AL2026 (cột L) là TỔNG ĐÃ NGHỈ, TOTAL.2026 (cột O) mới là được hưởng.
        $head = ['Employee Code', 'Employee Name', 'Dept', 'Tittle', 'Category', 'Joined Date', 'Seniority time', 'YTY.Seniority',
            'BALANCE.AL2025', 'TAKEN.AL2025(Q1)', 'BALANCE.AL2025(Q1)', 'TOTAL.AL2026', 'YTD.NB2026', 'YTD.AL2026', 'TOTAL.2026',
            'TAKEN.AL2026', 'BALANCE.AL2026', '', '2601', '2602'];
        $r = fn ($code, $bal25, $q1, $usedAll, $total, $taken, $bal) => [$code, 'Giả', 'MKT', 'X', 'HO', '1-Jan-2020', 6, 2,
            $bal25, $q1, $bal25 - $q1, $usedAll, '', 10, $total, $taken, $bal, '', $usedAll, 0];
        $this->tabs['Annual Leave 2026'] = [['- ANNUAL LEAVE LOG 2026'], ['1', '2', '3'], $head,
            $r('VNM-HD-901', 3.5, 5, 11.5, 12, 8, 4),    // dùng hết 3.5 ngày phép 2025 trong quý 1
            $r('VNM-HD-902', -3.5, 7.5, 12, 15, 15.5, -0.5)]; // phép 2025 âm: cộng thêm vào số bị trừ
        $this->actingAs($this->hrUser)->postJson('/api/leave-sheet/balances', ['year' => 2026])->assertOk()
            ->assertJsonPath('rows.0.entitlement', 12)->assertJsonPath('rows.0.carry_used', 3.5)->assertJsonPath('rows.0.total', 15.5)
            ->assertJsonPath('rows.0.sheet_taken', 11.5)
            ->assertJsonPath('rows.1.entitlement', 15)->assertJsonPath('rows.1.carry_used', -3.5)->assertJsonPath('rows.1.total', 11.5);

        $this->postJson('/api/leave-sheet/balances', ['year' => 2026, 'apply' => true])->assertOk();
        $b = LeaveBalance::where(['employee_id' => $this->an->id, 'year' => 2026, 'type_key' => 'annual'])->first();
        $this->assertSame(15.5, (float) $b->days_total);                // 15.5 − 11.5 đã nghỉ = 4 = BALANCE.AL2026
        $this->assertStringContainsString('phép năm trước đã dùng 3.5', $b->note);
        $this->assertSame(11.5, (float) LeaveBalance::where('employee_id', $this->binh->id)->value('days_total')); // 11.5 − 12 = −0.5
    }
}
