<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class ProductService
{
    public function getAllProducts(array $filters = []): LengthAwarePaginator
    {
        $query = Product::where('status', 'active')->with('primaryImage');

        if (! empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (! empty($filters['brand_id'])) {
            $query->where('brand_id', $filters['brand_id']);
        }

        if (! empty($filters['min_price'])) {
            $query->where('price', '>=', $filters['min_price']);
        }

        if (! empty($filters['max_price'])) {
            $query->where('price', '<=', $filters['max_price']);
        }

        if (! empty($filters['search'])) {
            $this->whereMatches($query, $filters['search']);
        }

        return $query->paginate(16)->withQueryString();
    }

    public function getProductBySlug(string $slug): Product
    {
        return Product::where('slug', $slug)
            ->where('status', 'active')
            ->with(['images', 'category', 'brand'])
            ->firstOrFail();
    }

    public function searchProducts(string $search): LengthAwarePaginator
    {
        $query = Product::where('status', 'active')->with('primaryImage');

        return $this->whereMatches($query, $search)->paginate(16)->withQueryString();
    }

    /**
     * Case-insensitive on every database (ILIKE on PostgreSQL, LIKE on SQLite).
     */
    private function whereMatches(Builder $query, string $search): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereLike('title', "%{$search}%")
            ->orWhereLike('keywords', "%{$search}%"));
    }
}
