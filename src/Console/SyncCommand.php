<?php

namespace CashierIyzico\Console;

use CashierIyzico\Cashier;
use CashierIyzico\Subscription;
use CashierIyzico\SubscriptionStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Schedule this command (e.g. hourly). It:
 *  1. cancels at iyzico the subscriptions canceled with cancel() whose grace period ends soon, and
 *  2. refreshes subscriptions whose period should have renewed, since iyzico only sends
 *     webhooks for successful and failed recurring payments.
 */
#[AsCommand(name: 'cashier:sync')]
class SyncCommand extends Command
{
    protected $signature = 'cashier:sync
                            {--all : Refresh every subscription that has not ended, not only the ones due}';

    protected $description = 'Process deferred iyzico subscription cancellations and refresh subscription statuses';

    public function handle(): int
    {
        $model = Cashier::$subscriptionModel;
        $failures = 0;

        $canceled = 0;

        $model::query()
            ->whereNotNull('ends_at')
            ->whereNotIn('iyzico_status', SubscriptionStatus::TERMINAL)
            ->where('ends_at', '<=', Carbon::now()->addHours((int) config('cashier.cancel_buffer_hours', 24)))
            ->each(function (Subscription $subscription) use (&$canceled, &$failures) {
                try {
                    $subscription->cancelAtIyzico();
                    $canceled++;
                } catch (Throwable $e) {
                    $failures++;
                    $this->components->error("Could not cancel subscription [{$subscription->iyzico_id}]: {$e->getMessage()}");
                    report($e);
                }
            });

        $refreshed = 0;

        $model::query()
            ->whereNotIn('iyzico_status', SubscriptionStatus::TERMINAL)
            ->when(! $this->option('all'), function ($query) {
                $query->where(function ($query) {
                    $query->whereNull('current_period_ends_at')
                        ->orWhere('current_period_ends_at', '<=', Carbon::now())
                        ->orWhere('iyzico_status', SubscriptionStatus::UNPAID);
                });
            })
            ->each(function (Subscription $subscription) use (&$refreshed, &$failures) {
                try {
                    $subscription->syncIyzicoStatus();
                    $refreshed++;
                } catch (Throwable $e) {
                    $failures++;
                    $this->components->error("Could not refresh subscription [{$subscription->iyzico_id}]: {$e->getMessage()}");
                    report($e);
                }
            });

        $this->components->info("Canceled {$canceled} and refreshed {$refreshed} subscription(s).");

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
