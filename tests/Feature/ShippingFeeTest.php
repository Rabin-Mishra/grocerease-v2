<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShippingFeeTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function subtotals(): array
    {
        return [
            'just below' => ['1999.99', '150.00', '2,149.99'],
            'exactly 2000' => ['2000.00', '0.00', '2,000.00'],
            'above' => ['2000.01', '0.00', '2,000.01'],
        ];
    }

    #[DataProvider('subtotals')]
    public function test_pages_and_order_charge_the_same_shipping(string $price, string $fee, string $shownTotal): void
    {
        $product = Product::factory()->create(['price' => $price, 'stock_quantity' => 5, 'status' => 'active']);
        $this->actingAs(User::factory()->create());
        $this->post('/cart/add', ['product_id' => $product->id, 'quantity' => 1]);

        foreach (['/cart', '/checkout'] as $url) {
            $this->get($url)->assertOk()->assertSee('fs-4 fw-bold text-success">Rs. '.$shownTotal, false);
        }

        $this->post('/checkout/place-order', [
            'payment_method' => 'cod',
            'address_line1' => 'Street',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
        ]);

        $this->assertSame($fee, Order::latest('id')->first()->shipping_fee);
    }
}
