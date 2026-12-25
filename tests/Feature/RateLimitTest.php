<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_sixth_login_attempt_for_one_account_is_blocked(): void
    {
        $user = User::factory()->create(['password' => 'Correct-Pass9']);

        foreach (range(1, 5) as $i) {
            $this->post('/login', ['identifier' => $user->email, 'password' => 'wrong'])->assertRedirect();
        }

        // Even the correct password is refused, and changing the case does not help.
        $this->post('/login', ['identifier' => strtoupper($user->email), 'password' => 'Correct-Pass9'])->assertTooManyRequests();
        $this->assertGuest();

        $this->post('/login', ['identifier' => 'someone-else', 'password' => 'wrong'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/login', ['identifier' => $user->email, 'password' => 'Correct-Pass9'])->assertRedirect('/');
    }

    public function test_one_address_cannot_try_many_accounts(): void
    {
        // No password: the attempt counts, without waiting for the constant-time login check.
        foreach (range(1, 20) as $i) {
            $this->post('/login', ['identifier' => "user{$i}"])->assertSessionHasErrors('password');
        }

        $this->post('/login', ['identifier' => 'user21', 'password' => 'wrong'])->assertTooManyRequests();
    }

    public function test_registration_is_limited(): void
    {
        foreach (range(1, 5) as $i) {
            $this->post('/register', ['email' => 'new@example.com'])->assertSessionHasErrors();
        }

        $this->post('/register', ['email' => 'new@example.com'])->assertTooManyRequests();
    }

    public function test_checkout_and_payment_initiation_share_a_limit_per_user(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (range(1, 5) as $i) {
            $this->post('/checkout/place-order')->assertRedirect();
            $this->get('/payment/999999/esewa/initiate')->assertNotFound();
        }

        $this->post('/checkout/place-order')->assertTooManyRequests();
        $this->get('/payment/999999/khalti/initiate')->assertTooManyRequests();

        $this->actingAs(User::factory()->create())->post('/checkout/place-order')->assertRedirect();
    }

    public function test_payment_callbacks_are_limited_per_address(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (range(1, 10) as $i) {
            $this->get('/payment/esewa/success')->assertRedirect();
            $this->get('/payment/esewa/failure')->assertRedirect();
            $this->get('/payment/khalti/success')->assertRedirect();
        }

        $this->get('/payment/khalti/success')->assertTooManyRequests();
    }
}
