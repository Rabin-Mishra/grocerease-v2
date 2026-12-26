<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestCartTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_browsing_does_not_create_a_cart(): void
    {
        foreach (['/', '/products', '/cart', '/login', '/up'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->delete('/cart/remove/1');
        $this->put('/cart/update', ['cart_item_id' => 1, 'quantity' => 1])->assertNotFound();

        $this->actingAs(User::factory()->create())->get('/')->assertOk();
        $this->get('/checkout')->assertRedirect(route('cart.index'));

        $this->assertSame(0, Cart::count());
    }

    public function test_checkout_without_a_cart_shows_a_friendly_error(): void
    {
        $this->actingAs(User::factory()->create())->post('/checkout/place-order', [
            'payment_method' => 'cod',
            'address_line1' => 'Street',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
        ])->assertSessionHas('error', 'Your cart is empty.');
    }

    public function test_adding_an_item_creates_one_cart_and_updates_the_count(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'status' => 'active']);

        $this->post('/cart/add', ['product_id' => $product->id, 'quantity' => 2]);
        $this->post('/cart/add', ['product_id' => $product->id, 'quantity' => 1]);

        $this->assertSame(1, Cart::count());
        $this->assertSame(3, $this->get('/')->viewData('cartCount'));
    }

    public function test_prune_deletes_only_stale_guest_carts(): void
    {
        $stale = Cart::create(['session_id' => 'stale']);
        $active = Cart::create(['session_id' => 'active']);
        $member = Cart::create(['user_id' => User::factory()->create()->id]);
        foreach ([$stale, $active] as $cart) {
            $cart->items()->create(['product_id' => Product::factory()->create()->id, 'quantity' => 1]);
        }
        Cart::query()->update(['updated_at' => now()->subDays(8)]);
        $active->items()->sole()->update(['quantity' => 2]); // touches the cart

        $this->artisan('carts:prune-guests')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$active->id, $member->id], Cart::pluck('id')->all());
        $this->assertSame(1, CartItem::count());
    }
}
