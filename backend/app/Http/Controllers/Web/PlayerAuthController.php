<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PlayerAuthController extends Controller
{
    public function showLogin(): View
    {
        return view('player.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower($credentials['email']);

        // users table has no remember_token column; keep session-based auth without remember cookies.
        if (! Auth::attempt(['email' => $email, 'password' => $credentials['password']], false)) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Email atau password tidak sesuai.']);
        }

        /** @var User $user */
        $user = Auth::user();
        if ($user->status !== 'ACTIVE') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Akun Anda sedang tidak aktif.']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('player.dashboard'));
    }

    public function showRegister(): View
    {
        return view('player.register');
    }

    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        /** @var User $user */
        $user = DB::transaction(function () use ($validated): User {
            $created = User::query()->create([
                'public_id' => (string) Str::uuid(),
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'password' => $validated['password'],
                'status' => 'ACTIVE',
            ]);

            Wallet::query()->create([
                'user_id' => $created->id,
                'currency' => 'IDR',
                'available_balance' => 0,
                'reserved_balance' => 0,
                'version' => 0,
            ]);

            return $created;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('player.dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
