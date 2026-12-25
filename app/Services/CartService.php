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
                'price' => $product->price,
            ]);
        }
    }

    public function removeItem(Request $request, int $cartItemId): void
    {
        $this->findCart($request)?->items()->where('id', $cartItemId)->delete();
    }

    public function updateQuantity(Request $request, int $cartItemId, int $qty): void
    {
        $cartItem = CartItem::where('id', $cartItemId)
            ->where('cart_id', $this->findCart($request)?->id)
            ->firstOrFail();
        
        if ($qty < 1) {
            $qty = 1;
        }

        $maxStock = $cartItem->product->stock_quantity ?? 0;
        $qty = min($qty, $maxStock);

        $cartItem->update(['quantity' => $qty]);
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
            $unitPrice = $item->product->price ?? $item->price;
            $subtotal += $unitPrice * $item->quantity;
        }
        
        return (float) $subtotal;
    }

    public function mergeGuestCartOnLogin(User $user, ?string $guestCartId): void
    {
        if (!$guestCartId) return;

        $guestCart = Cart::where('session_id', $guestCartId)->whereNull('user_id')->first();
        if (!$guestCart) return;

        $userCart = Cart::firstOrCreate(['user_id' => $user->id]);

        foreach ($guestCart->items as $guestItem) {
            $userItem = CartItem::where('cart_id', $userCart->id)
                ->where('product_id', $guestItem->product_id)
                ->first();

            $maxStock = $guestItem->product->stock_quantity ?? 0;

            if ($userItem) {
                $newQuantity = min($userItem->quantity + $guestItem->quantity, $maxStock);
                $userItem->update(['quantity' => $newQuantity]);
            } else {
                CartItem::create([
                    'cart_id' => $userCart->id,
                    'product_id' => $guestItem->product_id,
                    'quantity' => min($guestItem->quantity, $maxStock),
                    'price' => $guestItem->price,
                ]);
            }
        }

        $this->clearCart($guestCart);
        $guestCart->delete();
    }

    public function clearCart(Cart $cart): void
    {
        CartItem::where('cart_id', $cart->id)->delete();
    }
}
