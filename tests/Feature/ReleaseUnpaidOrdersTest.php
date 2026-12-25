<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReleaseUnpaidOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const LOOKUP_URL = 'https://dev.khalti.com/api/v2/epayment/lookup/';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shop.unpaid_order_timeout' => 30,
            'services.khalti.secret_key' => 'test-only-khalti-secret',
            'services.khalti.verify_url' => self::LOOKUP_URL,
        ]);

        Http::preventStrayRequests();
    }

    public function test_expired_unpaid_order_is_cancelled_and_restocked_exactly_once(): void
    {
        [$order, $product] = $this->order(['created_at' => now()->subMinutes(31)]);

        $this->artisan('orders:release-unpaid')->assertSuccessful();
        $this->artisan('orders:release-unpaid')->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->order_status);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_other_orders_are_left_alone(): void
    {
        $old = ['created_at' => now()->subDay()];
        $orders = [
            $this->order(['created_at' => now()->subMinutes(29)]),
            $this->order($old + ['payment_status' => 'paid']),
            $this->order($old + ['payment_method' => 'cod']),
            $this->order($old + ['order_status' => 'confirmed']),
        ];

        $this->artisan('orders:release-unpaid');

        foreach ($orders as [$order, $product]) {
            $this->assertSame($order->order_status, $order->fresh()->order_status);
            $this->assertSame(7, $product->fresh()->stock_quantity);
        }
    }

    public function test_recent_payment_attempt_delays_release_but_not_forever(): void
    {
        [$order] = $this->order(['created_at' => now()->subMinutes(40)]);
        $this->payment($order);

        $this->artisan('orders:release-unpaid');
        $this->assertSame('placed', $order->fresh()->order_status);

        $this->travel(21)->minutes(); // order is 61 minutes old, attempt 21
        $this->artisan('orders:release-unpaid');
        $this->assertSame('cancelled', $order->fresh()->order_status);
    }

    public function test_late_payment_is_recorded_for_refund_and_order_stays_cancelled(): void
    {
        [$order, $product] = $this->order(['created_at' => now()->subHours(2)]);
        $payment = $this->payment($order);
        $this->artisan('orders:release-unpaid');

        Http::fake([self::LOOKUP_URL => Http::response(['status' => 'Completed', 'total_amount' => 65000])]);
        $url = '/payment/khalti/success?pidx='.$payment->transaction_id;

        $this->actingAs($order->user)->get($url)
            ->assertRedirect(route('orders.show', $order))->assertSessionHas('error');
        $this->get($url)->assertRedirect(route('orders.show', $order)); // repeated callback

        $order->refresh();
        $this->assertSame('cancelled', $order->order_status);
        $this->assertSame('refund_due', $order->payment_status);
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_command_is_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->pluck('command')->implode(' ');

        $this->assertStringContainsString('orders:release-unpaid', $commands);
    }

    /** @return array{0: Order, 1: Product} Order of 3 items; 7 left in stock. */
    private function order(array $attributes): array
    {
        $product = Product::factory()->create(['stock_quantity' => 7]);
        $order = (new Order)->forceFill($attributes + [
            'user_id' => User::factory()->create()->id,
            'subtotal' => '650.00',
            'shipping_fee' => 0,
            'total' => '650.00',
            'payment_method' => 'khalti',
            'payment_status' => 'pending',
            'order_status' => 'placed',
        ]);
        $order->save();
        $order->items()->create([
            'product_id' => $product->id,
            'product_title' => $product->title,
            'unit_price' => 100,
            'quantity' => 3,
        ]);

        return [$order, $product];
    }

    private function payment(Order $order): Payment
    {
        return $order->payments()->create([
            'provider' => 'khalti',
            'transaction_id' => 'pidx'.$order->id,
            'amount' => $order->total,
            'status' => 'pending',
        ]);
    }
}
