<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ActiveSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->active) {
            Auth::logout();
            $request->session()->invalidate();

            return response()->json(['message' => 'このアカウントは利用停止中です。', 'disabled' => true], 403);
        }
        abort_unless($user && ! $user->password_setup_required && $request->session()->get('expires', 0) > time()
            && $request->session()->get('version') === $user->auth_version
            && $request->session()->get('epoch') === $user->session_epoch, 401, 'ログインし直してください。');
        if (! $request->isMethodSafe() || $request->hasHeader('X-Inspection-Account') && $request->header('X-Inspection-Account') !== '') {
            abort_unless($request->header('X-Inspection-Account') === "{$user->company_id}/{$user->id}", 409, '利用中のアカウントが変わりました。画面を開き直してください。');
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
