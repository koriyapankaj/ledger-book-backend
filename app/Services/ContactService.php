<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\Contact;
use App\Support\LedgerTransaction;
use App\Support\Money;

class ContactService
{
    /**
     * Archived contacts are hidden for new entries but keep their history.
     */
    public function archive(Contact $contact): Contact
    {
        return LedgerTransaction::run(function () use ($contact) {
            $current = Contact::lockForUpdate()->findOrFail($contact->id);
            $this->ensureSettled($current);
            $current->update(['is_active' => false]);

            return $contact->refresh();
        });
    }

    public function ensureSettled(Contact $contact): void
    {
        if (Money::toPaise($contact->balance) !== 0) {
            throw new LedgerException("{$contact->name} is not settled: ".self::standing($contact).'. Settle it first, then archive.');
        }
    }

    public function restore(Contact $contact): Contact
    {
        $contact->update(['is_active' => true]);

        return $contact;
    }

    /**
     * Who owes whom, in words.
     */
    public static function standing(Contact $contact): string
    {
        $paise = Money::toPaise($contact->balance);
        $amount = Money::format(abs((float) $contact->balance));

        return match (true) {
            $paise > 0 => "{$contact->name} owes you {$amount}",
            $paise < 0 => "You owe {$contact->name} {$amount}",
            default => "you and {$contact->name} are settled",
        };
    }
}
