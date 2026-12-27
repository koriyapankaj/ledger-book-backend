<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly Bills: things taken daily and paid together later, like milk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete(); // Where the payment is counted
            $table->string('name');
            $table->string('unit', 20); // litre, copy, piece
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'is_active']);
        });

        Schema::create('bill_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_account_id')->constrained()->cascadeOnDelete();
            $table->decimal('rate', 15, 2); // Rupees for one unit
            $table->date('effective_from')->nullable(); // Null = from the start
            $table->timestamps();

            $table->unique(['bill_account_id', 'effective_from']);
        });

        Schema::create('bill_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_account_id')->constrained()->cascadeOnDelete();
            $table->date('entry_date');
            $table->decimal('quantity', 10, 3);
            $table->decimal('rate', 15, 2); // Kept here, so a paid day never changes
            $table->decimal('amount', 15, 2);
            $table->string('note')->nullable();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete(); // The payment; null = still due
            $table->timestamps();
            $table->softDeletes();

            $table->index(['bill_account_id', 'entry_date']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            // Only set on the payment of a bill.
            $table->foreignId('bill_account_id')->nullable()->after('request_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bill_account_id');
        });

        Schema::dropIfExists('bill_entries');
        Schema::dropIfExists('bill_rates');
        Schema::dropIfExists('bill_accounts');
    }
};
