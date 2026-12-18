<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeCompanyProvisioning
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('inspection.public_registration')) {
            $secret = config('inspection.provision_password');
            abort_unless($secret, 404);
            if (! hash_equals(config('inspection.provision_user'), (string) $request->getUser()) || ! hash_equals($secret, (string) $request->getPassword())) {
                return response('保守担当者の認証が必要です。', 401, ['WWW-Authenticate' => 'Basic realm="Inspection setup"', 'Cache-Control' => 'no-store']);
            }
        }

        return $next($request);
    }
}
