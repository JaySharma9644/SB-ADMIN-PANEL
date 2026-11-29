<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\OrderStatusList;
use App\Models\Setting;
use App\Services\Payments\PaymentSettlementService;
use Illuminate\Console\Command;

/**
 * Cancels orders still waiting for payment after the store's limit. A payment arriving
 * later goes to the customer's wallet, as for any cancelled order. The cart stays, so the
 * customer can try again.
 */
class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'orders:expire-unpaid';
    protected $description = 'Cancel online orders that were never paid';

    public function handle(PaymentSettlementService $settlement): int
    {
        // Never saved reads as empty, which must mean the default and not "off".
        $saved = Setting::get_value('unpaid_order_expiry_minutes');
        $minutes = ($saved === null || $saved === '') ? 60 : (int) $saved;
        if ($minutes <= 0) {
            return self::SUCCESS; // switched off by the store
        }
        $count = 0;
        Order::where('active_status', OrderStatusList::$paymentPending)
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->chunkById(200, function ($orders) use ($settlement, &$count) {
                foreach ($orders as $order) {
                    // A customer told today that an order from months ago failed would only be
                    // confused, so the first run after an upgrade cancels old ones quietly.
                    $recent = $order->created_at && $order->created_at->gt(now()->subDay());
                    $settlement->orderPaymentFailed($order->id, '', 'txn_payment_expired', (string) $order->payment_method, $recent);
                    $count++;
                }
            });
        $this->info($count . ' unpaid orders cancelled');

        return self::SUCCESS;
    }
}
