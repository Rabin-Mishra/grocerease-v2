<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\DemoMode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const BANNER = 'sandbox payments only, no real orders';

    private const SANDBOX = [
        'services.esewa.payment_url' => 'https://rc-epay.esewa.com.np/api/epay/main/v2/form',
        'services.esewa.product_code' => 'EPAYTEST',
        'services.esewa.secret_key' => '8gBm/:&EnhH.1/q',
        'services.khalti.initiate_url' => 'https://dev.khalti.com/api/v2/epayment/initiate/',
        'services.khalti.verify_url' => 'https://dev.khalti.com/api/v2/epayment/lookup/',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(self::SANDBOX + [
            'demo.enabled' => true,
            'demo.customer' => ['email' => 'demo@example.com', 'password' => 'Demo-Pass-123'],
        ]);
    }

    public function test_banner_is_shown_only_in_demo_mode(): void
    {
        foreach (['/', '/products', '/cart', '/login', '/register'] as $url) {
            $this->get($url)->assertOk()->assertSee(self::BANNER)->assertSee('github.com/Rabin-Mishra/grocerease-v2');
        }

        config(['demo.enabled' => false]);
        $this->get('/')->assertOk()->assertDontSee(self::BANNER);
        $this->get('/login')->assertDontSee('Use demo customer account');
    }

    public function test_every_admin_path_is_404_even_for_an_admin(): void
    {
        $order = Order::create([
            'user_id' => User::factory()->create()->id, 'subtotal' => 1, 'total' => 1,
        ]);
        $requests = [
            ['GET', '/admin'], ['GET', '/admin/dashboard'], ['GET', '/admin/products'], ['POST', '/admin/products'],
            ['GET', '/admin/orders'], ['PATCH', "/admin/orders/{$order->id}/status"], ['DELETE', '/admin/brands/1'],
            ['GET', '/admin/does/not/exist'], ['GET', '/%61dmin/dashboard'],
        ];

        foreach ([null, User::factory()->create(['is_admin' => true])] as $user) {
            if ($user) {
                $this->actingAs($user);
            }
            foreach ($requests as [$method, $url]) {
                $this->call($method, $url)->assertNotFound();
            }
        }
    }

    public function test_demo_seed_creates_the_demo_customer_and_no_admin(): void
    {
        User::query()->delete();
        Product::query()->delete();
        \App\Models\Category::query()->delete();
        \App\Models\Brand::query()->delete();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(['demo@example.com'], User::pluck('email')->all());
        $this->assertSame(0, User::where('is_admin', true)->count());
        $this->assertSame(12, Product::count());

        $this->get('/login')->assertSee('Use demo customer account')
            ->assertSee('data-identifier="demo@example.com"', false);
        $this->post('/login', ['identifier' => 'demo@example.com', 'password' => 'Demo-Pass-123'])->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_demo_seed_needs_the_customer_credentials(): void
    {
        config(['demo.customer.password' => '']);
        Product::query()->delete();
        \App\Models\Category::query()->delete();
        \App\Models\Brand::query()->delete();

        $this->expectExceptionMessage('DEMO_CUSTOMER_PASSWORD');
        $this->seed(DatabaseSeeder::class);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function nonSandboxValues(): array
    {
        return [
            'live eSewa host' => ['services.esewa.payment_url', 'https://epay.esewa.com.np/api/epay/main/v2/form'],
            'look-alike host' => ['services.esewa.payment_url', 'https://rc-epay.esewa.com.np.evil.example/form'],
            'plain http' => ['services.esewa.payment_url', 'http://rc-epay.esewa.com.np/api/epay/main/v2/form'],
            'live eSewa merchant' => ['services.esewa.product_code', 'REALSHOP'],
            'other eSewa key' => ['services.esewa.secret_key', 'some-live-secret'],
            'live Khalti initiate' => ['services.khalti.initiate_url', 'https://khalti.com/api/v2/epayment/initiate/'],
            'live Khalti lookup' => ['services.khalti.verify_url', 'https://a.khalti.com/api/v2/epayment/lookup/'],
            'missing Khalti lookup' => ['services.khalti.verify_url', null],
        ];
    }

    #[DataProvider('nonSandboxValues')]
    public function test_demo_mode_refuses_to_boot_with_non_sandbox_payment_settings(string $key, ?string $value): void
    {
        config([$key => $value]);

        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('Booted with a non-sandbox value.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('demo mode', $e->getMessage());
            $this->assertStringNotContainsString('some-live-secret', $e->getMessage());
        }

        // The same settings are fine for a real shop.
        config(['demo.enabled' => false]);
        (new AppServiceProvider($this->app))->boot();
    }

    public function test_sandbox_settings_are_accepted(): void
    {
        DemoMode::assertSandboxPayments();
        $this->addToAssertionCount(1);
    }

    public function test_esewa_page_explains_the_sandbox_and_waits_for_a_click(): void
    {
        $order = Order::create([
            'user_id' => User::factory()->create()->id, 'subtotal' => 650, 'total' => 650, 'payment_method' => 'esewa',
        ]);
        $this->actingAs($order->user);
        $url = route('payment.esewa.initiate', $order);

        $this->get($url)->assertOk()->assertSee(self::BANNER)
            ->assertSee('Continue to eSewa sandbox')->assertSee('https://developer.esewa.com.np/pages/Test-credentials')
            ->assertDontSee('data-auto-submit')->assertDontSee('MPIN');

        config(['demo.esewa.id' => 'configured-test-id']);
        $this->get($url)->assertSee('configured-test-id');

        config(['demo.enabled' => false]);
        $this->get($url)->assertOk()->assertSee('data-auto-submit')->assertDontSee('configured-test-id');
    }

    public function test_checkout_offers_only_gateways_with_a_key(): void
    {
        $user = User::factory()->create();
        Cart::create(['user_id' => $user->id])->items()->create(['product_id' => Product::first()->id, 'quantity' => 1]);
        $this->actingAs($user);

        config(['services.khalti.secret_key' => null]);
        $this->get('/checkout')->assertOk()->assertSee('value="esewa"', false)->assertDontSee('value="khalti"', false);
        $this->post('/checkout/place-order', ['payment_method' => 'khalti'])->assertSessionHasErrors('payment_method');

        config(['services.khalti.secret_key' => 'sandbox-key']);
        $this->get('/checkout')->assertSee('value="khalti"', false)->assertSee('9800000000');
    }
}
