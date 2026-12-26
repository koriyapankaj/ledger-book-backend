<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->decimal('opening_balance', 15, 2)->default(0)->after('balance');
            $table->date('opening_date')->nullable()->after('opening_balance');
        });

        Schema::table('transactions', function (Blueprint $table) {
            // A retried "add" with the same id returns the first entry instead of saving twice.
            $table->string('request_id', 36)->nullable()->after('metadata');
            $table->unique(['user_id', 'request_id']);
        });

        $this->backfillOpeningBalances();
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // MySQL needs another index on user_id before this one can go; the older ones cover it.
            $table->dropUnique(['user_id', 'request_id']);
            $table->dropColumn('request_id');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['opening_balance', 'opening_date']);
        });
    }

    /**
     * Opening balance = current balance minus everything recorded since.
     */
    public function backfillOpeningBalances(): void
    {
        $sum = fn (string $column, int $accountId, array $types): float => (float) DB::table('transactions')
            ->whereNull('deleted_at')
            ->where($column, $accountId)
            ->whereIn('type', $types)
            ->sum('amount');

        foreach (DB::table('accounts')->get(['id', 'balance']) as $account) {
            $in = $sum('account_id', $account->id, ['income', 'borrowed', 'repayment_in'])
                + $sum('to_account_id', $account->id, ['transfer']);
            $out = $sum('account_id', $account->id, ['expense', 'transfer', 'lent', 'repayment_out']);

            DB::table('accounts')->where('id', $account->id)->update([
                'opening_balance' => round((float) $account->balance - $in + $out, 2),
            ]);
        }
    }
};
