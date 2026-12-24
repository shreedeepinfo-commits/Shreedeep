<?php

namespace App\Console\Commands;

use App\Models\CardSubscription;
use App\Services\Billing\CardBilling;
use App\Services\Billing\Razorpay;
use Illuminate\Console\Command;
use Throwable;

/** Safety net for missed Razorpay webhooks. Runs for all workspaces. */
class SyncCardSubscriptions extends Command
{
    protected $signature = 'subscriptions:sync {--waiting : Only those whose approval has not reached us yet}';

    protected $description = 'Compare auto-debit subscriptions with Razorpay';

    public function handle(CardBilling $billing): int
    {
        if (! Razorpay::enabled()) {
            return self::SUCCESS;
        }
        $query = CardSubscription::withoutGlobalScopes();
        $this->option('waiting')
            ? $query->waitingForApproval()
            : $query->where('gateway', 'razorpay')->whereNotNull('gateway_id')->whereIn('status', [...CardSubscription::LIVE, 'halted']);

        $query->eachById(function (CardSubscription $sub) use ($billing) {
            try {
                $billing->sync($sub);
            } catch (Throwable $e) {
                report($e);
            }
        });

        return self::SUCCESS;
    }
}
