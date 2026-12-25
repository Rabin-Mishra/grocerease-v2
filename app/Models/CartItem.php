<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'cart_id',
        'product_id',
        'quantity',
    ];

    /** Changing an item marks the cart as recently used (see carts:prune-guests). */
    protected $touches = ['cart'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    // ── Relationships ─────────────────────────────

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // ── Accessors ─────────────────────────────────

    protected function lineTotal(): Attribute
    {
        return Attribute::get(fn () => $this->quantity * $this->product->price);
    }
}
