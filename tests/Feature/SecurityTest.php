<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Security regression tests for the controls described in README.md ("Security").
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * RefreshDatabase migrates (and seeds) only once per test run, in whichever
     * class runs first. The other feature tests rely on seeded catalog data, so
     * this class must seed too. All users/products used here come from factories.
     */
    protected $seed = true;

    /** Test-only key; never a real merchant secret. */
    private const ESEWA_TEST_SECRET = 'test-only-esewa-secret';

    private const KHALTI_LOOKUP_URL = 'https://a.khalti.com/api/v2/epayment/lookup/';

    private const ESEWA_STATUS_URL = 'https://rc-epay.esewa.com.np/api/epay/transaction/status/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.esewa.product_code' => 'EPAYTEST',
            'services.esewa.secret_key' => self::ESEWA_TEST_SECRET,
            'services.esewa.payment_url' => 'https://rc-epay.esewa.com.np/api/epay/main/v2/form',
            'services.khalti.secret_key' => 'test-only-khalti-secret',
            'services.khalti.verify_url' => self::KHALTI_LOOKUP_URL,
        ]);

        // Any HTTP call that a test has not explicitly faked fails the test.
        Http::preventStrayRequests();
    }

    // ── Admin protection ────────────────────────────────────────────────────

    public function test_guest_visiting_admin_is_redirected_to_login(): void
    {
        // /admin is a redirect to /admin/dashboard, which is behind auth + admin.
        $this->get('/admin')->assertRedirect('/admin/dashboard');
        $this->get('/admin/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_non_admin_gets_403_on_admin_without_credential_leak(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $response = $this->actingAs($user)->followingRedirects()->get('/admin');

        $response->assertForbidden();
        $response->assertDontSee('Admin@1234');
        $response->assertDontSee('admin@grocerease.com');
    }

    // ── Cart ownership ──────────────────────────────────────────────────────

    public function test_user_cannot_update_or_remove_another_users_cart_item(): void
    {
        $victim = User::factory()->create();
        $attacker = User::factory()->create();
        $product = Product::factory()->create(['stock_quantity' => 50, 'status' => 'active']);

        $victimCart = Cart::create(['user_id' => $victim->id]);
        $victimItem = CartItem::create([
            'cart_id' => $victimCart->id,
            'product_id' => $product->id,
            'quantity' => 2,
        ]);

        $this->actingAs($attacker);

        // Update: the item is looked up scoped to the attacker's own cart, so it is not found.
        $this->put('/cart/update', [
            'cart_item_id' => $victimItem->id,
            'quantity' => 9,
        ])->assertNotFound();

        // Remove: the delete is scoped to the attacker's own cart, so nothing is deleted.
        $this->delete("/cart/remove/{$victimItem->id}");

        $this->assertDatabaseHas('cart_items', [
            'id' => $victimItem->id,
            'cart_id' => $victimCart->id,
            'quantity' => 2,
        ]);
    }

    // ── eSewa verification ──────────────────────────────────────────────────

    public function test_esewa_callback_with_tampered_signature_does_not_mark_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingEsewaOrder('650.00');
        Http::fake([self::ESEWA_STATUS_URL => Http::response(['status' => 'COMPLETE'], 200)]);

        $data = $this->esewaCallbackData($payment->transaction_id, '650.00');
        $data['signature'] = base64_encode(hash_hmac('sha256', 'tampered', 'wrong-key', true));

        $this->actingAs($user)->get('/payment/esewa/success?data=' . urlencode(base64_encode(json_encode($data))))
            ->assertRedirect(route('orders.index'));

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_esewa_callback_with_mismatched_amount_does_not_mark_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingEsewaOrder('650.00');
        Http::fake([self::ESEWA_STATUS_URL => Http::response(['status' => 'COMPLETE'], 200)]);

        // Validly signed, but for 1 rupee instead of the stored 650.00.
        $data = $this->signEsewa($this->esewaCallbackData($payment->transaction_id, '1.0'));

        $this->actingAs($user)->get('/payment/esewa/success?data=' . urlencode(base64_encode(json_encode($data))))
            ->assertRedirect(route('orders.index'));

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_esewa_status_api_error_does_not_mark_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingEsewaOrder('650.00');
        Http::fake([self::ESEWA_STATUS_URL => Http::response('Server Error', 500)]);

        $data = $this->signEsewa($this->esewaCallbackData($payment->transaction_id, '650.0'));

        $this->actingAs($user)->get('/payment/esewa/success?data=' . urlencode(base64_encode(json_encode($data))))
            ->assertRedirect(route('orders.index'));

        Http::assertSentCount(1);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_valid_esewa_callback_marks_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingEsewaOrder('650.00');
        Http::fake([self::ESEWA_STATUS_URL => Http::response([
            'product_code' => 'EPAYTEST',
            'transaction_uuid' => $payment->transaction_id,
            'total_amount' => 650.0,
            'status' => 'COMPLETE',
        ], 200)]);

        $data = $this->signEsewa($this->esewaCallbackData($payment->transaction_id, '650.0'));

        $this->actingAs($user)->get('/payment/esewa/success?data=' . urlencode(base64_encode(json_encode($data))))
            ->assertRedirect(route('orders.show', ['order' => $order->id, 'paid' => 1]));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/status/')
            && $request['transaction_uuid'] === $payment->transaction_id);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->verified_at);
    }

    public function test_valid_esewa_callback_for_another_users_order_does_not_mark_it_paid(): void
    {
        [, $order, $payment] = $this->pendingEsewaOrder('650.00');
        $otherUser = User::factory()->create();
        Http::fake([self::ESEWA_STATUS_URL => Http::response(['status' => 'COMPLETE'], 200)]);

        // Correct signature, matching amount, status COMPLETE — but sent by a different user.
        $data = $this->signEsewa($this->esewaCallbackData($payment->transaction_id, '650.0'));

        $this->actingAs($otherUser)->get('/payment/esewa/success?data=' . urlencode(base64_encode(json_encode($data))))
            ->assertRedirect(route('orders.index'))
            ->assertSessionHas('error');

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->verified_at);
    }

    // ── Khalti verification ─────────────────────────────────────────────────

    public function test_khalti_completed_lookup_with_correct_amount_marks_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingKhaltiOrder('650.00');
        Http::fake([self::KHALTI_LOOKUP_URL => Http::response([
            'pidx' => $payment->transaction_id,
            'total_amount' => 65000, // paisa
            'status' => 'Completed',
        ], 200)]);

        $this->actingAs($user)->get('/payment/khalti/success?pidx=' . $payment->transaction_id)
            ->assertRedirect(route('orders.show', ['order' => $order->id, 'paid' => 1]));

        Http::assertSent(fn ($request) => $request->url() === self::KHALTI_LOOKUP_URL
            && $request['pidx'] === $payment->transaction_id);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('completed', $payment->fresh()->status);
    }

    public function test_khalti_completed_lookup_with_wrong_amount_does_not_mark_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingKhaltiOrder('650.00');
        Http::fake([self::KHALTI_LOOKUP_URL => Http::response([
            'pidx' => $payment->transaction_id,
            'total_amount' => 100, // Rs 1 instead of Rs 650
            'status' => 'Completed',
        ], 200)]);

        $this->actingAs($user)->get('/payment/khalti/success?pidx=' . $payment->transaction_id)
            ->assertRedirect(route('orders.show', ['order' => $order->id, 'failed' => 1]));

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_khalti_lookup_http_error_does_not_mark_order_paid(): void
    {
        [$user, $order, $payment] = $this->pendingKhaltiOrder('650.00');
        Http::fake([self::KHALTI_LOOKUP_URL => Http::response('Server Error', 500)]);

        $this->actingAs($user)->get('/payment/khalti/success?pidx=' . $payment->transaction_id)
            ->assertRedirect(route('orders.show', ['order' => $order->id, 'failed' => 1]));

        Http::assertSentCount(1);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @return array{0: User, 1: Order, 2: Payment}
     */
    private function pendingEsewaOrder(string $total): array
    {
        return $this->pendingOrder('esewa', $total);
    }

    /**
     * @return array{0: User, 1: Order, 2: Payment}
     */
    private function pendingKhaltiOrder(string $total): array
    {
        return $this->pendingOrder('khalti', $total);
    }

    /**
     * @return array{0: User, 1: Order, 2: Payment}
     */
    private function pendingOrder(string $provider, string $total): array
    {
        $user = User::factory()->create();

        $order = Order::create([
            'user_id' => $user->id,
            'address_id' => null,
            'subtotal' => $total,
            'shipping_fee' => 0,
            'total' => $total,
            'payment_method' => $provider,
            'payment_status' => 'pending',
            'order_status' => 'placed',
        ]);

        $payment = Payment::create([
            'order_id' => $order->id,
            'provider' => $provider,
            // eSewa uses "<order id>-<timestamp>"; Khalti uses an opaque pidx.
            'transaction_id' => $provider === 'khalti' ? 'testPidx' . $order->id : $order->id . '-1700000000',
            'amount' => $total,
            'status' => 'pending',
        ]);

        return [$user, $order, $payment];
    }

    /** Shape of the base64 JSON payload eSewa v2 sends to the success URL. */
    private function esewaCallbackData(string $transactionUuid, string $totalAmount): array
    {
        return [
            'transaction_code' => '000TEST',
            'status' => 'COMPLETE',
            'total_amount' => $totalAmount,
            'transaction_uuid' => $transactionUuid,
            'product_code' => 'EPAYTEST',
            'signed_field_names' => 'transaction_code,status,total_amount,transaction_uuid,product_code,signed_field_names',
        ];
    }

    private function signEsewa(array $data): array
    {
        $parts = [];
        foreach (explode(',', $data['signed_field_names']) as $field) {
            $parts[] = "{$field}={$data[$field]}";
        }

        $data['signature'] = base64_encode(hash_hmac('sha256', implode(',', $parts), self::ESEWA_TEST_SECRET, true));

        return $data;
    }
}
