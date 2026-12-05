<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DemoClock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DemoClockControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_ops_user_sees_the_demo_time(): void
    {
        $this->travelTo('2026-03-09 12:00:00');

        $response = $this->actingAs($this->userWithRole(UserRole::Ops))->get(route('ops.demo-clock.show'));

        $response->assertOk()->assertSee('2026-03-09 12:00 UTC');
    }

    public function test_ops_user_advances_the_clock(): void
    {
        $this->travelTo('2026-03-09 12:00:00');

        $response = $this->actingAs($this->userWithRole(UserRole::Ops))
            ->post(route('ops.demo-clock.advance'), ['days' => 2]);

        $response->assertRedirect(route('ops.demo-clock.show'));
        $this->assertSame('2026-03-11 12:00:00', DemoClock::now()->toDateTimeString());
    }

    public function test_forbids_an_owner_from_advancing_the_clock(): void
    {
        $response = $this->actingAs($this->userWithRole(UserRole::Owner))
            ->post(route('ops.demo-clock.advance'), ['days' => 2]);

        $response->assertForbidden();
        $this->assertDatabaseCount('demo_clock', 0);
    }

    public function test_sends_a_guest_who_tries_to_advance_the_clock_to_login(): void
    {
        $response = $this->post(route('ops.demo-clock.advance'), ['days' => 2]);

        $response->assertRedirect(route('login'));
        $this->assertDatabaseCount('demo_clock', 0);
    }

    #[TestWith([null])]
    #[TestWith([0])]
    #[TestWith([-1])]
    #[TestWith([31])]
    #[TestWith([1.5])]
    public function test_rejects_a_number_of_days_outside_one_to_thirty(mixed $days): void
    {
        $response = $this->actingAs($this->userWithRole(UserRole::Ops))
            ->post(route('ops.demo-clock.advance'), ['days' => $days]);

        $response->assertSessionHasErrors('days');
        $this->assertDatabaseCount('demo_clock', 0);
    }

    private function userWithRole(UserRole $role): User
    {
        return User::factory()->create(['role' => $role]);
    }
}
