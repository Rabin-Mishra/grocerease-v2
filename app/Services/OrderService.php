<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Cart;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Exception;

class OrderService
{
    protected CartService $cartService;

    public function __construct(CartService $cartService)
    {
        $this->cartService = $cartService;
    }

    public function placeOrder(User $user, Cart $cart, array $checkoutData): Order
    {
        return DB::transaction(function () use ($user, $cart, $checkoutData) {
            $cart->load('items');

            if ($cart->items->isEmpty()) {
                throw new Exception('Cart is empty');
            }

            // Lock every product row in the cart (SELECT ... FOR UPDATE) for the rest
            // of this transaction, so concurrent checkouts cannot both read the same
            // stock value and oversell. Rows are locked in id order to avoid deadlocks.
            $lockedProducts = Product::whereIn('id', $cart->items->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $subtotal = 0;

            foreach ($cart->items as $item) {
                $product = $lockedProducts->get($item->product_id);

                if (!$product || $product->stock_quantity < $item->quantity) {
                    $title = $product->title ?? 'Unknown Product';
                    $stock = $product->stock_quantity ?? 0;
                    throw new Exception("'{$title}' has only {$stock} left.");
                }
                
                $subtotal += $product->price * $item->quantity;
            }

            $shippingFee = $subtotal < 2000 ? 150 : 0;
            $total = $subtotal + $shippingFee;

            $order = Order::create([
                'user_id' => $user->id,
                'address_id' => $checkoutData['address_id'],
                'subtotal' => $subtotal,
                'shipping_fee' => $shippingFee,
                'total' => $total,
                'payment_method' => $checkoutData['payment_method'],
                'payment_status' => 'pending',
                'order_status' => 'placed',
            ]);

            foreach ($cart->items as $item) {
                $product = $lockedProducts->get($item->product_id);

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_title' => $product->title,
                    'unit_price' => $product->price,
                    'quantity' => $item->quantity,
                ]);

                $product->decrement('stock_quantity', $item->quantity);
            }

            $this->cartService->clearCart($cart);

            return $order;
        });
    }
}
