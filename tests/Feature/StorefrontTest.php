<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_homepage_shows_and_counts_only_active_products(): void
    {
        $category = Category::factory()->create();
        Product::factory()->create(['title' => 'Visible Mango', 'category_id' => $category->id, 'status' => 'active', 'created_at' => now()->addMinute()]);
        Product::factory()->create(['title' => 'Hidden Durian', 'category_id' => $category->id, 'status' => 'inactive', 'created_at' => now()->addMinute()]);

        $response = $this->get('/')->assertOk()->assertSee('Visible Mango')->assertDontSee('Hidden Durian');

        $this->assertSame(1, $response->viewData('categories')->find($category->id)->products_count);
    }

    public function test_products_without_an_image_use_an_existing_placeholder(): void
    {
        $product = Product::factory()->create(['status' => 'active']);

        $this->get(route('products.show', $product->slug))->assertOk()->assertSee(asset('images/placeholder.jpg'));
        $this->assertFileExists(public_path('images/placeholder.jpg'));
    }

    public function test_search_ignores_case_in_titles_and_keywords(): void
    {
        Product::factory()->create(['title' => 'Golden Papaya', 'keywords' => 'Mewa', 'status' => 'active']);

        foreach (['/search?q=pApAyA', '/search?q=mEWA', '/products?search=PAPAYA'] as $url) {
            $this->get($url)->assertOk()->assertSee('Golden Papaya');
        }

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/admin/products?search=PAPAYA')->assertOk()->assertSee('Golden Papaya');
    }
}
