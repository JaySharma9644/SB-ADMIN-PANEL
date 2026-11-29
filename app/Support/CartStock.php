<?php

namespace App\Support;

use App\Helpers\AddonHelper;
use App\Helpers\ProductHelper;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderStatusList;
use Illuminate\Support\Facades\DB;

/**
 * Whether a cart line is holding its stock. A line idle too long gives the stock back
 * so others can buy it, and stays in the cart. It takes the stock again when the customer
 * comes back, if there is still enough.
 */
final class CartStock
{
    /** Take the stock again for every line of this customer that gave it back. */
    public static function rehold(int $userId): void
    {
        foreach (Cart::where('user_id', $userId)->where('stock_held', 0)->get() as $row) {
            self::hold($row);
        }
    }

    public static function hold(Cart $row): bool
    {
        if ($row->stock_held) {
            return true;
        }

        return DB::transaction(function () use ($row) {
            // Locked and read again: the idle release or a second request may have moved it.
            $line = Cart::whereKey($row->id)->lockForUpdate()->first();
            if (!$line) {
                return false;
            }
            if ($line->stock_held) {
                $row->stock_held = true;

                return true;
            }
            $qty = (int) $line->qty;
            if (!ProductHelper::reserveStock($line->product_variant_id, $line->branch_id, $qty)) {
                return false;
            }
            // The addons too, or the line holds nothing.
            if (!AddonHelper::moveCartStock($line->addons, $line->branch_id, $qty, 'reserve')) {
                ProductHelper::releaseStock($line->product_variant_id, $line->branch_id, $qty);

                return false;
            }
            Cart::whereKey($line->id)->update(['stock_held' => 1]);
            $row->stock_held = true;

            return true;
        });
    }

    /** Give back this much of a line's stock. A line not holding any has nothing to give. */
    public static function release(Cart $row, int $qty): void
    {
        if (!$row->stock_held) {
            return;
        }
        ProductHelper::releaseStock($row->product_variant_id, $row->branch_id, $qty);
        AddonHelper::moveCartStock($row->addons, $row->branch_id, $qty, 'release');
    }

    /**
     * Lines untouched for this long give their stock back. A customer with an order waiting
     * for payment is left alone: that order is relying on these lines.
     */
    public static function freeIdle(int $hours): int
    {
        $count = 0;
        Cart::where('stock_held', 1)
            ->where('updated_at', '<', now()->subHours($hours))
            ->whereNotIn('user_id', Order::where('active_status', OrderStatusList::$paymentPending)->whereNotNull('user_id')->select('user_id'))
            ->chunkById(200, function ($rows) use (&$count, $hours) {
                foreach ($rows as $row) {
                    $freed = DB::transaction(function () use ($row, $hours) {
                        // Locked and checked again: the customer may have changed it meanwhile.
                        $line = Cart::whereKey($row->id)->lockForUpdate()->first();
                        if (!$line || !$line->stock_held || $line->updated_at >= now()->subHours($hours)) {
                            return false;
                        }
                        self::release($line, (int) $line->qty);
                        // Keeps its date: reminders and the idle clock read it.
                        Cart::whereKey($line->id)->update(['stock_held' => 0, 'updated_at' => $line->updated_at]);

                        return true;
                    });
                    $count += $freed ? 1 : 0;
                }
            });

        return $count;
    }
}
