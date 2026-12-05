<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_sees_their_business_on_the_owner_dashboard(): void
    {
        $account = BusinessAccount::factory()->create(['name' => 'Blue Harbor Coffee Co.']);

        $this->actingAs($account->owner)->get(route('owner.dashboard'))->assertOk()->assertSee('Blue Harbor Coffee Co.');
    }

    public function test_an_ops_user_can_open_the_ops_area(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Ops]))->get(route('ops.home'))->assertOk();
    }

    #[TestWith([UserRole::Owner, 'ops.home'])]
    #[TestWith([UserRole::Owner, 'ops.demo-clock.show'])]
    #[TestWith([UserRole::Ops, 'owner.dashboard'])]
    public function test_forbids_the_other_roles_pages(UserRole $role, string $page): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route($page))->assertForbidden();
    }

    #[TestWith(['home'])]
    #[TestWith(['owner.dashboard'])]
    #[TestWith(['ops.home'])]
    public function test_sends_a_guest_to_the_login_page(string $page): void
    {
        $this->get(route($page))->assertRedirect(route('login'));
    }
}
