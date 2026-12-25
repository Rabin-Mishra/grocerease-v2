<?php

namespace App\Console\Commands;

use App\Models\Cart;
use Illuminate\Console\Command;

class PruneGuestCarts extends Command
{
    protected $signature = 'carts:prune-guests {--days=7 : Delete guest carts unchanged for this many days}';

    protected $description = 'Delete stale guest carts and their items';

    public function handle(): int
    {
        // cart_items rows are removed by the foreign key (cascadeOnDelete).
        $deleted = Cart::whereNull('user_id')
            ->where('updated_at', '<', now()->subDays(max(1, (int) $this->option('days'))))
            ->delete();

        $this->info("Deleted {$deleted} stale guest cart(s).");

        return self::SUCCESS;
    }
}
