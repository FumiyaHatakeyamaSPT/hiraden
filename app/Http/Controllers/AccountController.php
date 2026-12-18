<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AccountController extends Controller
{
    public static function newAccountRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:254',
            'login_id' => ['nullable', 'regex:/^[a-z0-9._-]{3,80}$/', Rule::unique('login_names', 'name')]];
    }

    public function index(Request $r)
    {
        abort_unless($r->user()->admin, 403);

        return User::where('company_id', $r->user()->company_id)->orderBy('name')
            ->select(['id', 'name', 'login_id', 'email', 'active', 'admin', 'password_setup_required', 'profile'])
            ->selectRaw('mfa_secret IS NOT NULL AS mfa')->withCasts(['mfa' => 'boolean'])->get()
            ->map(fn (User $account): array => [...$account->toArray(), 'profile' => $account->documentProfile()]);
    }

    public function create(Request $r, SessionController $sessions)
    {
        abort_unless($r->user()->admin, 403);
        $r->validate([...self::newAccountRules(), 'admin' => 'boolean']);

        return DB::transaction(fn () => ['login_id' => $sessions->newAccount($r, $r->user()->company_id, $r->boolean('admin'))->login_id]);
    }

    private function allowed(User $user, User $account): void
    {
        abort_unless($account->company_id === $user->company_id && ($user->admin || $user->is($account)), 403);
    }

    public function update(Request $r, User $account)
    {
        abort_unless($r->user()->admin && $r->user()->company_id === $account->company_id, 403, '利用者情報は自社の会社管理者が更新できます。');
        $r->validate([
            'active' => 'sometimes|boolean',
            'admin' => 'sometimes|boolean',
            'login_id' => ['sometimes', 'regex:/^[a-z0-9._-]{3,80}$/'],
            'name' => 'sometimes|required|string|max:255',
            'profile' => ['sometimes', Rule::array(User::PROFILE_FIELDS)],
            'profile.*' => 'nullable|string|max:255']);

        return DB::transaction(function () use ($r, $account) {
            Company::whereKey($account->company_id)->lockForUpdate()->firstOrFail();
            $account = User::lockForUpdate()->findOrFail($account->id);
            $actor = User::lockForUpdate()->findOrFail($r->user()->id);
            abort_unless($actor->active && $actor->admin && $actor->company_id === $account->company_id, 403, '利用者情報は自社の会社管理者が更新できます。');
            if ($r->hasAny(['admin', 'active'])) {
                $account->fill($r->only('admin', 'active'));
                if (! $account->active || ! $account->admin) {
                    abort_unless(User::where('company_id', $account->company_id)->where('id', '!=', $account->id)->where([
                        'admin' => true,
                        'active' => true])->exists(), 422, '最後の会社管理者は解除できません。');
                }
                if ($account->isDirty('active') && ! $account->active) {
                    $ids = DB::table('assignments')->where(['user_id' => $account->id, 'role' => 'manager'])->pluck('customer_id');
                    foreach ($ids as $id) {
                        abort_unless(DB::table('assignments')->join('users', 'users.id', '=', 'user_id')->where([
                            'customer_id' => $id,
                            'role' => 'manager',
                            'users.active' => true])->where('user_id', '!=', $account->id)->exists(), 422, '別の顧客管理者を先に割り当ててください。');
                    }
                    DB::table('assignments')->where('user_id', $account->id)->delete();
                }
                if ($account->isDirty(['active', 'admin'])) {
                    $account->auth_version++;
                }
            }
            if ($r->filled('login_id') && $r->login_id !== $account->login_id) {
                $previous = DB::table('login_names')->where('name', $r->login_id)->value('user_id');
                abort_if($previous && $previous !== $account->id, 422, 'このログインIDは使用されています。');
                if (! $previous) {
                    DB::table('login_names')->insert(['name' => $r->login_id, 'user_id' => $account->id]);
                }
                $account->login_id = $r->login_id;
            }
            $account->fill($r->only('name'));
            if ($r->has('profile')) {
                $account->profile = array_replace($account->profile ?? [], $r->input('profile'));
            }
            if ($account->password_setup_required && $account->isDirty(['login_id', 'active'])) {
                DB::table('challenges')->where(['user_id' => $account->id, 'kind' => 'setup'])->delete();
                $account->password_reset_sent_at = null;
            }
            $this->record($actor, 'account.update', (string) $account->id, array_keys($account->getDirty()));
            $account->save();

            return ['ok' => true];
        });
    }

    private function issue(User $account, string $kind, string $destination): void
    {
        $key = ['user_id' => $account->id, 'kind' => $kind];
        $previous = DB::table('challenges')->where($key)->value('digest');
        do {
            $code = (string) random_int(100000, 999999);
        } while ($previous !== null && Hash::check($code, $previous));
        DB::table('challenges')->updateOrInsert($key, [
            'digest' => Hash::make($code),
            'destination' => $destination,
            'expires' => now()->addMinutes(5),
            'attempts' => 0]);
        $subject = $kind === 'setup' ? '初回設定の確認コード' : '確認コードのご案内';
        $this->notify($destination, $subject, "ログインID　{$account->login_id}\n確認コード　{$code}\n5分以内に入力してください。");
    }

    public function reset(Request $r, string $kind = 'password'): array
    {
        $r->validate(['login_id' => 'required|string|max:80']);
        $waitSeconds = (int) config('auth.passwords.users.throttle');
        DB::transaction(function () use ($r, $waitSeconds, $kind): void {
            $account = User::where(['login_id' => strtolower($r->login_id), 'active' => true])->lockForUpdate()->first();
            if (! $account || $account->password_setup_required !== ($kind === 'setup') || $account->password_reset_sent_at?->gt(now()->subSeconds($waitSeconds))) {
                return;
            }
            DB::table('users')->where('id', $account->id)->update(['password_reset_sent_at' => now()]);
            $this->issue($account, $kind, $account->email);
        }, attempts: 3);

        return ['ok' => true, 'resend_interval_seconds' => $waitSeconds];
    }

    public function email(Request $r, User $account)
    {
        $this->allowed($r->user(), $account);
        $r->validate(['email' => 'required|email|max:254']);
        DB::transaction(function () use ($account, $r): void {
            $locked = User::lockForUpdate()->findOrFail($account->id);
            $this->issue($locked, 'email', $r->email);
        });
        $this->record($r->user(), 'email.request', (string) $account->id);
        if (! $r->user()->is($account)) {
            $this->notify($account->email, '通知先変更のお知らせ', '会社管理者が通知先メールの変更を申請しました。');
        }

        return ['ok' => true];
    }

    public function verify(Request $r, string $kind)
    {
        $r->validate([
            'login_id' => 'required|string|max:80',
            'code' => 'required|digits:6',
            'password' => Rule::when($kind !== 'email', 'required|string|min:8|max:128', 'prohibited'),
            'current_password' => Rule::when($kind === 'email', 'required|string|max:255', 'prohibited'),
        ], ['current_password.required' => '操作する方の現在のパスワードを入力してください。']);
        $ok = DB::transaction(function () use ($r, $kind) {
            $user = User::where(['login_id' => strtolower($r->login_id), 'active' => true])->lockForUpdate()->first();
            if (! $user || ($kind !== 'email' && $user->password_setup_required !== ($kind === 'setup'))) {
                return false;
            }
            if ($kind === 'email') {
                $actor = $r->user()->is($user) ? $user : User::lockForUpdate()->findOrFail($r->user()->id);
                abort_unless($actor->active && $actor->auth_version === $r->session()->get('version'), 401, 'ログインし直してください。');
                $this->allowed($actor, $user);
                if (! Hash::check($r->input('current_password'), $actor->password)) {
                    throw ValidationException::withMessages(['current_password' => '操作する方の現在のパスワードを確認してください。']);
                }
            }
            $query = DB::table('challenges')->where(['user_id' => $user->id, 'kind' => $kind]);
            $row = $query->lockForUpdate()->first();
            if (! $row || $row->expires <= now()->toDateTimeString() || $row->attempts >= 5) {
                return false;
            }
            if ($kind !== 'email' && $row->destination !== $user->email) {
                return false;
            }
            if (! Hash::check((string) $r->code, $row->digest)) {
                $query->increment('attempts');

                return false;
            }
            $previousEmail = $user->email;
            if ($kind !== 'email') {
                $user->password = $r->password;
                $user->password_setup_required = false;
                $user->auth_version++;
            } else {
                $user->email = $row->destination;
                DB::table('challenges')->where('user_id', $user->id)->whereIn('kind', ['password', 'setup'])->delete();
                $this->record($r->user(), 'email.confirm', (string) $user->id);
            }
            $user->save();
            $query->delete();
            if ($kind === 'email') {
                $this->notify($previousEmail, '通知先メールアドレス変更のお知らせ', "ログインID　{$user->login_id}\nパスワード再設定に使う通知先メールアドレスを変更しました。心当たりがない場合は、会社管理者にご連絡ください。");
            }

            return true;
        }, attempts: 3);
        abort_unless($ok, 422, 'コードを確認するか、再発行してください。');

        return ['ok' => true];
    }

    public function password(Request $r)
    {
        $r->validate(['current' => 'required|string', 'password' => 'required|string|min:8|max:128']);
        $user = $r->user();
        abort_unless(Hash::check($r->current, $user->password), 422, '現在のパスワードを確認してください。');
        DB::transaction(function () use ($r, $user) {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            abort_unless(Hash::check($r->current, $locked->password), 422, '現在のパスワードを確認してください。');
            $locked->password = $r->password;
            $locked->auth_version++;
            $locked->save();
            DB::table('challenges')->where(['user_id' => $locked->id, 'kind' => 'password'])->delete();
            $r->session()->put('version', $locked->auth_version);
        });

        return ['ok' => true];
    }

    public function mfa(Request $r, User $account): array
    {
        $this->allowed($r->user(), $account);
        $r->validate(['password' => 'required|string|max:255', 'code' => 'sometimes|required|digits:6']);

        return DB::transaction(function () use ($r, $account) {
            $users = User::whereKey([$r->user()->id, $account->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($r->user()->id);
            $account = $users->get($account->id);
            abort_unless($actor && $account && $actor->active && $actor->auth_version === $r->session()->get('version'), 401, 'ログインし直してください。');
            $this->allowed($actor, $account);
            abort_unless(Hash::check($r->input('password'), $actor->password), 403, '現在のパスワードを確認してください。');

            if ($r->input('action') === 'disable') {
                abort_unless($actor->admin, 403);
                abort_unless(! $actor->is($account) && $r->boolean('verified'), 422, '本人確認が必要です。');
                abort_unless($account->mfa_secret, 422, '二段階認証は有効になっていません。');
                $account->mfa_secret = null;
                $account->mfa_counter = 0;
                $account->auth_version++;
                $account->save();
                $this->record($actor, 'mfa.reset', (string) $account->id);
                $this->notify($account->email, '二段階認証の解除', '会社管理者が本人確認のうえ二段階認証を解除しました。');

                return ['ok' => true];
            }

            abort_unless($actor->is($account) && ! $account->mfa_secret, 403);
            $mfa = new Google2FA;
            if (! $r->has('code')) {
                $secret = $mfa->generateSecretKey();
                $r->session()->put('setup_secret', [
                    'user' => $actor->id, 'version' => $actor->auth_version, 'key' => Crypt::encryptString($secret),
                ]);

                return ['secret' => $secret];
            }
            $pending = $r->session()->get('setup_secret');
            abort_unless(is_array($pending) && $pending['user'] === $actor->id && $pending['version'] === $actor->auth_version, 409, '認証用キーをもう一度発行してください。');
            $secret = Crypt::decryptString($pending['key']);
            $step = $mfa->verifyKeyNewer($secret, (string) $r->code, 0, 1);
            abort_unless($step, 422, '認証アプリの6桁のコードを確認してください。');
            $account->mfa_secret = $secret;
            $account->mfa_counter = $step;
            $account->auth_version++;
            $account->save();
            $r->session()->forget('setup_secret');
            $r->session()->put('version', $account->auth_version);

            return ['ok' => true];
        });
    }
}
