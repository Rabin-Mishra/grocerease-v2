<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminOrderStatusTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = Product::factory()->create(['stock_quantity' => 7]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_valid_cancellation_restocks_items_once(): void
    {
        foreach (['placed', 'confirmed', 'processing', 'dispatched'] as $i => $status) {
            $order = $this->order($status);

            $this->patchStatus($order, 'cancelled')->assertOk();
            $this->patchStatus($order, 'cancelled')->assertUnprocessable();

            $this->assertSame('cancelled', $order->fresh()->order_status);
            $this->assertSame(7 + 3 * ($i + 1), $this->product->fresh()->stock_quantity);
        }
    }

    public function test_final_and_skipped_states_are_rejected(): void
    {
        foreach ([['delivered', 'cancelled'], ['cancelled', 'placed'], ['placed', 'delivered']] as [$from, $to]) {
            $order = $this->order($from);

            $this->patchStatus($order, $to)->assertUnprocessable();
            $this->assertSame($from, $order->fresh()->order_status);
        }

        $this->assertSame(7, $this->product->fresh()->stock_quantity);
    }

    public function test_forward_transition_does_not_touch_stock(): void
    {
        $order = $this->order('placed');

        $this->patchStatus($order, 'confirmed')->assertOk();

        $this->assertSame('confirmed', $order->fresh()->order_status);
        $this->assertSame(7, $this->product->fresh()->stock_quantity);
    }

    private function patchStatus(Order $order, string $status)
    {
        return $this->patchJson(route('admin.orders.updateStatus', $order), ['status' => $status]);
    }

    private function order(string $status): Order
    {
        $order = Order::create([
            'user_id' => User::factory()->create()->id,
            'subtotal' => '300.00',
            'shipping_fee' => 150,
            'total' => '450.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'order_status' => $status,
        ]);
        $order->items()->create([
            'product_id' => $this->product->id,
            'product_title' => $this->product->title,
            'unit_price' => 100,
            'quantity' => 3,
        ]);

        return $order;
    }
}
