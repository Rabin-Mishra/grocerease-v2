<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_merge_adds_quantities_caps_at_stock_and_skips_unavailable_products(): void
    {
        $shared = $this->product(5);
        $new = $this->product(2);
        $soldOut = $this->product(0);
        $inactive = $this->product(9, 'inactive');

        $guest = Cart::create(['session_id' => 'guest-cart']);
        foreach ([$shared, $new, $soldOut, $inactive] as $product) {
            $guest->items()->create(['product_id' => $product->id, 'quantity' => 4]);
        }
        $user = User::factory()->create();
        $userCart = Cart::create(['user_id' => $user->id]);
        $userCart->items()->create(['product_id' => $shared->id, 'quantity' => 3]);

        app(CartService::class)->mergeGuestCartOnLogin($user, 'guest-cart');

        $this->assertEquals(
            [$shared->id => 5, $new->id => 2],
            $userCart->items()->pluck('quantity', 'product_id')->all()
        );
        $this->assertModelMissing($guest);
    }

    public function test_updating_an_unavailable_item_removes_it(): void
    {
        $user = User::factory()->create();
        $cart = Cart::create(['user_id' => $user->id]);

        foreach ([$this->product(0), $this->product(5, 'inactive')] as $product) {
            $item = $cart->items()->create(['product_id' => $product->id, 'quantity' => 1]);

            $this->actingAs($user)->put('/cart/update', ['cart_item_id' => $item->id, 'quantity' => 2])
                ->assertSessionHas('error');
            $this->assertModelMissing($item);
        }
    }

    public function test_quantity_is_capped_at_stock(): void
    {
        $user = User::factory()->create();
        $item = Cart::create(['user_id' => $user->id])->items()
            ->create(['product_id' => $this->product(3)->id, 'quantity' => 1]);

        $this->actingAs($user)->put('/cart/update', ['cart_item_id' => $item->id, 'quantity' => 50]);

        $this->assertSame(3, $item->fresh()->quantity);
    }

    public function test_a_product_deactivated_after_it_was_added_cannot_be_ordered(): void
    {
        $user = User::factory()->create();
        Cart::create(['user_id' => $user->id])->items()
            ->create(['product_id' => $this->product(5, 'inactive')->id, 'quantity' => 1]);

        $this->actingAs($user)->post('/checkout/place-order', [
            'payment_method' => 'cod',
            'address_line1' => 'Street',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
        ])->assertSessionHas('error');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
    }

    private function product(int $stock, string $status = 'active'): Product
    {
        return Product::factory()->create(['stock_quantity' => $stock, 'status' => $status]);
    }
}
