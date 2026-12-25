<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_brands_and_categories_are_created_from_the_index_page(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['brands', 'categories'] as $resource) {
            $this->assertFalse(Route::has("admin.{$resource}.create"));
            $this->get("/admin/{$resource}")->assertOk()->assertSee(route("admin.{$resource}.store"));
            $this->post("/admin/{$resource}", ['title' => 'Brand New Title'])->assertRedirect(route("admin.{$resource}.index"));
            $this->assertDatabaseHas($resource, ['title' => 'Brand New Title']);
        }
    }
}
