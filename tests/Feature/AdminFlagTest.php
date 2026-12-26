<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFlagTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_registration_cannot_set_is_admin(): void
    {
        $this->post('/register', [
            'name' => 'Mallory',
            'username' => 'mallory',
            'email' => 'mallory@example.com',
            'password' => 'TestOnly-Pass9',
            'password_confirmation' => 'TestOnly-Pass9',
            'is_admin' => 1,
        ])->assertRedirect('/');

        $this->assertFalse(User::where('username', 'mallory')->sole()->isAdmin());
    }

    public function test_is_admin_is_not_mass_assignable_but_the_seeder_sets_it(): void
    {
        $this->assertFalse((new User(['is_admin' => true]))->isAdmin());
        $this->assertTrue(User::where('username', 'admin')->sole()->isAdmin());
        $this->assertFalse(User::where('username', 'testuser')->sole()->isAdmin());
    }
}
