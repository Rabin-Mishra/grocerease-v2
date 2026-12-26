<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentInitiationRulesTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const INITIATE_URL = 'https://dev.khalti.com/api/v2/epayment/initiate/';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.esewa.secret_key' => 'test-only-esewa-secret',
            'services.khalti.secret_key' => 'test-only-khalti-secret',
            'services.khalti.initiate_url' => self::INITIATE_URL,
        ]);

        Http::preventStrayRequests();
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function unpayableOrders(): array
    {
        return [
            'paid esewa' => ['esewa', ['payment_method' => 'esewa', 'payment_status' => 'paid']],
            'cancelled esewa' => ['esewa', ['payment_method' => 'esewa', 'order_status' => 'cancelled']],
            'cod via esewa' => ['esewa', ['payment_method' => 'cod']],
            'khalti order via esewa' => ['esewa', ['payment_method' => 'khalti']],
            'paid khalti' => ['khalti', ['payment_method' => 'khalti', 'payment_status' => 'paid']],
            'cod via khalti' => ['khalti', ['payment_method' => 'cod']],
        ];
    }

    #[DataProvider('unpayableOrders')]
    public function test_unpayable_orders_cannot_start_a_payment(string $gateway, array $attributes): void
    {
        $order = $this->order($attributes);

        $this->actingAs($order->user)->get(route("payment.{$gateway}.initiate", $order))
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('error');

        $this->assertSame(0, $order->payments()->count());
    }

    public function test_another_users_order_cannot_be_initiated(): void
    {
        foreach (['esewa', 'khalti'] as $gateway) {
            $order = $this->order(['payment_method' => $gateway]);

            $this->actingAs(User::factory()->create())->get(route("payment.{$gateway}.initiate", $order))
                ->assertForbidden();
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_esewa_pending_attempt_is_reused_only_briefly(): void
    {
        $order = $this->order(['payment_method' => 'esewa']);
        $url = route('payment.esewa.initiate', $order);

        $this->actingAs($order->user)->get($url)->assertOk();
        $first = $order->payments()->sole();
        $this->get($url)->assertOk()->assertSee($first->transaction_id);
        $this->assertSame(1, $order->payments()->count());

        $this->travel(2)->minutes();
        $this->get($url)->assertOk()->assertDontSee($first->transaction_id);
        $this->assertSame(2, $order->payments()->count());
    }

    public function test_khalti_link_is_reused_until_it_expires(): void
    {
        Http::fake([self::INITIATE_URL => Http::sequence()
            ->push(['pidx' => 'p1', 'payment_url' => 'https://test-pay.khalti.com/?pidx=p1', 'expires_at' => now()->addMinutes(30)->toIso8601String()])
            ->push(['pidx' => 'p2', 'payment_url' => 'https://test-pay.khalti.com/?pidx=p2', 'expires_at' => now()->addMinutes(90)->toIso8601String()])]);
        $order = $this->order(['payment_method' => 'khalti']);
        $url = route('payment.khalti.initiate', $order);

        $this->actingAs($order->user)->get($url)->assertRedirect('https://test-pay.khalti.com/?pidx=p1');
        $this->get($url)->assertRedirect('https://test-pay.khalti.com/?pidx=p1');
        Http::assertSentCount(1);
        $this->assertSame(1, $order->payments()->count());

        $this->travel(31)->minutes();
        $this->get($url)->assertRedirect('https://test-pay.khalti.com/?pidx=p2');
        $this->assertSame(2, $order->payments()->count());
    }

    public function test_esewa_failure_closes_only_the_users_own_attempt(): void
    {
        $order = $this->order(['payment_method' => 'esewa']);
        $this->actingAs($order->user)->get(route('payment.esewa.initiate', $order))->assertOk();
        $payment = $order->payments()->sole();

        $this->actingAs(User::factory()->create())->get(route('payment.esewa.failure', ['order' => $order->id]))
            ->assertRedirect(route('orders.index'));
        $this->assertSame('pending', $payment->fresh()->status);

        $this->actingAs($order->user)->get(route('payment.esewa.failure', ['order' => $order->id]))
            ->assertRedirect(route('orders.show', $order));
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_missing_esewa_key_returns_to_the_order_with_an_error(): void
    {
        config(['services.esewa.secret_key' => null]);
        $order = $this->order(['payment_method' => 'esewa']);

        $this->actingAs($order->user)->get(route('payment.esewa.initiate', $order))
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('error');
        $this->assertSame(0, $order->payments()->count());
    }

    public function test_pay_now_button_is_shown_only_for_payable_orders(): void
    {
        $order = $this->order(['payment_method' => 'esewa']);
        $this->actingAs($order->user)->get(route('orders.show', $order))
            ->assertSee('Pay now')->assertSee(route('payment.esewa.initiate', $order));

        foreach ([['payment_status' => 'paid'], ['order_status' => 'cancelled'], ['payment_method' => 'cod']] as $attributes) {
            $other = $this->order($attributes + ['payment_method' => 'esewa']);
            $this->actingAs($other->user)->get(route('orders.show', $other))->assertDontSee('Pay now');
        }
    }

    private function order(array $attributes): Order
    {
        return Order::create($attributes + [
            'user_id' => User::factory()->create()->id,
            'subtotal' => '650.00',
            'shipping_fee' => 0,
            'total' => '650.00',
            'payment_status' => 'pending',
            'order_status' => 'placed',
        ]);
    }
}
