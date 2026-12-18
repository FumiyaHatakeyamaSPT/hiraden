<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InitialPasswordSetupTest extends TestCase
{
    use RefreshDatabase;

    private function latestCode(): string
    {
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()
            ->last(fn ($sent) => in_array($sent->getOriginalMessage()->getSubject(), ['初回設定の確認コード', '確認コードのご案内'], true));
        $body = $message->getOriginalMessage()->getTextBody();
        $this->assertSame(1, preg_match('/確認コード　([0-9]{6})/', $body, $match));

        return $match[1];
    }

    public function test_both_registration_paths_send_only_instructions_until_the_user_requests_a_code(): void
    {
        config(['inspection.public_registration' => true]);
        $this->get(route('first-login'))->assertOk();
        $this->post('/provision', ['name' => '最初の管理者', 'company' => '点検会社', 'login_id' => 'first-admin', 'email' => 'admin@example.test'])->assertOk();
        $manager = User::factory()->create(['admin' => true]);
        $this->postJson('/api/login', ['login_id' => $manager->login_id, 'password' => 'test-password'])->assertOk();
        $this->withHeader('X-Inspection-Account', $manager->company_id.'/'.$manager->id)
            ->postJson('/api/accounts', ['name' => '点検担当', 'email' => 'worker@example.test', 'login_id' => 'new-worker'])->assertOk();
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        foreach (['first-admin', 'new-worker'] as $index => $id) {
            $user = User::where('login_id', $id)->firstOrFail();
            $this->assertTrue($user->password_setup_required);
            $message = $messages[$index]->getOriginalMessage();
            $this->assertSame($user->email, $message->getTo()[0]->getAddress());
            $this->assertStringContainsString($id, $message->getTextBody());
            $this->assertStringContainsString('初回設定', $message->getTextBody());
            $this->assertStringContainsString(route('first-login'), $message->getTextBody());
            $this->assertDoesNotMatchRegularExpression('/[0-9]{6}|初回パスワード/u', $message->getTextBody());
        }
        $this->assertDatabaseEmpty('challenges');
    }

    public function test_setup_code_sets_only_its_own_pending_accounts_password_and_never_logs_in(): void
    {
        $user = User::factory()->create(['password_setup_required' => true]);
        $other = User::factory()->create(['password_setup_required' => true, 'email' => $user->email]);
        $id = ['login_id' => $user->login_id];
        $this->postJson('/api/login', $id + ['password' => 'test-password'])->assertUnprocessable();
        $this->postJson('/api/setup', $id)->assertOk();
        $code = $this->latestCode();
        $set = ['code' => $code, 'password' => 'new-personal-pass'];
        $this->postJson('/api/login', $id + ['password' => $code])->assertUnprocessable();
        $this->getJson('/api/customers')->assertUnauthorized();
        $this->postJson('/api/verify/password', $id + $set)->assertUnprocessable();
        $this->postJson('/api/verify/setup', ['login_id' => $other->login_id] + $set)->assertUnprocessable();
        $this->postJson('/api/verify/setup', $id + ['password' => 'short', 'code' => $code])->assertUnprocessable();
        $this->postJson('/api/verify/setup', $id + $set)->assertOk();
        $this->postJson('/api/verify/setup', $id + $set)->assertUnprocessable();
        $this->assertDatabaseEmpty('challenges');
        $this->assertTrue($other->fresh()->password_setup_required);
        $this->assertFalse($user->fresh()->password_setup_required);
        $this->getJson('/api/customers')->assertUnauthorized();
        $this->postJson('/api/login', $id + ['password' => $set['password']])->assertOk();
        $this->getJson('/api/customers')->assertOk();
        $this->postJson('/api/setup', $id)->assertOk();
        $this->assertDatabaseEmpty('challenges');
    }

    public function test_setup_enforces_cooldown_replacement_expiry_and_five_failed_attempts(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->freezeSecond();
        $user = User::factory()->create(['password_setup_required' => true]);
        $id = ['login_id' => $user->login_id];
        $check = fn (string $code) => $this->postJson('/api/verify/setup', $id + ['password' => 'chosen-password', 'code' => $code]);
        $this->postJson('/api/setup', $id)->assertOk()->assertJsonPath('resend_interval_seconds', 60);
        $first = $this->latestCode();
        $row = DB::table('challenges')->where(['user_id' => $user->id, 'kind' => 'setup'])->first();
        $this->assertTrue(Hash::check($first, $row->digest));
        $this->assertSame($user->email, $row->destination);
        $this->travel(59)->seconds();
        $this->postJson('/api/setup', $id)->assertOk();
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->travel(1)->seconds();
        $this->postJson('/api/setup', $id)->assertOk();
        $second = $this->latestCode();
        $this->assertNotSame($first, $second);
        for ($n = 0; $n < 5; $n++) {
            $check($first)->assertUnprocessable();
        }
        $check($second)->assertUnprocessable();
        $this->assertDatabaseHas('challenges', ['user_id' => $user->id, 'kind' => 'setup', 'attempts' => 5]);
        $this->travel(60)->seconds();
        $this->postJson('/api/setup', $id)->assertOk();
        $third = $this->latestCode();
        $this->travel(5)->minutes();
        $check($third)->assertUnprocessable();
        $this->postJson('/api/setup', $id)->assertOk();
        $check($this->latestCode())->assertOk();
    }

    public function test_ineligible_ids_receive_the_same_response_and_no_setup_code(): void
    {
        $existing = User::factory()->create();
        $disabled = User::factory()->create(['password_setup_required' => true, 'active' => false]);
        $pending = User::factory()->create(['password_setup_required' => true]);
        $this->postJson('/api/reset', ['login_id' => $pending->login_id])->assertOk();
        $expected = $this->postJson('/api/setup', ['login_id' => 'missing-user'])->assertOk()->json();
        foreach ([$existing, $disabled] as $user) {
            $this->postJson('/api/setup', ['login_id' => $user->login_id])->assertExactJson($expected);
        }
        $this->assertDatabaseEmpty('challenges');
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->postJson('/api/setup', ['login_id' => $pending->login_id])->assertExactJson($expected);
    }

    public function test_issued_setup_code_is_invalid_after_a_change_of_notification_address(): void
    {
        $manager = User::factory()->create(['admin' => true]);
        $user = User::factory()->create(['company_id' => $manager->company_id, 'password_setup_required' => true]);
        $id = ['login_id' => $user->login_id];
        $this->postJson('/api/setup', $id)->assertOk();
        $old = $this->latestCode();
        $this->postJson('/api/login', ['login_id' => $manager->login_id, 'password' => 'test-password'])->assertOk();
        $this->withHeader('X-Inspection-Account', $manager->company_id.'/'.$manager->id)
            ->postJson('/api/accounts/'.$user->id.'/email', ['email' => 'replacement@example.test'])->assertOk();
        $this->postJson('/api/email/email', $id + ['current_password' => 'test-password', 'code' => $this->latestCode()])->assertOk();
        $this->assertDatabaseMissing('challenges', ['kind' => 'setup', 'user_id' => $user->id]);
        $this->postJson('/api/verify/setup', $id + ['password' => 'chosen-password', 'code' => $old])->assertUnprocessable();
        $this->assertTrue($user->fresh()->password_setup_required);
    }

    public function test_pre_upgrade_six_digit_password_is_retired_and_existing_personal_password_still_works(): void
    {
        $old = User::factory()->create(['password' => '123456']);
        $id = ['login_id' => $old->login_id];
        $this->postJson('/api/login', $id + ['password' => '123456'])->assertUnprocessable();
        $this->getJson('/api/session')->assertUnauthorized();
        $this->postJson('/api/reset', $id)->assertOk();
        $this->postJson('/api/verify/password', $id + ['code' => $this->latestCode(), 'password' => 'personal-password'])->assertOk();
        $this->postJson('/api/login', $id + ['password' => 'personal-password'])->assertOk();
        Auth::forgetGuards();
        $this->flushSession();
        $existing = User::factory()->create();
        $this->postJson('/api/login', ['login_id' => $existing->login_id, 'password' => 'test-password'])->assertOk();
    }
}
