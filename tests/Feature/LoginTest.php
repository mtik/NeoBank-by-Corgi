<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_the_login_form_to_a_guest(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Log in');
    }

    #[TestWith([UserRole::Owner, 'owner.dashboard'])]
    #[TestWith([UserRole::Ops, 'ops.home'])]
    public function test_logging_in_leads_to_the_area_of_the_role(UserRole $role, string $area): void
    {
        $user = User::factory()->create(['role' => $role]);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        $this->get(route('home'))->assertRedirect(route($area));
    }

    public function test_rejects_a_wrong_password(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);

        $response->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
        $this->assertGuest();
    }

    public function test_returns_429_after_five_attempts_in_a_minute(): void
    {
        $attempt = ['email' => 'nobody@example.com', 'password' => 'wrong'];
        foreach (range(1, 5) as $ignored) {
            $this->post(route('login'), $attempt);
        }

        $this->post(route('login'), $attempt)->assertTooManyRequests();
    }

    public function test_logging_out_ends_the_session(): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))->post(route('logout'));

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
