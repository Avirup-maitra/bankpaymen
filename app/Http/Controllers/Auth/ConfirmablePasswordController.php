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

        return redirect()->intended(route(AccessRights::landing($user), absolute: false));
    }
}
