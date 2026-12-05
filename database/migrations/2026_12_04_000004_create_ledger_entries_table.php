<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Append-only record of money effects. Every balance is a sum over these rows.
// There is no updated_at, because a row is never changed.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 30);
            $table->bigInteger('amount_cents')->default(0); // moves the posted balance
            $table->bigInteger('hold_cents')->default(0); // reserves (+) or releases (-)
            $table->dateTime('available_at')->nullable(); // deposits only
            $table->foreignId('reverses_entry_id')->nullable()->constrained('ledger_entries')->restrictOnDelete();
            $table->string('idempotency_key')->unique(); // the same effect cannot be posted twice
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete(); // null = the system
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
