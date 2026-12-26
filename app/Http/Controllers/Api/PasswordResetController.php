<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\AccountMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

class PasswordResetController extends Controller
{
    /**
     * Email a reset link. The answer is always the same, and the work happens after it
     * is sent, so neither the words nor the time taken tell who has an account.
     */
    public function send(Request $request): JsonResponse
    {
        $email = $request->validate(['email' => ['required', 'string', 'email']])['email'];

        defer(fn () => Password::sendResetLink(
            ['email' => $email, 'is_active' => true],
            function (User $user, string $token): void {
                Mail::to($user->email)->send(AccountMessage::resetLink($user, $token));
            },
        ));

        return response()->json(['message' => sprintf(
            'If an account uses this email, we have sent a link to reset the password. It works for %d minutes.',
            config('auth.passwords.users.expire'),
        )]);
    }

    /** Set the new password. Every login ends, so the user logs in again with it. */
    public function reset(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'string', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ], ['password.confirmed' => 'Password confirmation does not match']);

        $status = Password::reset($input + ['is_active' => true], function (User $user, string $password): void {
            // The link reached this inbox, so the email is verified too.
            $user->email_verified_at ??= now();
            $user->changePassword($password);
            AccountMessage::passwordChanged($user)->sendLater($user->email);
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => 'This link does not work any more. Please ask for a new one.',
            ]);
        }

        return response()->json(['message' => 'Password changed. You can now log in with it.']);
    }
}
