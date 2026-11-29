<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Removes email sign-ups never verified. Anyone can register any address, and until
 * now the unverified account kept it for ever. Only accounts never verified and never used.
 */
class ExpireUnverifiedCustomersCommand extends Command
{
    protected $signature = 'customers:expire-unverified {--days=7}';
    protected $description = 'Remove email sign-ups that were never verified';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $count = 0;
        User::where('type', 'email')
            ->where('is_verified', 0)
            ->where('created_at', '<', now()->subDays($days))
            ->whereNotIn('id', Order::whereNotNull('user_id')->select('user_id'))
            ->chunkById(200, function ($users) use (&$count) {
                foreach ($users as $user) {
                    \App\Support\TokenRevoker::deletedCustomer((int) $user->id);
                    $user->delete();
                    $count++;
                }
            });
        $this->info($count . ' unverified sign-ups removed');

        return self::SUCCESS;
    }
}
