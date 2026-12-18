<?php

use App\Jobs\SendAccountNotice;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Schedule::command('queue:work database --stop-when-empty --max-time=45 --timeout=30')->everyMinute()->withoutOverlapping(5);
Schedule::command('inspection:backup')->dailyAt('02:00')->timezone('Asia/Tokyo')->withoutOverlapping(120)->onFailure(function () {
    Log::error('日次バックアップに失敗しました。');
    if ($email = config('inspection.alert_email')) {
        Mail::raw('日次バックアップに失敗しました。保管先と実行記録を確認してください。', fn ($m) => $m->to($email)->subject('保安点検 バックアップ失敗'));
    }
});
Artisan::command('inspection:demo', function () {
    if (! app()->environment('local') || DB::connection()->getDriverName() !== 'sqlite') {
        $this->error('ローカルのSQLite専用です。');

        return 1;
    }
    if (User::where('login_id', 'local-admin')->exists()) {
        $this->info('デモは既に作成済みです。');

        return 0;
    }
    $password = Str::random(16);
    DB::transaction(function () use ($password) {
        $co = Company::create(['name' => '青葉電気保安（デモ）']);
        $u = User::create(['name' => '佐藤 光', 'email' => 'local@example.test', 'company_id' => $co->id, 'login_id' => 'local-admin', 'admin' => true, 'password' => $password]);
        foreach ([['あおば第一工場', '横浜市緑区'], ['みなと物流センター', '横浜市中区'], ['青葉オフィス', '川崎市幸区']] as $n => [$name,$location]) {
            $settings = ['monthly_months' => range(1, 12), 'annual_months' => [now('Asia/Tokyo')->month], 'equipment' => [['id' => (string) Str::uuid(), 'type' => 'transformer', 'name' => '動力変圧器', 'model' => 'TR-200', 'serial' => 'A-103']], 'annual_tests' => ['ground', 'low', 'high'], 'multiplier' => 1];
            $c = Customer::create(['company_id' => $co->id, 'name' => $name, 'location' => $location, 'settings' => $settings]);
            DB::table('assignments')->insert(['user_id' => $u->id, 'customer_id' => $c->id, 'role' => 'manager']);
            if ($n === 0) {
                Report::create(['customer_id' => $c->id, 'kind' => 'monthly', 'date' => now('Asia/Tokyo')->toDateString(), 'fields' => ['visit_weather' => '晴れ', 'current_all' => '1240.5'], 'snapshot' => ['settings' => $settings, 'customer' => $name, 'inspector' => $u->name, 'company' => $co->name], 'updated_by' => $u->id, 'complete' => true]);
            }
        }
    });
    $this->info('ログインID　local-admin');
    $this->info('初回ローカルパスワード　'.$password);

    return 0;
})->purpose('新アプリのローカル確認用データを一度だけ作成');

Artisan::command('inspection:recover-mfa {login_id} {--operator=} {--verified}', function () {
    $operator = $this->option('operator');
    if (! $operator || ! $this->option('verified')) {
        $this->error('本人確認の完了と保守担当者名が必要です。');

        return 1;
    }
    DB::transaction(function () use ($operator) {
        $user = User::where(['login_id' => $this->argument('login_id'), 'active' => true])->lockForUpdate()->firstOrFail();
        if (! $user->mfa_secret) {
            throw new RuntimeException('二段階認証は有効になっていません。');
        }
        $user->mfa_secret = null;
        $user->mfa_counter = 0;
        $user->auth_version++;
        $user->save();
        DB::table('maintenance_recoveries')->insert(['user_id' => $user->id, 'operator' => $operator, 'created_at' => now()]);
        SendAccountNotice::dispatch($user->id, '二段階認証の復旧', '本人確認のうえ保守担当者が二段階認証を解除しました。');
    });
    $this->info('本人への案内を登録し、既存の認証を失効させました。');

    return 0;
})->purpose('社内で復旧できない利用者の二段階認証を本人確認後に解除');
