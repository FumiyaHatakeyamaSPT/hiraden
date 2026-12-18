<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AuthenticationRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_work_activity_login_and_password_changes_have_independent_limits(): void
    {
        $user = User::factory()->create();
        $login = ['login_id' => $user->login_id, 'password' => 'test-password'];
        $this->getJson('/api/token')->assertOk();
        $this->postJson('/api/login', $login)->assertOk()->assertHeader('X-RateLimit-Remaining', '7');
        $this->withHeader('X-Inspection-Account', $user->company_id.'/'.$user->id);
        for ($i = 0; $i < 9; $i++) {
            $this->getJson('/api/customers')->assertOk();
        }
        $this->postJson('/api/password', ['current' => 'test-password', 'password' => 'changed-password'])
            ->assertOk()->assertHeader('X-RateLimit-Remaining', '7');
        $this->actingAs($user->fresh());
        $this->getJson('/api/customers')->assertOk()->assertHeader('X-RateLimit-Remaining', '230');
    }

    public function test_reset_request_limit_does_not_block_login_or_verification_of_a_delivered_code(): void
    {
        $user = User::factory()->create();
        $target = ['login_id' => $user->login_id];
        $result = $this->postJson('/api/reset', $target)->assertOk()->json();
        $this->postJson('/api/reset', ['login_id' => 'unknown-user'])->assertExactJson($result);
        $inactive = User::factory()->create(['active' => false]);
        $this->postJson('/api/reset', ['login_id' => $inactive->login_id])->assertExactJson($result);
        $this->postJson('/api/reset', $target)->assertExactJson($result);
        $this->postJson('/api/reset', $target)->assertTooManyRequests()->assertHeader('Retry-After');
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame(1, preg_match('/確認コード　(\d{6})/u', $messages->first()->getOriginalMessage()->getTextBody(), $matches));
        $this->postJson('/api/verify/password', $target + ['code' => $matches[1], 'password' => 'changed-password'])
            ->assertOk()->assertHeader('X-RateLimit-Remaining', '7');
        $this->postJson('/api/login', $target + ['password' => 'changed-password'])
            ->assertOk()->assertHeader('X-RateLimit-Remaining', '7');
    }

    public function test_resends_share_an_account_cooldown_across_callers_but_not_across_shared_mailboxes(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $manager = User::factory()->create(['admin' => true, 'company_id' => $user->company_id, 'email' => $user->email]);
        $challenge = DB::table('challenges')->where(['user_id' => $user->id, 'kind' => 'password']);
        $target = ['login_id' => $user->login_id];
        $this->postJson('/api/reset', $target)->assertOk()->assertJsonPath('resend_interval_seconds', 60);
        $challenge->update(['attempts' => 1]);
        $original = $challenge->first();
        $this->travel(59)->seconds();
        $this->actingAs($manager);
        $this->postJson('/api/reset', ['login_id' => strtoupper($user->login_id)])->assertOk();
        $this->assertEquals($original, $challenge->first());
        $this->postJson('/api/reset', ['login_id' => $manager->login_id])->assertOk();
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        $this->assertDatabaseHas('challenges', ['user_id' => $manager->id, 'destination' => $user->email]);
        $this->travel(1)->seconds();
        $this->postJson('/api/reset', $target)->assertOk();
        $this->assertCount(3, $messages);
        $this->assertNotSame($original->digest, $challenge->value('digest'));
        $this->assertDatabaseHas('challenges', ['user_id' => $user->id, 'attempts' => 0]);
    }

    public function test_upgrade_keeps_a_recently_sent_code_valid_for_the_rest_of_its_resend_interval(): void
    {
        $this->freezeSecond();
        $account = User::factory()->create();
        $target = ['login_id' => $account->login_id];
        $this->postJson('/api/reset', $target)->assertOk();
        $challenge = DB::table('challenges')->where(['user_id' => $account->id, 'kind' => 'password']);
        $before = $challenge->first();
        DB::table('users')->where('id', $account->id)->update(['password_reset_sent_at' => null]);
        $this->travel(40)->seconds();
        $migration = require database_path('migrations/2026_11_25_091256_add_password_reset_sent_at_to_users_table.php');
        $migration->up();
        $this->postJson('/api/reset', $target)->assertOk();
        $this->assertEquals($before, $challenge->first());
        $this->travel(20)->seconds();
        $this->postJson('/api/reset', $target)->assertOk();
        $this->assertNotSame($before->digest, $challenge->value('digest'));
    }

    public function test_mail_failure_preserves_the_previous_code_and_allows_immediate_retry(): void
    {
        $user = User::factory()->create();
        $target = ['login_id' => $user->login_id];
        $this->postJson('/api/reset', $target)->assertOk();
        $previousSend = $user->fresh()->password_reset_sent_at;
        $challenge = DB::table('challenges')->where(['user_id' => $user->id, 'kind' => 'password']);
        $previousCode = $challenge->first();
        $this->travel(60)->seconds();
        $fail = true;
        Event::listen(MessageSending::class, function () use (&$fail): void {
            if ($fail) {
                $fail = false;
                throw new TransportException('Synthetic delivery failure');
            }
        });
        $this->withoutExceptionHandling();
        $this->assertThrows(fn () => $this->postJson('/api/reset', $target), TransportException::class);
        $this->assertEquals($previousCode, $challenge->first());
        $this->assertEquals($previousSend, $user->fresh()->password_reset_sent_at);
        $this->postJson('/api/reset', $target)->assertOk();
        $this->assertNotSame($previousCode->digest, $challenge->value('digest'));
    }
}
