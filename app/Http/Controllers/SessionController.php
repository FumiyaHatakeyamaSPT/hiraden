<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class SessionController extends Controller
{
    public function login(Request $r)
    {
        $r->validate(['login_id' => 'required|string|max:80', 'password' => 'required|string|max:255', 'code' => 'nullable|digits:6']);
        abort_if(preg_match('/\A[0-9]{6}\z/', $r->password) === 1, 422, '初めてログインする方は、案内メールのリンクから確認コードを入力してください。旧版の初回パスワードをお持ちの方は「パスワードを再設定」から設定してください。');
        $user = User::where('login_id', strtolower($r->login_id))->first();
        $valid = Hash::check($r->password, $user?->password ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        abort_unless($valid && $user?->active && ! $user->password_setup_required, 422, 'ログインIDまたはパスワードを確認してください。');
        if ($user->mfa_secret) {
            $step = $r->filled('code')
                ? (new Google2FA)->verifyKeyNewer($user->mfa_secret, (string) $r->input('code'), $user->mfa_counter, User::MFA_WINDOW)
                : false;
            if (! $step || ! User::whereKey($user->id)->where('auth_version', $user->auth_version)->where('mfa_counter', '<', $step)->update(['mfa_counter' => $step])) {
                return response()->json([
                    'mfa_required' => true,
                    'message' => '認証アプリの新しい6桁のコードを入力してください。',
                ], 422)->header('Cache-Control', 'no-store');
            }
        }
        $r->session()->forget('setup_secret');
        Auth::login($user);
        $r->session()->regenerate();
        $r->session()->put(['expires' => now()->addHours(48)->timestamp, 'version' => $user->auth_version, 'epoch' => $user->session_epoch]);

        return $this->current($r);
    }

    public function current(Request $r)
    {
        return response()->json([
            'user' => $r->user()->identity(),
            'expires' => $r->session()->get('expires'),
            'csrf' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function logout(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    public function showProvisionForm(): Response
    {
        return response()->view('provision')->header('Cache-Control', 'no-store');
    }

    public function registerCompany(Request $r): Response
    {
        $r->validate(['company' => 'required|string|max:255', ...AccountController::newAccountRules()]);
        $id = DB::transaction(function () use ($r) {
            $company = Company::create(['name' => $r->company]);

            return $this->newAccount($r, $company->id, true)->login_id;
        });

        return response()->view('provision', ['created' => $id])->header('Cache-Control', 'no-store');
    }

    public function newAccount(Request $r, int $company, bool $admin): User
    {
        $user = User::create([
            'company_id' => $company,
            'admin' => $admin,
            'name' => $r->name,
            'email' => $r->email,
            'login_id' => strtolower($r->login_id ?: 'u-'.Str::random(12)),
            'password_setup_required' => true,
            'password' => Str::random(64)]);
        $this->notify($user->email, '保安点検の初回設定のご案内', "ログインID　{$user->login_id}\n\n次のリンクからパスワードの初回設定を行ってください。\n".route('first-login')."\n\n上のログインIDで確認コードを申し込むと、登録したメールアドレスに6桁のコードが届きます。");

        return $user;
    }
}
