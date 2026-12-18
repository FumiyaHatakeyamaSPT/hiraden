<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
    }

    private function signIn(User $actor): void
    {
        $this->actingAs($actor)
            ->withSession(['expires' => time() + 3600, 'version' => $actor->auth_version, 'epoch' => $actor->session_epoch])
            ->withHeader('X-Inspection-Account', $actor->company_id.'/'.$actor->id);
    }

    /** @return Collection<int, Email> */
    private function messagesTo(string $address, string $subject): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $message) => $message->getOriginalMessage())
            ->filter(fn (Email $email) => $email->getSubject() === $subject && $email->getTo()[0]->getAddress() === $address);
    }

    private function emailedCode(string $address): string
    {
        $message = $this->messagesTo($address, '確認コードのご案内')->last();
        $this->assertNotNull($message);
        $this->assertSame(1, preg_match('/確認コード　(\d{6})/u', $message->getTextBody(), $match));

        return $match[1];
    }

    private function requestChange(User $user, string $address): array
    {
        $this->postJson("/api/accounts/{$user->id}/email", ['email' => $address])->assertOk();

        return ['login_id' => $user->login_id, 'code' => $this->emailedCode($address)];
    }

    public function test_self_change_requires_new_mailbox_confirmation_and_notifies_the_original_address(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);
        $new = 'new@example.test';
        $confirmation = $this->requestChange($user, $new);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertCount(0, $this->messagesTo($user->email, '通知先メールアドレス変更のお知らせ'));

        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'test-password'])->assertOk();
        $this->assertSame($new, $user->fresh()->email);
        $notices = $this->messagesTo($user->email, '通知先メールアドレス変更のお知らせ');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString($user->login_id, $notices->first()->getTextBody());
        $this->assertDatabaseMissing('challenges', ['user_id' => $user->id, 'kind' => 'email']);
        $this->assertDatabaseHas('changes', ['actor' => $user->id, 'subject' => (string) $user->id, 'event' => 'email.confirm']);
    }

    public function test_unconfirmed_or_incorrect_credentials_leave_the_old_destination_and_reset_code_intact(): void
    {
        // Exercise several rejected attempts in one session within the same code's lifetime.
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = User::factory()->create();
        $this->signIn($user);
        $this->postJson('/api/reset', ['login_id' => $user->login_id])->assertOk();
        $confirmation = $this->requestChange($user, 'new@example.test');
        $this->postJson('/api/email/email', $confirmation)->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson('/api/email/email', ['code' => '000000', 'current_password' => 'test-password'] + $confirmation)->assertUnprocessable();
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertDatabaseHas('challenges', ['user_id' => $user->id, 'kind' => 'password', 'destination' => $user->email]);
        $this->assertCount(0, $this->messagesTo($user->email, '通知先メールアドレス変更のお知らせ'));
        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'test-password'])->assertOk();
        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'test-password'])->assertUnprocessable();
        $this->assertCount(1, $this->messagesTo($user->email, '通知先メールアドレス変更のお知らせ'));
    }

    public function test_manager_confirms_with_own_password_and_only_the_target_loses_its_old_reset_code(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $manager = User::factory()->create(['admin' => true, 'password' => 'manager-password']);
        $user = User::factory()->create(['company_id' => $manager->company_id, 'email' => $manager->email]);
        $this->signIn($manager);
        foreach ([$manager, $user] as $account) {
            $this->postJson('/api/reset', ['login_id' => $account->login_id])->assertOk();
        }
        $oldCode = $this->emailedCode($user->email);
        $new = 'employee@example.test';
        $confirmation = $this->requestChange($user, $new);
        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'test-password'])->assertUnprocessable();
        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'manager-password'])->assertOk();
        $this->assertCount(1, $this->messagesTo($user->email, '通知先メールアドレス変更のお知らせ'));
        $this->assertDatabaseHas('changes', ['actor' => $manager->id, 'subject' => (string) $user->id, 'event' => 'email.confirm']);
        $this->assertDatabaseHas('challenges', ['user_id' => $manager->id, 'kind' => 'password', 'destination' => $manager->email]);
        $this->assertSame($manager->email, $manager->fresh()->email);
        $this->assertDatabaseMissing('challenges', ['user_id' => $user->id, 'kind' => 'password']);
        $reset = ['login_id' => $user->login_id, 'password' => 'updated-test-password'];
        $this->postJson('/api/verify/password', $reset + ['code' => $oldCode])->assertUnprocessable();
        $this->travel(60)->seconds();
        $this->postJson('/api/reset', ['login_id' => $user->login_id])->assertOk();
        $this->postJson('/api/verify/password', $reset + ['code' => $this->emailedCode($new)])->assertOk();
        $this->assertTrue(Hash::check($reset['password'], $user->fresh()->password));
    }

    public function test_other_company_cannot_confirm_and_codes_addressed_to_a_former_mailbox_are_invalid(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);
        $confirmation = $this->requestChange($user, 'new@example.test');
        $this->signIn(User::factory()->create(['admin' => true]));
        $this->postJson('/api/email/email', $confirmation + ['current_password' => 'test-password'])->assertForbidden();
        $this->assertSame($user->email, $user->fresh()->email);
        DB::table('challenges')->insert(['kind' => 'password', 'user_id' => $user->id, 'digest' => Hash::make('456789'),
            'destination' => 'former@example.test', 'expires' => now()->addMinutes(5)]);
        $this->postJson('/api/verify/password', ['login_id' => $user->login_id, 'code' => '456789', 'password' => 'new-test-password'])->assertUnprocessable();
        $this->assertTrue(Hash::check('test-password', $user->fresh()->password));
    }

    public function test_notification_transport_failure_rolls_back_the_change_and_allows_retry(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = User::factory()->create();
        $this->signIn($user);
        $this->postJson('/api/reset', ['login_id' => $user->login_id])->assertOk();
        $confirmation = $this->requestChange($user, 'new@example.test') + ['current_password' => 'test-password'];
        $failOnce = true;
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$failOnce): void {
            if ($failOnce && $event->message->getSubject() === '通知先メールアドレス変更のお知らせ') {
                $failOnce = false;
                throw new TransportException('Synthetic mail delivery failure');
            }
        });
        $this->withoutExceptionHandling();
        $this->assertThrows(fn () => $this->postJson('/api/email/email', $confirmation), TransportException::class);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertDatabaseHas('challenges', ['user_id' => $user->id, 'kind' => 'password']);
        $this->assertDatabaseMissing('changes', ['subject' => (string) $user->id, 'event' => 'email.confirm']);
        $this->postJson('/api/email/email', $confirmation)->assertOk();
        $this->assertCount(1, $this->messagesTo($user->email, '通知先メールアドレス変更のお知らせ'));
    }
}
