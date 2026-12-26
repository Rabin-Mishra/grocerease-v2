<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class CheckoutErrorTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_internal_errors_are_logged_but_not_shown(): void
    {
        Exceptions::fake();
        $this->mock(OrderService::class)->shouldReceive('placeOrder')
            ->andThrow(new RuntimeException('SQLSTATE[HY000]: secret internals'));

        $user = User::factory()->create();
        Cart::create(['user_id' => $user->id])->items()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 1,
        ]);

        $this->actingAs($user)->post('/checkout/place-order', [
            'payment_method' => 'cod',
            'address_line1' => 'Rollback Street',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
        ])->assertSessionHas('error', 'We could not place your order. Please try again.');

        Exceptions::assertReported(RuntimeException::class);
        $this->assertDatabaseMissing('addresses', ['address_line1' => 'Rollback Street']);
    }
}
