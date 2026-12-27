<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\BillAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillService;
use App\Services\TransactionService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('settle_bill')]
#[Description('Pay a monthly bill: one real expense for the total of all unpaid days until the end of last month, or until another day. Always the full total. Without confirm it pays nothing and reads back the total. To undo a payment, delete its entry.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class SettleBill extends LedgerTool
{
    public function __construct(private readonly BillService $bills, private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'bill' => ['required', 'string', 'max:255'],
            'account' => ['required', 'string', 'max:255'],
            'up_to' => ['nullable', 'date_format:Y-m-d'],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'amount' => ['nullable', 'numeric'],
            'confirm' => ['nullable', 'boolean'],
            'request_id' => ['required', 'uuid'],
        ]);
        $bill = $this->billByName($user, $data['bill']);
        $account = $this->accountByName($user, $data['account']);

        if ($payment = $this->savedBefore($bill, $data['request_id'])) {
            return $this->paid($bill, $payment, 'This was already saved, so nothing was paid again.');
        }

        $settlement = $this->bills->settlement($bill, $data['up_to'] ?? null);
        $total = Money::format($settlement['amount']);
        $date = $data['date'] ?? $this->today($user);

        if ($settlement['amount'] > config('mcp.max_amount')) {
            throw new LedgerException("{$total} is more than ".Money::format(config('mcp.max_amount')).', the most that can be paid here. Settle it in the app.');
        }

        $pay = fn (string|float|int $amount): Transaction => $this->bills->settle($bill, [
            'account_id' => $account->id,
            'up_to' => $settlement['up_to'],
            'payment_date' => $date,
            'expected_amount' => $amount,
            'request_id' => $data['request_id'],
        ]);

        if (! $this->confirmed($request)) {
            $this->tryOut(fn () => $pay($settlement['amount']));

            return $this->askFirst(
                "{$account->name} would pay {$total} for {$bill->name}: {$this->bills->breakdown($bill, $settlement)}, until {$this->bills->day($settlement['up_to'])}. With the yes also pass amount: ".(float) $settlement['amount'].'.',
                ['pays' => $settlement, 'account' => $account->name, 'date' => $date, 'left_due' => round($this->bills->due($bill)['due'] - $settlement['amount'], 2)],
            );
        }

        if (! isset($data['amount'])) {
            throw new LedgerException("Pass the amount the user said yes to. The total is {$total}.");
        }

        return $this->paid($bill, $pay($data['amount']), "Paid {$total} from {$account->name} for {$bill->name}.");
    }

    /**
     * The payment of an earlier call with this request_id.
     */
    private function savedBefore(BillAccount $bill, string $requestId): ?Transaction
    {
        $entry = $this->transactions->findRequest($requestId);

        if ($entry && ($entry->bill_account_id !== $bill->id || $entry->trashed())) {
            throw new LedgerException('This request_id was already used for another or a deleted entry. Use a new one.');
        }

        return $entry;
    }

    private function paid(BillAccount $bill, Transaction $payment, string $message): ResponseFactory
    {
        $saved = Present::entry($payment);
        $billNow = Present::bill($bill->refresh());
        $balance = (float) $payment->account()->withTrashed()->first()?->balance;

        return $this->done(
            "{$message} {$saved['account']} now has ".Money::format($balance).", and {$bill->name} has ".Money::format($billNow['due']).' due.',
            ['entry' => $saved, 'bill' => $billNow, 'account_balance' => $balance],
            after: $saved,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bill' => $schema->string()->description('Exact name of the bill from list_bills')->required(),
            'account' => $schema->string()->description('Exact name of the account or cash that pays')->required(),
            'up_to' => $schema->string()->description('Last day to pay for, YYYY-MM-DD. If left out: the end of last month, or today if nothing is open there'),
            'date' => $schema->string()->description('Day of the payment, YYYY-MM-DD, today if left out'),
            'amount' => $schema->number()->description('Needed with confirm: the total that was read back'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this payment'),
            'request_id' => $schema->string()->format('uuid')->description('A new UUID for every payment; the same one for the question and the yes, and when retrying')->required(),
        ];
    }
}
