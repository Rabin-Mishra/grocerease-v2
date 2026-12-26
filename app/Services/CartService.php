<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CartService
{
    /**
     * The visitor's existing cart, or null. Never writes to the database, so it
     * is safe on every page view.
     */
    public function findCart(Request $request): ?Cart
    {
        if (auth()->check()) {
            return Cart::where('user_id', auth()->id())->first();
        }

        $sessionCartId = $request->hasSession() ? $request->session()->get('cart_id') : null;

        return $sessionCartId
            ? Cart::where('session_id', $sessionCartId)->whereNull('user_id')->first()
            : null;
    }

    /**
     * Only for adding items: everything else must use findCart().
     */
    public function getOrCreateCart(Request $request): Cart
    {
        if ($cart = $this->findCart($request)) {
            return $cart;
        }

        if (auth()->check()) {
            return Cart::firstOrCreate(['user_id' => auth()->id()]);
        }

        $newSessionId = (string) Str::uuid();
        $cart = Cart::create(['session_id' => $newSessionId]);
        $request->session()->put('cart_id', $newSessionId);

        return $cart;
    }

    public function addItem(Request $request, int $productId, int $quantity = 1): void
    {
        $product = Product::where('id', $productId)
            ->where('status', 'active')
            ->where('stock_quantity', '>', 0)
            ->firstOrFail();

        $cart = $this->getOrCreateCart($request);

        $cartItem = CartItem::where('cart_id', $cart->id)
            ->where('product_id', $productId)
            ->first();

        if ($cartItem) {
            $newQuantity = min($cartItem->quantity + $quantity, $product->stock_quantity);
            $cartItem->update(['quantity' => $newQuantity]);
        } else {
            $newQuantity = min($quantity, $product->stock_quantity);
            CartItem::create([
                'cart_id' => $cart->id,
                'product_id' => $productId,
                'quantity' => $newQuantity,
            ]);
        }
    }

    public function removeItem(Request $request, int $cartItemId): void
    {
        $this->findCart($request)?->items()->where('id', $cartItemId)->delete();
    }

    /**
     * Returns false when the product can no longer be bought. The item is then
     * removed, because a cart must not hold a zero quantity.
     */
    public function updateQuantity(Request $request, int $cartItemId, int $qty): bool
    {
        $cartItem = CartItem::where('id', $cartItemId)
            ->where('cart_id', $this->findCart($request)?->id)
            ->firstOrFail();

        $available = $this->availableStock($cartItem->product);

        if ($available < 1) {
            $cartItem->delete();

            return false;
        }

        $cartItem->update(['quantity' => min(max($qty, 1), $available)]);

        return true;
    }

    private function availableStock(?Product $product): int
    {
        return $product?->status === 'active' ? $product->stock_quantity : 0;
    }

    public function getCartWithItems(Request $request): ?Cart
    {
        return $this->findCart($request)?->load(['items.product.primaryImage']);
    }

    public function getItemCount(Request $request): int
    {
        return (int) ($this->findCart($request)?->items()->sum('quantity') ?? 0);
    }

    public function getSubtotal(Request $request): float
    {
        $subtotal = 0;

        foreach ($this->findCart($request)?->items ?? [] as $item) {
            $subtotal += $item->product->price * $item->quantity;
        }

        return (float) $subtotal;
    }

    public function mergeGuestCartOnLogin(User $user, ?string $guestCartId): void
    {
        if (! $guestCartId) {
            return;
        }

        $guestCart = Cart::where('session_id', $guestCartId)->whereNull('user_id')->first();
        if (! $guestCart) {
            return;
        }

        $userCart = Cart::firstOrCreate(['user_id' => $user->id]);

        foreach ($guestCart->items()->with('product')->get() as $guestItem) {
            $available = $this->availableStock($guestItem->product);

            if ($available < 1) {
                continue;
            }

            $userItem = $userCart->items()->firstOrNew(['product_id' => $guestItem->product_id]);
            $userItem->quantity = min((int) $userItem->quantity + $guestItem->quantity, $available);
            $userItem->save();
        }

        $this->clearCart($guestCart);
        $guestCart->delete();
    }

    public function clearCart(Cart $cart): void
    {
        CartItem::where('cart_id', $cart->id)->delete();
    }
}
