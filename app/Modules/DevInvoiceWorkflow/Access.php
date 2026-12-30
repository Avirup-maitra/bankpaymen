<?php

namespace App\Modules\DevInvoiceWorkflow;

use Closure;
use Illuminate\Http\Request;

final class Access
{
    public const EMAIL = 'avirup.maitra@bridgeroof.co.in';

    public static function allows(Request $request): bool
    {
        if (config('devInvoice.enabled') !== true || ! is_string($list = config('devInvoice.allowed'))) {
            return false;
        }
        $user = $request->user('web');

        return $user && $user->is_active && ! $user->must_change_password
            && ! $user->requiresMfaEnrollment()
            && (! $user->mfa_enabled || $request->session()->get('auth.mfa_verified') === true)
            && (int) $request->session()->get('auth.session_version', max(1, (int) ($user->session_version ?? 1))) === max(1, (int) $user->session_version)
            && (Scope::admin($user) || (config('devInvoice.team') === true && strtolower(trim($user->email)) !== self::EMAIL && Scope::membership($user)))
            && in_array(self::EMAIL, array_map('trim', explode(',', strtolower($list))), true);
    }

    public function handle(Request $request, Closure $next)
    {
        if (! self::allows($request)) {
            return response('Not Found', 404);
        }
        if ($ref = $request->route('ref')) {
            if (! Scope::invoices()->where('ref', $ref)->exists()) {
                return response('Not Found', 404);
            }
        }
        // Never flash challenge secrets into Laravel's shared validation session.
        if ($request->isMethod('post')) {
            foreach (['challenge', 'code'] as $key) {
                $request->attributes->set('dev_inv_'.$key, $request->post($key));
                $request->request->remove($key);
                $request->query->remove($key);
                if ($request->isJson()) {
                    $request->json()->remove($key);
                }
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
