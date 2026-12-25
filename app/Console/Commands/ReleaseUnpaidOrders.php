<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;

class ReleaseUnpaidOrders extends Command
{
    protected $signature = 'orders:release-unpaid';

    protected $description = 'Cancel unpaid eSewa/Khalti orders after the timeout and return their items to stock';

    public function handle(OrderService $orderService): int
    {
        $timeout = max(1, (int) config('shop.unpaid_order_timeout'));
        $cutoff = now()->subMinutes($timeout);
        // A recent payment attempt delays the release, but only up to twice the
        // timeout, so repeated attempts cannot reserve stock forever.
        $hardCutoff = now()->subMinutes($timeout * 2);
        $released = 0;

        Order::whereIn('payment_method', ['esewa', 'khalti'])
            ->where('payment_status', 'pending')
            ->where('order_status', 'placed')
            ->where('created_at', '<=', $cutoff)
            ->where(fn ($query) => $query
                ->where('created_at', '<=', $hardCutoff)
                ->orWhereDoesntHave('payments', fn ($payments) => $payments
                    ->where('status', 'pending')
                    ->where('created_at', '>', $cutoff)))
            ->eachById(function (Order $order) use ($orderService, &$released) {
                $released += $orderService->cancelUnpaidOrder($order) ? 1 : 0;
            });

        $this->info("Released {$released} unpaid order(s).");

        return self::SUCCESS;
    }
}
