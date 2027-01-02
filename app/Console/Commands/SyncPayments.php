<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Billing\Razorpay;
use Illuminate\Console\Command;
use Throwable;

/** The customer paid but closed the browser, and no webhook came: ask Razorpay, so the plan still starts. All workspaces. */
class SyncPayments extends Command
{
    protected $signature = 'payments:sync {--hours=2 : How old an unfinished payment may be}';

    protected $description = 'Check unfinished plan payments with Razorpay';

    public function handle(Razorpay $razorpay): int
    {
        if (! Razorpay::enabled()) {
            return self::SUCCESS;
        }
        Payment::withoutGlobalScopes()->where('gateway', 'razorpay')->whereIn('status', ['created', 'failed'])->whereNotNull('meta->razorpay_order_id')
            ->where('created_at', '>', now()->subHours((int) $this->option('hours')))
            ->eachById(function (Payment $payment) use ($razorpay) {
                try {
                    $razorpay->sync($payment);
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return self::SUCCESS;
    }
}
