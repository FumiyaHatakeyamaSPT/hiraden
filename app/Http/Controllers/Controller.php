<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

abstract class Controller
{
    protected function record(User $actor, string $event, string $subject, array $details = []): void
    {
        DB::table('changes')->insert([
            'actor' => $actor->id,
            'event' => $event,
            'subject' => $subject,
            'details' => Crypt::encryptString(json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            'created_at' => now()]);
    }

    protected function notify(string $email, string $subject, string $body): void
    {
        Mail::raw($body, fn ($mail) => $mail->to($email)->subject($subject));
    }

    protected function fingerprint(string $id, array $data): string
    {
        $sort = function (array $items) use (&$sort): array {
            if (! array_is_list($items)) {
                ksort($items);
            }
            foreach ($items as $key => $value) {
                if (is_array($value)) {
                    $items[$key] = $sort($value);
                }
            }

            return $items;
        };

        return hash('sha256', $id.json_encode($sort($data), JSON_THROW_ON_ERROR));
    }

    protected function replayed(User $user, string $token, string $digest): ?object
    {
        $previous = DB::table('writes')->where(['user_id' => $user->id, 'token' => $token])->first();
        abort_if($previous && ! hash_equals($previous->digest, $digest), 409, '同じ登録番号に異なる内容が指定されました。');

        return $previous;
    }

    protected function remember(User $user, string $token, string $digest, string $id, int $version): void
    {
        DB::table('writes')->insert(['user_id' => $user->id, 'token' => $token, 'digest' => $digest, 'subject' => $id, 'version' => $version]);
    }
}
