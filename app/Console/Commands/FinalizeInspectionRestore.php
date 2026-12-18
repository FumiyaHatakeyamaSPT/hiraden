<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class FinalizeInspectionRestore extends Command
{
    use ConfirmableTrait;

    protected $signature = 'inspection:finalize-restore {--force : 本番設定の復旧先でも確認を省略する}';

    protected $description = '復旧したDBのログイン状態と確認コードを公開再開前に失効させる';

    public function handle(): int
    {
        $this->line('対象データベース　'.DB::connection()->getDatabaseName());
        if (! $this->confirmToProceed('接続先DBの全利用者をログアウトし、確認コードを失効させます。')) {
            return self::FAILURE;
        }

        DB::transaction(function (): void {
            DB::table('users')->increment('auth_version', 1, ['session_epoch' => (string) Str::uuid(), 'password_reset_sent_at' => null]);
            // Login accepts the adjacent time steps too. Keep any later counter already consumed.
            $lastStep = (new Google2FA)->getTimestamp() + User::MFA_WINDOW;
            DB::table('users')->whereNotNull('mfa_secret')->where('mfa_counter', '<', $lastStep)
                ->update(['mfa_counter' => $lastStep]);
            DB::table('challenges')->delete();
            DB::table('sessions')->delete();
        });

        $this->info('復旧前のログイン状態と確認コードを失効させました。各利用者は再ログインしてください。');

        return self::SUCCESS;
    }
}
