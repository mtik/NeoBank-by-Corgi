<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    // Demo logins for a sandbox with fake money. The password for both is "password".
    public function run(): void
    {
        $owner = User::factory()->create([
            'name' => 'Olivia Owner',
            'email' => 'owner@example.com',
            'role' => UserRole::Owner,
        ]);

        User::factory()->create([
            'name' => 'Omar Ops',
            'email' => 'ops@example.com',
            'role' => UserRole::Ops,
        ]);

        BusinessAccount::create([
            'user_id' => $owner->id,
            'name' => 'Blue Harbor Coffee Co.',
        ]);
    }
}
