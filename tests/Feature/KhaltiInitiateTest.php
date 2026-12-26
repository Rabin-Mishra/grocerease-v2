<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KhaltiInitiateTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const INITIATE_URL = 'https://dev.khalti.com/api/v2/epayment/initiate/';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.khalti.secret_key' => 'test-only-khalti-secret',
            'services.khalti.initiate_url' => self::INITIATE_URL,
        ]);

        Http::preventStrayRequests();
    }

    public function test_customer_is_redirected_to_the_payment_url_returned_by_khalti(): void
    {
        $paymentUrl = 'https://pay.khalti.com/?pidx=pidx123';
        Http::fake([self::INITIATE_URL => Http::response(['pidx' => 'pidx123', 'payment_url' => $paymentUrl])]);
        $order = $this->khaltiOrder('650.00');

        $this->actingAs($order->user)->get(route('payment.khalti.initiate', $order))
            ->assertRedirect($paymentUrl);

        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'transaction_id' => 'pidx123', 'status' => 'pending']);
    }

    public function test_payment_url_outside_khalti_is_rejected(): void
    {
        $order = $this->khaltiOrder('650.00');

        foreach (['https://evil.example/?pidx=x', 'http://pay.khalti.com/?pidx=x', 'https://notkhalti.com/', null] as $url) {
            Http::swap(new Factory);
            Http::fake([self::INITIATE_URL => Http::response(['pidx' => 'x', 'payment_url' => $url])]);

            $this->actingAs($order->user)->get(route('payment.khalti.initiate', $order))
                ->assertRedirect(route('orders.show', $order))
                ->assertSessionHas('error');
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_amount_is_sent_as_integer_paisa(): void
    {
        Http::fake([self::INITIATE_URL => Http::response(['pidx' => 'p', 'payment_url' => 'https://test-pay.khalti.com/?pidx=p'])]);
        // 1149.99 * 100 is 114998.99999999999 as a float.
        $order = $this->khaltiOrder('1149.99');

        $this->actingAs($order->user)->get(route('payment.khalti.initiate', $order));

        Http::assertSent(fn (Request $request) => $request['amount'] === 114999);
    }

    private function khaltiOrder(string $total): Order
    {
        return Order::create([
            'user_id' => User::factory()->create()->id,
            'subtotal' => $total,
            'shipping_fee' => 0,
            'total' => $total,
            'payment_method' => 'khalti',
            'payment_status' => 'pending',
            'order_status' => 'placed',
        ]);
    }
}
