<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Support\CartStock;
use Illuminate\Console\Command;

class ReleaseIdleCartStockCommand extends Command
{
    protected $signature = 'cart:release-idle-stock';
    protected $description = 'Give stock back from cart lines idle too long; the items stay in the cart';

    public function handle(): int
    {
        // Never saved reads as empty, which must mean the default and not "off".
        $saved = Setting::get_value('cart_stock_hold_hours');
        $hours = ($saved === null || $saved === '') ? 24 : (int) $saved;
        if ($hours <= 0) {
            return self::SUCCESS; // switched off by the store
        }
        $this->info(CartStock::freeIdle($hours) . ' cart lines released');

        return self::SUCCESS;
    }
}
