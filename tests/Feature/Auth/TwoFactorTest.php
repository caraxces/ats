<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Luồng bật 2FA và đăng nhập có 2FA, đúng các request giao diện gửi đi. */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function otp(User $u): string
    {
        return (new Google2FA)->getCurrentOtp(decrypt($u->fresh()->two_factor_secret));
    }

    /** User vừa đăng nhập, tự bật 2FA trong "Tài khoản": bật, lấy QR, trả về user. */
    private function adminStartingSetup(): User
    {
        $admin = User::factory()->role('admin')->create();
        $this->postJson('/login', ['email' => $admin->email, 'password' => 'password-123'])->assertOk();
        $this->getJson('/user/confirmed-password-status')->assertOk()->assertJson(['confirmed' => true]);
        $this->postJson('/user/two-factor-authentication')->assertOk();
        $this->getJson('/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg', 'url']);

        return $admin;
    }

    public function test_setup_accepts_code_typed_with_spaces_or_dashes(): void
    {
        $admin = $this->adminStartingSetup();
        $code = $this->otp($admin);

        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => substr($code, 0, 3).' '.substr($code, 3)])
            ->assertOk();
        $this->assertNotNull($admin->fresh()->two_factor_confirmed_at);
        $this->assertCount(8, $this->getJson('/user/two-factor-recovery-codes')->json());
    }

    public function test_wrong_code_gets_vietnamese_message_and_stays_unconfirmed(): void
    {
        $admin = $this->adminStartingSetup();
        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', fn ($m) => str_starts_with($m, 'Mã xác thực không đúng'));
        $this->assertNull($admin->fresh()->two_factor_confirmed_at);
        $this->getJson('/api/jobs')->assertOk(); // chưa bật xong 2FA vẫn dùng hệ thống bình thường
    }

    public function test_staff_can_enable_and_disable_two_factor(): void
    {
        $staff = User::factory()->create();
        $this->postJson('/login', ['email' => $staff->email, 'password' => 'password-123'])->assertOk();
        $this->postJson('/user/two-factor-authentication')->assertOk();
        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => $this->otp($staff)])->assertOk();
        $this->assertTrue($staff->fresh()->hasTwoFactor());
        $this->deleteJson('/user/two-factor-authentication')->assertOk();
        $this->assertFalse($staff->fresh()->hasTwoFactor());
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor', false);
    }

    public function test_reopening_setup_keeps_secret_and_force_regenerates_it(): void
    {
        $admin = $this->adminStartingSetup();
        $first = $admin->fresh()->two_factor_secret;
        $this->postJson('/user/two-factor-authentication')->assertOk();
        $this->assertSame(decrypt($first), decrypt($admin->fresh()->two_factor_secret)); // đã quét rồi thì vẫn dùng được

        $this->postJson('/user/two-factor-authentication', ['force' => true])->assertOk(); // "Tạo mã QR mới"
        $this->assertNotSame(decrypt($first), decrypt($admin->fresh()->two_factor_secret));
    }

    public function test_login_challenge_accepts_spaced_code_and_recovery_code(): void
    {
        $admin = $this->adminStartingSetup();
        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => $this->otp($admin)])->assertOk();
        $recovery = $this->getJson('/user/two-factor-recovery-codes')->json(0);
        $this->postJson('/logout');

        // Lần đăng nhập sau: hỏi mã.
        $this->postJson('/login', ['email' => $admin->email, 'password' => 'password-123'])->assertOk()->assertJson(['two_factor' => true]);
        $this->assertGuest();
        $this->postJson('/two-factor-challenge', ['code' => '000-000'])->assertStatus(422);
        $this->postJson('/two-factor-challenge', ['recovery_code' => ' '.$recovery.' '])->assertNoContent();
        $this->assertAuthenticatedAs($admin);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor', true);
    }
}
