<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['expires' => time() + 3600, 'version' => $user->auth_version, 'epoch' => $user->session_epoch])
            ->withHeader('X-Inspection-Account', $user->company_id.'/'.$user->id);
    }

    private function newSession(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
    }

    public function test_regular_user_enrolls_with_own_password_and_must_use_a_fresh_code_at_login(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);
        $url = "/api/accounts/{$user->id}/mfa";
        $this->postJson($url, ['password' => 'incorrect'])->assertForbidden();
        $password = ['password' => 'test-password'];
        $secret = $this->postJson($url, $password)->assertOk()->json('secret');
        $this->getJson('/api/session')->assertOk()->assertJsonPath('user.mfa', false);
        $this->assertNull($user->fresh()->mfa_secret);
        $this->postJson($url, $password + ['code' => 'invalid'])->assertUnprocessable();

        $totp = new Google2FA;
        $setupCode = $totp->getCurrentOtp($secret);
        $this->postJson($url, $password + ['code' => $setupCode])->assertOk()->assertSessionMissing('setup_secret');
        $this->assertSame($secret, $user->fresh()->mfa_secret);
        $this->assertNotSame($secret, DB::table('users')->where('id', $user->id)->value('mfa_secret'));

        $this->newSession();
        $login = ['login_id' => $user->login_id] + $password;
        $this->postJson('/api/login', ['password' => 'incorrect'] + $login)->assertUnprocessable()->assertJsonMissingPath('mfa_required');
        $this->postJson('/api/login', ['login_id' => 'unknown-user'] + $password)->assertUnprocessable()->assertJsonMissingPath('mfa_required');
        $this->postJson('/api/login', $login)->assertUnprocessable()->assertJsonPath('mfa_required', true)->assertJsonMissingPath('user');
        $this->assertGuest();
        $this->postJson('/api/login', $login + ['code' => $setupCode])->assertUnprocessable()->assertJsonPath('mfa_required', true);
        $this->assertGuest();
        $loginCode = $totp->oathTotp($secret, $totp->getTimestamp() + 1);
        $this->postJson('/api/login', $login + ['code' => $loginCode])->assertOk()
            ->assertJsonPath('user.mfa', true)->assertJsonPath('user.admin', false)->assertJsonMissingPath('user.mfa_secret');
        $this->newSession();
        $this->postJson('/api/login', $login + ['code' => $loginCode])->assertUnprocessable();
    }

    public function test_role_changes_and_reactivation_keep_enrollment_and_invalidate_previous_sessions(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $manager = User::factory()->create(['admin' => true]);
        $user = User::factory()->create(['admin' => true, 'company_id' => $manager->company_id]);
        $totp = new Google2FA;
        $user->mfa_secret = $totp->generateSecretKey();
        $user->save();
        $login = ['login_id' => $user->login_id, 'password' => 'test-password'];
        $this->signIn($manager);
        $url = "/api/accounts/{$user->id}";
        $this->patchJson($url, ['admin' => false])->assertOk();
        $this->signIn($user->fresh());
        $this->withSession(['version' => $user->auth_version])->getJson('/api/session')->assertUnauthorized();
        $this->newSession();
        $this->postJson('/api/login', $login)->assertUnprocessable();
        $code = $totp->getCurrentOtp($user->mfa_secret);
        $this->postJson('/api/login', $login + ['code' => $code])->assertOk()->assertJsonPath('user.admin', false);
        $counter = $user->fresh()->mfa_counter;

        $this->signIn($manager);
        $this->patchJson($url, ['active' => false])->assertOk();
        $this->patchJson($url, ['active' => true, 'admin' => true])->assertOk();
        $this->assertSame($user->mfa_secret, $user->fresh()->mfa_secret);
        $this->assertSame($counter, $user->fresh()->mfa_counter);
        $this->newSession();
        $this->postJson('/api/login', $login)->assertUnprocessable();
        $this->postJson('/api/login', $login + ['code' => $code])->assertUnprocessable();
        $this->postJson('/api/login', $login + ['code' => $totp->oathTotp($user->mfa_secret, $totp->getTimestamp() + 1)])
            ->assertOk()->assertJsonPath('user.admin', true)->assertJsonPath('user.mfa', true);
    }

    public function test_only_verified_company_admin_can_reset_another_users_factor(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['mail.default' => 'array']);
        $user = User::factory()->create();
        $user->mfa_secret = (new Google2FA)->generateSecretKey();
        $user->save();
        $manager = User::factory()->create(['company_id' => $user->company_id, 'admin' => true, 'password' => 'manager-password']);
        $url = "/api/accounts/{$user->id}/mfa";
        $disable = ['action' => 'disable', 'verified' => true];
        $this->signIn($user);
        $this->postJson($url, $disable + ['password' => 'test-password'])->assertForbidden();
        $this->signIn(User::factory()->create(['company_id' => $user->company_id]));
        $this->postJson($url, $disable + ['password' => 'test-password'])->assertForbidden();
        $this->signIn(User::factory()->create(['admin' => true]));
        $this->postJson($url, $disable + ['password' => 'test-password'])->assertForbidden();
        $this->signIn($manager);
        $this->postJson("/api/accounts/{$manager->id}/mfa", $disable + ['password' => 'manager-password'])->assertUnprocessable();
        $this->postJson($url, ['action' => 'disable', 'password' => 'manager-password'])->assertUnprocessable();
        $this->postJson($url, $disable + ['password' => 'test-password'])->assertForbidden();
        $this->assertSame($user->mfa_secret, $user->fresh()->mfa_secret);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        $listed = collect($this->getJson('/api/accounts')->assertOk()->json())->firstWhere('id', $user->id);
        $this->assertTrue($listed['mfa']);
        $this->assertArrayNotHasKey('mfa_secret', $listed);

        $this->postJson($url, $disable + ['password' => 'manager-password'])->assertOk();
        $this->assertNull($user->fresh()->mfa_secret);
        $this->assertGreaterThan($user->auth_version, $user->fresh()->auth_version);
        $this->assertDatabaseHas('changes', ['actor' => $manager->id, 'subject' => (string) $user->id, 'event' => 'mfa.reset']);
        $notice = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame($user->email, $notice->getTo()[0]->getAddress());
        $this->assertSame('二段階認証の解除', $notice->getSubject());
        $this->newSession();
        $this->postJson('/api/login', ['login_id' => $user->login_id, 'password' => 'test-password'])->assertOk()->assertJsonPath('user.mfa', false);
    }

    public function test_maintenance_recovery_includes_enrolled_regular_users_after_identity_verification(): void
    {
        config(['mail.default' => 'array']);
        $user = User::factory()->create();
        $user->mfa_secret = (new Google2FA)->generateSecretKey();
        $user->save();
        $options = ['login_id' => $user->login_id, '--operator' => 'テスト担当'];
        $this->artisan('inspection:recover-mfa', $options)->assertFailed();
        $this->assertNotNull($user->fresh()->mfa_secret);
        $this->artisan('inspection:recover-mfa', $options + ['--verified' => true])->assertSuccessful();
        $this->assertNull($user->fresh()->mfa_secret);
        $this->assertDatabaseHas('maintenance_recoveries', ['user_id' => $user->id, 'operator' => 'テスト担当']);
        $this->assertSame($user->email, Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getTo()[0]->getAddress());
    }
}
