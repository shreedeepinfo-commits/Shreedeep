<?php

namespace App\Services\Billing;

use App\Models\CardSubscription;
use App\Models\Payment;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Card first, short free trial, then the same card is debited every month. */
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

    /** Put a new workspace under the card rules: nothing can be sent until a card is added. */
    public static function requireCard(Workspace $workspace): void
    {
        $workspace->forceFill(['requires_card' => true, 'trial_ends_at' => null])->save();
    }

    /** One free trial per workspace. */
    public static function trialAvailable(Workspace $workspace): bool
    {
        return $workspace->plan_ends_at === null
            && ! CardSubscription::withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereNotNull('authorized_at')->exists();
    }

    public function start(Workspace $workspace, ?User $user, string $plan): CardSubscription
    {
        $trial = self::trialAvailable($workspace);
        $amount = Billing::price($plan, 'monthly');
        $tax = Billing::gst($amount);
        $sub = CardSubscription::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id, 'user_id' => $user?->id, 'gateway' => self::gateway(), 'plan' => $plan,
            'amount' => $amount, 'tax' => $tax, 'total' => $amount + $tax, 'is_trial' => $trial,
            'min_months' => (int) config('billing.card_trial.min_months'),
            'starts_at' => $trial ? now()->addDays((int) config('billing.card_trial.days')) : now(),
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
    }

    /** A monthly debit went through: add the month and make the GST invoice. Safe to call twice. */
    public function charged(CardSubscription $sub, string $paymentId, ?Carbon $periodEnd = null, ?string $card = null): void
    {
        $this->authorized($sub);

        DB::transaction(function () use ($sub, $paymentId, $periodEnd, $card) {
            Workspace::lockForUpdate()->find($sub->workspace_id);
            if (Payment::withoutGlobalScopes()->where('card_subscription_id', $sub->id)->where('gateway_payment_id', $paymentId)->exists()) {
                return;
            }
            $payment = Payment::withoutGlobalScopes()->create([
                'workspace_id' => $sub->workspace_id, 'user_id' => $sub->user_id, 'gateway' => $sub->gateway, 'plan' => $sub->plan, 'cycle' => 'monthly',
                'amount' => $sub->amount, 'tax' => $sub->tax, 'total' => $sub->total, 'order_id' => 'card_'.$paymentId, 'gateway_payment_id' => $paymentId,
                'card_subscription_id' => $sub->id,
            ]);
            Billing::markPaid($payment, $paymentId, periodEnd: $periodEnd);
            $sub->refresh();
            $sub->update(array_filter(['card' => $card]) + ($sub->status === 'cancelled' ? [] : ['status' => 'active']));
        });

        // Outside the transaction and also on a repeated webhook, so a failed gateway call is tried again.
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

    /** Several months were paid at once: the monthly debit must stop, or the customer pays twice. */
    public function paidInAdvance(Payment $payment): void
    {
        CardSubscription::withoutGlobalScopes()->where('workspace_id', $payment->workspace_id)
            ->whereIn('status', CardSubscription::LIVE)->where('created_at', '<=', $payment->paid_at)
            ->get()->each(fn (CardSubscription $sub) => $this->stop($sub));
    }

    private function stop(CardSubscription $sub): void
    {
        if ($sub->gateway === 'razorpay') {
            $this->razorpay->cancel($sub);
        }
        $sub->update(['status' => 'cancelled', 'cancelled_at' => now()]);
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
