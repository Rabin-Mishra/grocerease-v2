<?php

namespace App\Services;

use App\Exceptions\CheckoutException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Cart;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrderService
{
    protected CartService $cartService;

    public function __construct(CartService $cartService)
    {
        $this->cartService = $cartService;
    }

    /**
     * The only shipping rule: used for the order itself and by the cart and checkout pages.
     */
    public static function shippingFee(float $subtotal): int
    {
        return $subtotal >= config('shop.free_shipping_threshold') ? 0 : config('shop.shipping_fee');
    }

    public function placeOrder(User $user, ?Cart $cart, array $checkoutData): Order
    {
        return DB::transaction(function () use ($user, $cart, $checkoutData) {
            $cart?->load('items');

            if (! $cart || $cart->items->isEmpty()) {
                throw new CheckoutException('Your cart is empty.');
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

                if ($product && $product->status !== 'active') {
                    throw new CheckoutException("'{$product->title}' is no longer available.");
                }

                if (!$product || $product->stock_quantity < $item->quantity) {
                    $title = $product->title ?? 'Unknown Product';
                    $stock = $product->stock_quantity ?? 0;
                    throw new CheckoutException("'{$title}' has only {$stock} left.");
                }
                
                $subtotal += $product->price * $item->quantity;
            }

            $shippingFee = self::shippingFee($subtotal);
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

    /**
     * Cancel an order whose online payment never arrived. The conditions are
     * checked again under a row lock, so running this twice, or at the same time
     * as a payment callback, restocks the items at most once.
     */
    public function cancelUnpaidOrder(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);

            if ($locked->order_status !== 'placed' || ! $locked->awaitsOnlinePayment()) {
                return false;
            }

            $this->cancelAndRestock($locked);

            return true;
        });
    }

    /**
     * Move an order to a new status if the transition is allowed, returning its
     * items to stock on cancellation. The row lock prevents a double restock.
     */
    public function updateStatus(Order $order, string $status): bool
    {
        return DB::transaction(function () use ($order, $status) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);

            if (! $locked->canTransitionTo($status)) {
                return false;
            }

            $status === 'cancelled'
                ? $this->cancelAndRestock($locked)
                : $locked->update(['order_status' => $status]);

            return true;
        });
    }

    /**
     * Must run inside a transaction that holds a lock on the order row.
     */
    private function cancelAndRestock(Order $order): void
    {
        $items = $order->items()->get();

        // Same lock order as placeOrder(), to avoid deadlocks.
        $products = Product::whereIn('id', $items->pluck('product_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $products->get($item->product_id)?->increment('stock_quantity', $item->quantity);
        }

        $order->update(['order_status' => 'cancelled']);
    }
}
