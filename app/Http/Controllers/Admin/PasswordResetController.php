<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminForgotPasswordRequest;
use App\Http\Requests\AdminResetPasswordRequest;
use App\Models\User;
use App\Services\MailConfigurationService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordResetController extends Controller
{
    public function request(): View
    {
        return view('admin.auth.forgot-password');
    }

    public function email(AdminForgotPasswordRequest $request, MailConfigurationService $mailConfiguration): RedirectResponse
    {
        $email = $request->validated('email');
        $admin = User::query()->where('email', $email)->where('is_admin', true)->first();

        if ($admin) {
            $mailConfiguration->run(fn () => Password::sendResetLink(['email' => $email]));
        }

        return back()->with('status', __(Password::RESET_LINK_SENT));
    }

    public function reset(string $token): View
    {
        return view('admin.auth.reset-password', [
            'token' => $token,
            'email' => request('email'),
        ]);
    }

    public function update(AdminResetPasswordRequest $request): RedirectResponse
    {
        $status = Password::reset(
            $request->safe()->only(['email', 'password', 'password_confirmation', 'token']),
            function (User $user, string $password) {
                abort_unless($user->is_admin, 403);

                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('admin.login')->with('status', __($status))
            : back()->withErrors(['email' => __($status)])->onlyInput('email');
    }
}
