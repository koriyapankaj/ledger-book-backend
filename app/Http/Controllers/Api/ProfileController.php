<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\ChangeEmailRequest;
use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Mail\AccountMessage;
use App\Services\EmailVerificationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class ProfileController extends Controller
{
    public function __construct(private readonly EmailVerificationService $emailVerification) {}

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $request->user()->update($request->validated());

        return $this->saved($request, 'Profile updated');
    }

    /** Change the password. This login stays; all others end, connected AI apps too. */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $login = $user->currentAccessToken();

        $user->changePassword($request->validated('password'), $login instanceof PersonalAccessToken ? $login->id : null);
        AccountMessage::passwordChanged($user)->sendLater($user->email);

        return $this->saved($request, 'Password changed. Other devices and connected AI apps have been logged out.');
    }

    /** Step 1 of a new email: send a code there. Nothing changes until it is entered. */
    public function requestEmail(ChangeEmailRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        $this->emailVerification->resend($email, $request->user()->name, isNewAddress: true);
        Cache::put($this->newEmailKey($request), $email, now()->addMinutes(EmailVerificationService::CODE_TTL_MINUTES));

        return response()->json(['message' => "We sent a code to {$email}.", 'email' => $email]);
    }

    /** Step 2: the code proves that the user can read mail at the new address. */
    public function confirmEmail(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string']])['code'];
        $user = $request->user();
        $oldEmail = $user->email;
        // The address comes from step 1, never from this request.
        $newEmail = Cache::get($this->newEmailKey($request))
            ?? throw ValidationException::withMessages(['code' => 'This code has expired. Please request a new one.']);

        $this->emailVerification->verifyCode($newEmail, $code);
        Cache::forget($this->newEmailKey($request));

        // A reset link sent to the old address must not work any more.
        Password::deleteToken($user);

        try {
            $user->forceFill(['email' => $newEmail, 'email_verified_at' => now()])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This email is already registered']);
        }

        AccountMessage::emailChanged($user)->sendLater($oldEmail);

        return $this->saved($request, 'Email address changed');
    }

    private function newEmailKey(Request $request): string
    {
        return 'new-email:'.$request->user()->id;
    }

    private function saved(Request $request, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'user' => new UserResource($request->user())]);
    }
}
