<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The business's one virtual card (A5). The full card number is never stored.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_accounts', function (Blueprint $table) {
            $table->string('card_token')->nullable()->unique()->after('name');
            $table->string('card_last_four', 4)->nullable()->after('card_token');
        });
    }

    public function down(): void
    {
        Schema::table('business_accounts', function (Blueprint $table) {
            $table->dropUnique(['card_token']);
            $table->dropColumn(['card_token', 'card_last_four']);
        });
    }
};
