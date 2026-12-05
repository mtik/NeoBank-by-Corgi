<?php

namespace Database\Seeders;

use App\Enums\LedgerKind;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\BusinessAccount;
use App\Models\ExternalRecord;
use Illuminate\Database\Seeder;

/**
 * Made-up differences for the reconciliation demo. Their references start with "demo_seed_".
 * Run after the scenario: php artisan db:seed --class=DiscrepancyDemoSeeder
 */
class DiscrepancyDemoSeeder extends Seeder
{
    public function run(): void
    {
        $account = BusinessAccount::query()->oldest('id')->firstOrFail();

        // Missing here: a deposit the provider has and we never heard about.
        ExternalRecord::query()->firstOrCreate(
            ['provider' => 'increase', 'provider_reference' => 'demo_seed_missing_deposit'],
            ['type' => TransactionType::Deposit->value, 'status' => TransactionStatus::Received->value, 'amount_cents' => 2500, 'occurred_at' => now()],
        );

        // Mismatched: we recorded $42.00, the provider says $45.00.
        ExternalRecord::query()->firstOrCreate(
            ['provider' => 'lithic', 'provider_reference' => 'demo_seed_mismatch'],
            ['type' => TransactionType::CardPurchase->value, 'status' => TransactionStatus::Settled->value, 'amount_cents' => 4500, 'occurred_at' => now()],
        );

        if ($account->transactions()->where('provider_reference', 'demo_seed_mismatch')->exists()) {
            return;
        }

        $purchase = $account->transactions()->create([
            'type' => TransactionType::CardPurchase,
            'status' => TransactionStatus::Settled,
            'amount_cents' => 4200,
            'description' => 'SEEDED DEMO PURCHASE',
            'provider' => 'lithic',
            'provider_reference' => 'demo_seed_mismatch',
        ]);

        foreach ([[LedgerKind::CardHold, 0, 4200], [LedgerKind::CardHoldRelease, 0, -4200], [LedgerKind::CardSettlement, -4200, 0]] as [$kind, $amount, $hold]) {
            $purchase->ledgerEntries()->create([
                'business_account_id' => $account->id,
                'kind' => $kind,
                'amount_cents' => $amount,
                'hold_cents' => $hold,
                'idempotency_key' => "demo_seed:{$kind->value}",
            ]);
        }
    }
}
