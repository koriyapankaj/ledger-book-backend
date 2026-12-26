<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GoogleAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The small login page an AI app sends you to when you connect it (OAuth).
 * It only signs existing users in. The Vue app keeps its own login.
 */
class ConnectLoginController extends Controller
{
    public function show(): Response
    {
        return response()
            ->view('connect.login', ['googleClientId' => config('services.google.client_id')])
            ->withHeaders([
                'X-Frame-Options' => 'DENY',
                'Content-Security-Policy' => "frame-ancestors 'none'",
                'Cache-Control' => 'no-store',
            ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attemptWhen($credentials, $this->mayConnect(...))) {
            $this->refuse('These details do not match an active, verified account.');
        }

        return $this->enter($request);
    }

    public function google(Request $request, GoogleAuthService $google): RedirectResponse
    {
        $request->validate(['id_token' => ['required', 'string']]);

        try {
            $user = $google->findUser($google->verifyIdToken((string) $request->string('id_token')));
        } catch (ValidationException $e) {
            $this->refuse($e->getMessage());
        }

        if (! $user || ! $this->mayConnect($user)) {
            $this->refuse('No active Ledger Book account uses this Google login.');
        }

        Auth::guard('web')->login($user);

        return $this->enter($request);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $connecting = url()->previous();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // "Use another account" on the approval page: come back to it after the next login.
        if (Str::startsWith($connecting, route('passport.authorizations.authorize').'?')) {
            redirect()->setIntendedUrl($connecting);
        }

        return redirect()->route('login');
    }

    private function mayConnect(User $user): bool
    {
        return $user->is_active && $user->email_verified_at !== null;
    }

    private function enter(Request $request): RedirectResponse
    {
        $request->session()->regenerate();

        return redirect()->intended(route('login'));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['email' => $message])->redirectTo(route('login'));
    }
}
