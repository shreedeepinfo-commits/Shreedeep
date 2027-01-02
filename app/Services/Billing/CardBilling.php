<?php

namespace App\Services\Billing;

use App\Models\CardSubscription;
use App\Models\Payment;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Card first, short free trial, then the same card is debited for each billing cycle. */
class CardBilling
{
    public function __construct(private RazorpaySubscriptions $razorpay) {}

    /** New sign-ups must add a card. Off by default, and only when the gateway can take cards. */
    public static function enabled(): bool
    {
        return (bool) config('billing.card_trial.enabled') && self::gateway() !== null;
    }

    public static function gateway(): ?string
    {
        return match (true) {
            Razorpay::enabled() => 'razorpay',
            app()->environment('local', 'testing') && config('billing.test_payments') => 'test',
            default => null,
        };
    }

    /** A new workspace of our own: nothing can be sent until the first plan is paid (or, with the card trial on, a card is added). */
    public static function requireCard(Workspace $workspace): void
    {
        $workspace->forceFill(['requires_card' => true, 'trial_ends_at' => null])->save();
    }

    /** Small amounts can be debited from the card by themselves; larger ones are paid at once. */
    public static function autoDebit(string $plan, string $cycle): bool
    {
        $amount = Billing::price($plan, $cycle);

        return $amount + Billing::gst($amount) <= config('billing.card_trial.auto_debit_max');
    }

    /** One free trial per workspace. The refund window of a larger plan counts as the trial. */
    public static function trialAvailable(Workspace $workspace): bool
    {
        return $workspace->plan_ends_at === null
            && ! CardSubscription::withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereNotNull('authorized_at')->exists();
    }

    /**
     * Billing cycles this customer can choose now. A paying customer can only move to a longer one;
     * it begins when the time already paid for ends.
     *
     * @return list<string>
     */
    public static function cyclesFor(Workspace $workspace): array
    {
        $cycles = collect(Billing::cycles());
        $sub = $workspace->cardSubscription();
        if ($sub?->isLive() && $sub->status !== 'trial') {
            $cycles = $sub->status === 'active' && $workspace->hasActivePlan()
                ? $cycles->filter(fn ($c) => $c['months'] > $sub->months())
                : collect();
        }

        return $cycles->keys()->all();
    }

    public function start(Workspace $workspace, ?User $user, string $plan, string $cycle): CardSubscription
    {
        $trial = self::trialAvailable($workspace);
        $amount = Billing::price($plan, $cycle);
        $tax = Billing::gst($amount);
        $sub = CardSubscription::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id, 'user_id' => $user?->id, 'gateway' => self::gateway(), 'plan' => $plan, 'cycle' => $cycle,
            'amount' => $amount, 'tax' => $tax, 'total' => $amount + $tax, 'is_trial' => $trial,
            'min_months' => $cycle === 'monthly' ? (int) config('billing.card_trial.min_months') : 0,
            'starts_at' => match (true) {
                $trial => now()->addDays((int) config('billing.card_trial.days')),
                $workspace->hasActivePlan() => $workspace->plan_ends_at, // never charge twice for the same days
                default => now(),
            },
        ]);
        if ($sub->gateway === 'razorpay') {
            $this->razorpay->create($sub);
        } else {
            $sub->update(['gateway_id' => 'sub_test_'.$sub->id]);
        }

        return $sub;
    }

    /** The bank approved the card. Safe to call twice (browser return + webhook). */
    public function authorized(CardSubscription $sub): void
    {
        DB::transaction(function () use ($sub) {
            $workspace = Workspace::lockForUpdate()->find($sub->workspace_id);
            $sub->refresh();
            if ($sub->authorized_at || $sub->status === 'cancelled') {
                return;
            }
            $sub->update(['authorized_at' => now(), 'status' => $sub->is_trial ? 'trial' : 'active']);
            if ($sub->is_trial) {
                $workspace->forceFill([
                    'trial_ends_at' => $sub->starts_at,
                    'trial_message_limit' => (int) config('billing.card_trial.messages'),
                ])->save();
            }
        });
        if (! $sub->is_trial && $sub->starts_at->isFuture() && $sub->isLive()) {
            $this->stopOlder($sub); // the new one takes over when the paid time ends
        }
    }

    /** A debit went through: add the paid months and make the GST invoice. Safe to call twice. */
    public function charged(CardSubscription $sub, string $paymentId, ?Carbon $periodEnd = null, ?string $card = null): void
    {
        $this->authorized($sub);

        DB::transaction(function () use ($sub, $paymentId, $periodEnd, $card) {
            Workspace::lockForUpdate()->find($sub->workspace_id);
            if (Payment::withoutGlobalScopes()->where('card_subscription_id', $sub->id)->where('gateway_payment_id', $paymentId)->exists()) {
                return;
            }
            $payment = Payment::withoutGlobalScopes()->create([
                'workspace_id' => $sub->workspace_id, 'user_id' => $sub->user_id, 'gateway' => $sub->gateway, 'plan' => $sub->plan, 'cycle' => $sub->cycle,
                'amount' => $sub->amount, 'tax' => $sub->tax, 'total' => $sub->total, 'order_id' => 'card_'.$paymentId, 'gateway_payment_id' => $paymentId,
                'card_subscription_id' => $sub->id,
            ]);
            Billing::markPaid($payment, $paymentId, periodEnd: $periodEnd);
            $sub->refresh();
            $sub->update(array_filter(['card' => $card]) + ($sub->status === 'cancelled' ? [] : ['status' => 'active']));
        });

        $this->stopOlder($sub);
        if ($sub->cancel_requested_at && $sub->isLive() && $sub->monthsLeftInCommitment() === 0) {
            $this->stop($sub);
        }
    }

    /**
     * Cancel at the customer's request. During the trial, or once the minimum months are paid, it stops now.
     * Otherwise debits go on until the minimum is paid and then stop by themselves.
     *
     * @return bool true when it stopped now
     */
    public function cancel(CardSubscription $sub): bool
    {
        $sub->update(['cancel_requested_at' => $sub->cancel_requested_at ?? now()]);
        if ($sub->status !== 'trial' && $sub->monthsLeftInCommitment() > 0) {
            return false;
        }
        try {
            $this->stop($sub);
        } catch (\Throwable $e) {
            $sub->update(['cancel_requested_at' => null]);
            throw $e;
        }

        return true;
    }

    /** A larger plan was paid at once: the card debit must stop, or the customer pays twice. */
    public function paidAtOnce(Payment $payment): void
    {
        CardSubscription::withoutGlobalScopes()->where('workspace_id', $payment->workspace_id)
            ->whereIn('status', CardSubscription::LIVE)->where('created_at', '<=', $payment->paid_at)
            ->get()->each(fn (CardSubscription $sub) => $this->stop($sub));
    }

    /** The payment that can still be cancelled for a full refund. */
    public static function refundable(Workspace $workspace): ?Payment
    {
        return Payment::withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('status', 'paid')
            ->whereNull('card_subscription_id')->latest('id')->get()->first(fn (Payment $p) => $p->refundableUntil() !== null);
    }

    /** Cancel within the refund window: money back in full, plan ends now, credit note for the GST invoice. */
    public function refund(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $workspace = Workspace::lockForUpdate()->find($payment->workspace_id);
            $payment = Payment::withoutGlobalScopes()->lockForUpdate()->find($payment->id);
            if (! $payment->refundableUntil()) {
                throw new RuntimeException('This payment can no longer be refunded here.');
            }
            if ($payment->gateway === 'razorpay') {
                app(Razorpay::class)->refund($payment);
            }
            $payment->update(['status' => 'refunded', 'meta' => array_merge($payment->meta ?? [], ['refunded_at' => now()->toIso8601String()])]);
            $payment->invoice()->withoutGlobalScopes()->first()?->update([
                'credit_note_number' => Billing::nextCreditNoteNumber(now()), 'refunded_on' => now()->toDateString(),
            ]);
            $workspace->forceFill(['plan_ends_at' => now()])->save();
        });
    }

    /** Only one card subscription may debit. Runs outside transactions and on repeated webhooks, so a failed gateway call is tried again. */
    private function stopOlder(CardSubscription $sub): void
    {
        CardSubscription::withoutGlobalScopes()->where('workspace_id', $sub->workspace_id)->whereKeyNot($sub->id)
            ->whereIn('status', [...CardSubscription::LIVE, 'halted'])->where('id', '<', $sub->id)
            ->get()->each(function (CardSubscription $old) {
                try {
                    $this->stop($old);
                } catch (\Throwable $e) {
                    // A halted one is no longer debited, so it must not block the new one. A live one must be retried.
                    $old->isLive() ? throw $e : report($e);
                }
            });
    }

    private function stop(CardSubscription $sub): void
    {
        if ($sub->gateway === 'razorpay') {
            $this->razorpay->cancel($sub);
        }
        $sub->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    }

    /**
     * Ask the gateway for the current state, so that a missed webhook or a closed browser page
     * never leaves a customer without the plan they approved or paid for.
     */
    public function sync(CardSubscription $sub): void
    {
        $asked = now()->timestamp;
        $remote = $this->razorpay->fetch($sub);
        $status = $remote['status'] ?? null;
        if (in_array($status, ['authenticated', 'active', 'pending', 'halted'], true)) {
            $this->authorized($sub);
        }
        if (($remote['paid_count'] ?? 0) > 0) {
            foreach ($this->razorpay->paidInvoices($sub) as $invoice) {
                if ((int) $invoice['amount_paid'] === (int) round($sub->total * 100)) {
                    $this->charged($sub, $invoice['payment_id'], empty($invoice['billing_end']) ? null : Carbon::createFromTimestamp($invoice['billing_end'], config('app.timezone')));
                }
            }
            $sub->refresh();
        }
        match (true) {
            in_array($status, ['cancelled', 'completed', 'expired'], true) => $this->statusEvent($sub, 'cancelled', $asked),
            in_array($status, ['pending', 'halted'], true) => $this->statusEvent($sub, $status, $asked),
            $status === 'active' && in_array($sub->status, ['pending', 'halted'], true) => $this->statusEvent($sub, 'active', $asked),
            default => null,
        };
    }

    /** The customer is back on the plan page without a card: did the bank or UPI app approve it meanwhile? */
    public function syncWaiting(Workspace $workspace): void
    {
        if (! $workspace->needsFirstCard()) {
            return;
        }
        $sub = CardSubscription::withoutGlobalScopes()->where('workspace_id', $workspace->id)->waitingForApproval()->latest('id')->first();
        if ($sub) {
            try {
                $this->sync($sub);
                $workspace->refresh();
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Status news from the gateway. Late or repeated events must not undo a newer one. */
    public function statusEvent(CardSubscription $sub, string $status, int $eventAt): void
    {
        $fresh = CardSubscription::withoutGlobalScopes()->whereKey($sub->id)
            ->where('last_event_at', '<=', $eventAt)->where('status', '!=', 'cancelled');
        $fresh->update(['last_event_at' => $eventAt, 'status' => $status] + ($status === 'cancelled' ? ['cancelled_at' => now()] : []));
        $sub->refresh();
    }
}
