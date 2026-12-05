<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What the owner sees as one item: a card purchase, an outbound payment or a deposit.
// The status may change. The money history is in ledger_entries.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->string('status', 30);
            $table->bigInteger('amount_cents');
            $table->string('description')->nullable();
            $table->string('provider', 30)->nullable();
            $table->string('provider_reference')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
