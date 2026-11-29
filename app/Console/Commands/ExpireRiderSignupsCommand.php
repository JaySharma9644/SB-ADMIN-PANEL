<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\DeliveryBoy;
use Illuminate\Console\Command;

/**
 * Removes rider sign-ups nobody approved. Anyone can sign up, and each keeps a login
 * and ID documents, so they do not stay forever. Only ones never approved, and never active.
 */
class ExpireRiderSignupsCommand extends Command
{
    protected $signature = 'riders:expire-signups {--days=90}';
    protected $description = 'Remove rider sign-ups that were never approved';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $count = 0;
        DeliveryBoy::where('status', DeliveryBoy::$statusRegistered)
            ->where('created_at', '<', now()->subDays($days))
            ->chunkById(100, function ($riders) use (&$count) {
                foreach ($riders as $rider) {
                    if ($admin = Admin::find($rider->admin_id)) {
                        $rider->eraseAccount($admin);
                        $count++;
                    }
                }
            });
        $this->info($count . ' rider sign-ups removed');

        return self::SUCCESS;
    }
}
