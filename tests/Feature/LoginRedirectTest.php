<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->create(['password' => bcrypt('secret123')]);
        $user->assignRole($role);

        return $user;
    }

    public function test_staff_with_saved_pos_page_lands_on_dashboard_not_a_403(): void
    {
        $staff = $this->userWith('staff');

        // A signed-out visit to /pos (e.g. the service worker pre-loading it) saves it as the return page
        $this->get('/pos')->assertRedirect('/login');

        $this->post('/login', ['email' => $staff->email, 'password' => 'secret123'])
            ->assertRedirect('/dashboard');
    }

    public function test_cashier_still_returns_to_the_saved_pos_page(): void
    {
        $cashier = $this->userWith('cashier');

        $this->get('/pos')->assertRedirect('/login');

        $this->post('/login', ['email' => $cashier->email, 'password' => 'secret123'])
            ->assertRedirect('/pos');
    }

    public function test_staff_returns_to_a_saved_page_they_can_open(): void
    {
        $staff = $this->userWith('staff');

        $this->get('/schedule')->assertRedirect('/login');

        $this->post('/login', ['email' => $staff->email, 'password' => 'secret123'])
            ->assertRedirect('/schedule');
    }

    public function test_ajax_visit_while_signed_out_does_not_save_a_return_page(): void
    {
        $staff = $this->userWith('staff');

        $this->get('/pos', ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json, text/html'])->assertUnauthorized();

        $this->post('/login', ['email' => $staff->email, 'password' => 'secret123'])
            ->assertRedirect('/dashboard');
    }
}
