<?php

namespace App\Mcp;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Contact;
use App\Models\McpAuditLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillService;
use App\Support\LedgerTransaction;
use App\Support\UserDate;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * What every ledger tool has in common: it works only on the logged-in
 * user's own records, is all or nothing, and is written to the audit log.
 */
abstract class LedgerTool extends Tool
{
    private string $status = 'ok';

    private ?array $before = null;

    private ?array $after = null;

    abstract protected function run(Request $request, User $user): ResponseFactory;

    final public function handle(Request $request): Response|ResponseFactory
    {
        /** @var User $user */
        $user = $request->user();

        try {
            // The change and its audit row are saved together or not at all.
            return LedgerTransaction::run(function () use ($request, $user) {
                [$this->status, $this->before, $this->after] = ['ok', null, null];
                $response = $this->run($request, $user);
                $this->log($request, $user, $this->status, $response->getStructuredContent()['message'] ?? null);

                return $response;
            });
        } catch (ValidationException $e) {
            return $this->refuse($request, $user, collect($e->errors())->flatten()->implode(' '));
        } catch (LedgerException $e) {
            return $this->refuse($request, $user, $e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->refuse($request, $user, 'This item was just changed by someone else. Look it up again.');
        } catch (Throwable $e) {
            report($e);
            $this->log($request, $user, 'failed', class_basename($e));

            return Response::error('Something went wrong on the server. Nothing was saved.');
        }
    }

    // --- Answers

    protected function answer(array $data): ResponseFactory
    {
        return Response::structured($data);
    }

    protected function done(string $message, array $data = [], ?array $before = null, ?array $after = null): ResponseFactory
    {
        [$this->before, $this->after] = [$before, $after];

        return Response::structured(['done' => true, 'message' => $message] + $data);
    }

    protected function confirmed(Request $request): bool
    {
        return $request->get('confirm') === true;
    }

    /**
     * Read the item back and change nothing.
     */
    protected function askFirst(string $question, array $data): ResponseFactory
    {
        $this->status = 'asked';

        return Response::structured([
            'done' => false,
            'message' => "Nothing has changed yet. {$question} Show the user these details and wait for a clear yes. Then call {$this->name()} again with the same values and confirm: true.",
        ] + $data);
    }

    /**
     * Do a change, look at the result and take the change back. So the user is
     * asked about exactly what a yes would do, and hears at once if it is refused.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    protected function tryOut(Closure $change): mixed
    {
        DB::beginTransaction();

        try {
            return $change();
        } finally {
            DB::rollBack();
        }
    }

    // --- Finding the user's own records

    protected function entry(User $user, int $id, bool $inTrash = false): Transaction
    {
        $entry = $user->transactions()->withTrashed()->find($id)
            ?? throw new LedgerException("There is no entry with id {$id} in your ledger. Use find_entries to get the right id.");

        if ($entry->trashed() !== $inTrash) {
            throw new LedgerException($inTrash
                ? "Entry {$id} is not in the trash."
                : "Entry {$id} is already in the trash. Use restore_entry to bring it back.");
        }

        return $entry;
    }

    protected function accountById(User $user, int $id): Account
    {
        return $user->accounts()->find($id)
            ?? throw new LedgerException("There is no account with id {$id} in your ledger. Use list_accounts to get the right id.");
    }

    protected function categoryById(User $user, int $id): Category
    {
        return $user->categories()->with('parent')->find($id)
            ?? throw new LedgerException("There is no category with id {$id} in your ledger. Use list_categories to get the right id.");
    }

    protected function contactById(User $user, int $id): Contact
    {
        return $user->contacts()->find($id)
            ?? throw new LedgerException("There is no contact with id {$id} in your ledger. Use list_contacts to get the right id.");
    }

    protected function budgetById(User $user, int $id, bool $inTrash = false): Budget
    {
        $budget = $user->budgets()->withTrashed()->find($id)
            ?? throw new LedgerException("There is no budget with id {$id} in your ledger. Use list_budgets to get the right id.");

        if ($budget->trashed() !== $inTrash) {
            throw new LedgerException($inTrash
                ? "Budget {$id} is not in the trash."
                : "Budget {$id} is already in the trash. Use restore_budget to bring it back.");
        }

        return $budget;
    }

    protected function billById(User $user, int $id): BillAccount
    {
        return $user->billAccounts()->find($id)
            ?? throw new LedgerException("There is no bill account with id {$id} in your ledger. Use list_bills to get the right id.");
    }

    /**
     * A bill account by its name. New days need one that is not archived.
     */
    protected function billByName(User $user, string $name, bool $orArchived = false): BillAccount
    {
        $found = $user->billAccounts()->get()->filter(fn (BillAccount $bill) => $this->sameName($bill->name, $name));

        return $orArchived && $found->isNotEmpty() ? $found->first() : $this->pickActive($found, 'bill account', $name);
    }

    /**
     * What was taken on one day. Each day has one entry, so the date is enough.
     */
    protected function billEntry(BillAccount $bill, string $date): BillEntry
    {
        $bills = app(BillService::class);

        return $bills->entryOn($bill, $date)
            ?? throw new LedgerException("There is no entry for {$bill->name} on {$bills->day($date)}. Use get_bill to see the days.");
    }

    /**
     * A contact that new entries may use, by name.
     */
    protected function contactByName(User $user, string $name): Contact
    {
        $found = $user->contacts()->get()->filter(fn (Contact $contact) => $this->sameName($contact->name, $name));

        return $this->pickActive($found, 'contact', $name);
    }

    /**
     * An account that new entries may use, by its name.
     */
    protected function accountByName(User $user, string $name): Account
    {
        $found = $user->accounts()->get()->filter(fn (Account $account) => $this->sameName($account->name, $name));

        $account = $this->pickActive($found, 'account', $name);

        if ($account->type === 'liability') {
            throw new LedgerException("{$account->name} is a credit card or loan. Those are not supported here yet; use the app for them.");
        }

        return $account;
    }

    /**
     * A category for new entries, by its name ("Groceries") or full name ("Food > Groceries").
     */
    protected function categoryByName(User $user, string $name, ?string $type = null): Category
    {
        $found = $user->categories()->with('parent')->get()
            ->filter(fn (Category $category) => $this->sameName($category->name, $name) || $this->sameName($category->path(), $name));

        $ofType = $type ? $found->where('type', $type) : $found;

        if ($found->isNotEmpty() && $ofType->isEmpty()) {
            throw new LedgerException("{$name} is not an {$type} category. Use list_categories with type {$type} and pass one of those.");
        }

        return $this->pickActive($ofType, 'category', $name);
    }

    protected function sameName(string $first, string $second): bool
    {
        return Str::lower(Str::squish($first)) === Str::lower(Str::squish($second));
    }

    /**
     * Entries of archived accounts and contacts are history: changing them would put money back there.
     */
    protected function ensureOpen(Transaction $entry): void
    {
        $contact = $entry->contact_id ? Contact::withTrashed()->find($entry->contact_id) : null;

        if ($contact && ($contact->trashed() || ! $contact->is_active)) {
            throw new LedgerException("This entry belongs to {$contact->name}, who is archived. Restore that contact first.");
        }

        foreach ([$entry->account_id, $entry->to_account_id] as $id) {
            $account = $id ? Account::withTrashed()->find($id) : null;

            if ($account && ($account->trashed() || ! $account->is_active)) {
                throw new LedgerException("This entry belongs to {$account->name}, which is archived. Restore that account first.");
            }
        }
    }

    // --- Rules

    protected function today(User $user): string
    {
        return UserDate::today()->toDateString();
    }

    /**
     * @return array<int, string>
     */
    protected function amountRules(): array
    {
        return ['numeric', 'decimal:0,2', 'min:0.01', 'max:'.config('mcp.max_amount')];
    }

    /**
     * @return array<int, string>
     */
    protected function pastDateRules(User $user): array
    {
        return ['date_format:Y-m-d', 'before_or_equal:'.$this->today($user)];
    }

    /**
     * Texts that were passed, ready to save: an empty text removes the old one,
     * and a text that was left out stays as it is.
     *
     * @param  array<string, string>  $fields  argument => column
     * @return array<string, ?string>
     */
    protected function texts(array $data, array $fields): array
    {
        $texts = [];

        foreach ($fields as $argument => $column) {
            if (isset($data[$argument])) {
                $texts[$column] = trim($data[$argument]) === '' ? null : $data[$argument];
            }
        }

        return $texts;
    }

    /**
     * Deletes and archives share one hourly allowance, whatever the app tries.
     */
    protected function countRemoval(User $user): void
    {
        $key = "mcp-removals:{$user->id}";
        $limit = config('mcp.removals_per_hour');

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            throw new LedgerException("Only {$limit} deletes or archives an hour are allowed. Try again in {$minutes} minutes, or use the app.");
        }

        RateLimiter::hit($key, 3600);
    }

    private function pickActive(Collection $found, string $kind, string $name): Account|Category|Contact|BillAccount
    {
        $list = ['account' => 'list_accounts', 'category' => 'list_categories', 'contact' => 'list_contacts', 'bill account' => 'list_bills'][$kind];

        if ($found->isEmpty()) {
            throw new LedgerException("There is no {$kind} named \"{$name}\". Use {$list} and pass an exact name.");
        }

        $active = $found->where('is_active', true)->values();

        if ($active->isEmpty()) {
            throw new LedgerException("The {$kind} \"{$name}\" is archived. Restore it first or choose another.");
        }

        if ($active->count() > 1) {
            throw new LedgerException($kind !== 'category'
                ? "You have more than one {$kind} named \"{$name}\". Rename one with update_{$kind} first."
                : "\"{$name}\" fits more than one category. Pass the full name: ".$active->map->path()->implode(' or ').'.');
        }

        return $active->first();
    }

    private function refuse(Request $request, User $user, string $message): Response
    {
        $this->log($request, $user, 'refused', $message);

        return Response::error($message);
    }

    private function log(Request $request, User $user, string $status, ?string $message): void
    {
        $arguments = $request->all();

        McpAuditLog::create([
            'user_id' => $user->id,
            'client_id' => data_get($user->currentAccessToken(), 'oauth_client_id'),
            'tool' => $this->name(),
            'status' => $status,
            'arguments' => strlen((string) json_encode($arguments)) > 4000 ? ['too_long' => true] : $arguments,
            'before' => $this->before,
            'after' => $this->after,
            'message' => $message,
        ]);
    }
}
