<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

class SendAccountNotice implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(private int $recipient, private string $subject, private string $body) {}

    public function handle(): void
    {
        $user = User::find($this->recipient);
        if ($user?->active) {
            Mail::raw($this->body, fn ($mail) => $mail->to($user->email)->subject($this->subject));
        }
    }
}
