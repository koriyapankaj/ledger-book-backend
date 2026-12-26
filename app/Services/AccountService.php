<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Support\LedgerTransaction;
use App\Support\Money;

/**
 * Keeps one rule true for every account:
 * balance = opening balance + everything recorded since.
 */
class AccountService
{
    /**
     * A new account's balance is its opening balance.
     */
    public function create(array $data): Account
    {
        $opening = $data['opening_balance'] ?? $data['balance'] ?? 0;

        return Account::create([
            ...$data,
            'balance' => $opening,
            'opening_balance' => $opening,
            'opening_date' => $data['opening_date'] ?? today()->toDateString(),
        ])->refresh();
    }

    /**
     * Correcting the balance moves the opening balance by the same amount, and the other way round.
     */
    public function update(Account $account, array $data): Account
    {
        return LedgerTransaction::run(function () use ($account, $data) {
            $current = Account::lockForUpdate()->findOrFail($account->id);
            $difference = 0;

            if (isset($data['opening_balance'])) {
                $difference = Money::toPaise($data['opening_balance']) - Money::toPaise($current->opening_balance);
            } elseif (isset($data['balance'])) {
                $difference = Money::toPaise($data['balance']) - Money::toPaise($current->balance);
            }

            unset($data['balance'], $data['opening_balance']);

            $current->fill($data);
            $current->balance = Money::fromPaise(Money::toPaise($current->balance) + $difference);
            $current->opening_balance = Money::fromPaise(Money::toPaise($current->opening_balance) + $difference);
            $current->save();

            return $account->refresh();
        });
    }

    /**
     * Archived accounts are hidden for new entries but keep their history.
     */
    public function archive(Account $account): Account
    {
        return LedgerTransaction::run(function () use ($account) {
            $current = Account::lockForUpdate()->findOrFail($account->id);

            $this->ensureEmpty($current);
            $current->update(['is_active' => false]);

            return $account->refresh();
        });
    }

    /**
     * An archived account is left out of the totals, so it must not hide money or debt.
     */
    public function ensureEmpty(Account $account): void
    {
        if (Money::toPaise($account->balance) !== 0) {
            throw new LedgerException("{$account->name} still holds ".Money::format($account->balance).'. Move the money out first, then archive it.');
        }
    }

    public function restore(Account $account): Account
    {
        $account->update(['is_active' => true]);

        return $account;
    }

    public function delete(Account $account): void
    {
        if ($account->transactions()->exists() || $account->transfersIn()->exists()) {
            throw new LedgerException('Cannot delete account with existing transactions. Please deactivate instead.');
        }

        $account->delete();
    }
}
