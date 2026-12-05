<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What the provider says happened. Reconciliation compares this with our transactions.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_records', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30);
            $table->string('provider_reference');
            $table->string('type', 30);
            $table->string('status', 30);
            $table->bigInteger('amount_cents');
            $table->longText('payload')->nullable();
            $table->dateTime('occurred_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_records');
    }
};
