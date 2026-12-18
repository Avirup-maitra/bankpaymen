<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\AccessRights;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password view.
     */
    public function show(): View
    {
        return view('auth.confirm-password');
    }

    /**
     * Confirm the user's password (supports both email and employee-number-only accounts).
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $password = $request->string('password')->toString();

        if (! $user || ! Hash::check($password, (string) $user->password)) {
            AuditLog::create([
                'user_id' => $user?->id,
                'action' => 'user_password_confirm_failed',
                'entity_type' => 'User',
                'entity_id' => $user?->id,
                'metadata' => [],
                'ip_address' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', time());

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'user_password_confirmed',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => [],
            'ip_address' => $request->ip(),
        ]);

        $next = trim((string) $request->input('next', ''));
        if ($next !== '' && str_starts_with($next, '/') && ! str_starts_with($next, '//') && $this->isGetRoutable($next)) {
            $request->session()->forget('url.intended');

            return redirect($next);
        }

        $intended = (string) $request->session()->pull('url.intended', '');
        if ($intended !== '' && $this->isGetRoutable($intended)) {
            return redirect()->to($intended);
        }

        // Fall back to Users & Access Rights if an admin action POST/PUT/DELETE URL was interrupted.
        if ($intended !== '' && str_contains($intended, '/admin/')) {
            return redirect()->route('admin.users')->with('status', 'Password confirmed. Please retry your admin action.');
        }

        return redirect()->route(AccessRights::landing($user), absolute: false);
    }

    private function isGetRoutable(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return false;
        }
        try {
            app('router')->getRoutes()->match(\Illuminate\Http\Request::create($path, 'GET'));

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
