<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Password;

class AuthController extends Controller
{
    // Consumer registration
    public function register(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
            'role'     => 'consumer',
        ]);

        return redirect()
            ->route('login')
            ->with('success', 'Registration successful. Please login.');
    }

    // Consumer login
    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        // Rate-limit key (IP + email)
        $key = 'login:' . $request->ip() . '|' . $request->email;

        // Allow 3 attempts per 5 minutes
        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'email' => "Too many login attempts. Try again in {$seconds} seconds."
            ]);
        }

        if (Auth::guard('web')->attempt(
            $request->only('email', 'password'),
            $request->boolean('remember')
        )) {
            RateLimiter::clear($key);
            $request->session()->regenerate();

            return redirect()->route('home');
        }

        // Record failed attempt (5 minutes)
        RateLimiter::hit($key, 180);

        return back()->withErrors([
            'email' => 'Invalid email or password.'
        ])->onlyInput('email');
    }

    // Admin login
    public function adminLogin(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        // Separate limiter for admin
        $key = 'admin-login:' . $request->ip() . '|' . $request->email;

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'email' => "Too many login attempts. Try again in {$seconds} seconds."
            ]);
        }

        if (Auth::guard('admin')->attempt($request->only('email', 'password'))) {

            $user = Auth::guard('admin')->user();

            if (! $user->isAdmin()) {
                Auth::guard('admin')->logout();
                RateLimiter::hit($key, 180);

                return back()->withErrors([
                    'email' => 'Unauthorized access.'
                ]);
            }

            RateLimiter::clear($key);
            $request->session()->regenerate();

            return redirect()->route('admin.dashboard');
        }

        RateLimiter::hit($key, 180);

        return back()->withErrors([
            'email' => 'Invalid email or password.'
        ]);
    }

    // Show the "enter your email" form
    public function showForgotPasswordForm()
    {
        return view('auth.forgot-password');
    }

    // Send the password reset link to the given email
    public function sendResetLink(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $status = Password::sendResetLink($request->only('email'));

        return $status === Password::RESET_LINK_SENT
            ? back()->with('success', 'A password reset link has been sent to your email.')
            : back()->withErrors(['email' => __($status)]);
    }

    // Show the "enter a new password" form
    public function showResetPasswordForm(Request $request, string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email'),
        ]);
    }

    // Process the new password submission
    public function resetPassword(Request $request)
    {
        $request->validate([
            'token'    => 'required',
            'email'    => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->update(['password' => Hash::make($password)]);
            }
        );

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('login')->with('success', 'Your password has been reset. Please log in.')
            : back()->withErrors(['email' => __($status)]);
    }

    // logout — admin and consumer are separate guards sharing one browser session, so this only
    // logs out the guard the request came from (indicated by the hidden "guard" field on each
    // logout form), rather than invalidating the whole session, which would silently log out
    // the other guard too if both happened to be active in the same session.
    public function logout(Request $request)
    {
        $guard = $request->input('guard') === 'admin' ? 'admin' : 'web';

        Auth::guard($guard)->logout();

        return redirect()->route($guard === 'admin' ? 'admin.login' : 'login');
    }
}