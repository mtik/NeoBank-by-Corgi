<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A difference found by reconciliation, its status and the ledger row that fixed it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discrepancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->nullable()->constrained()->restrictOnDelete(); // null = missing here
            $table->foreignId('external_record_id')->nullable()->constrained()->restrictOnDelete(); // null = missing at provider
            $table->string('type', 30);
            $table->string('status', 20)->default('open');
            $table->foreignId('correction_entry_id')->nullable()->constrained('ledger_entries')->restrictOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discrepancies');
    }
};
