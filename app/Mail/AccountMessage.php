<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

use function Illuminate\Support\defer;

/** A short email about the user's own account, with one optional button. */
class AccountMessage extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $heading,
        public string $text,
        public ?string $name = null,
        public ?string $button = null,
        public ?string $url = null,
    ) {}

    public static function resetLink(User $user, #[\SensitiveParameter] string $token): self
    {
        // Behind a #, so browsers never send the token to a server and it stays out of the logs.
        $link = http_build_query(['token' => $token, 'email' => $user->email]);
        $minutes = config('auth.passwords.users.expire');

        return new self(
            'Set a new password',
            "Use the button below to choose a new password. It works once and for {$minutes} minutes. If you did not ask for this, you can safely ignore this email: your password stays the same.",
            $user->name,
            'Choose a new password',
            self::appUrl("/reset-password#{$link}"),
        );
    }

    public static function passwordChanged(User $user): self
    {
        return new self(
            'Your password was changed',
            'The password of your account was just changed, and other devices and connected AI apps were logged out. If this was not you, set a new password right away.',
            $user->name,
            'This was not me',
            self::appUrl('/forgot-password'),
        );
    }

    public static function emailChanged(User $user): self
    {
        return new self(
            'Your email address was changed',
            "Your account now uses {$user->email} instead of this address. If this was not you, please contact support.",
            $user->name,
        );
    }

    /** Send once the answer is out, so a slow or failing mail server cannot hold up or break the request. */
    public function sendLater(string $email): void
    {
        defer(fn () => Mail::to($email)->send($this));
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading.' - '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.account-message');
    }

    private static function appUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
