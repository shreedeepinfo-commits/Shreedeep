<?php

namespace App\Http\Controllers;

use App\Models\CardSubscription;
use App\Services\Billing\CardBilling;
use App\Services\Billing\RazorpaySubscriptions;
use App\Support\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Add a card, start the trial or the paid plan, cancel. Only for workspaces under the card rules. */
class CardSubscriptionController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private CardBilling $billing) {}

    public function start(Request $request)
    {
        $workspace = $this->current->get();
        abort_unless($workspace->requires_card && ! $workspace->reseller_id, 404);
        $prepaid = $request->input('cycle', 'monthly') !== 'monthly';
        $data = $request->validate([
            'plan' => ['required', Rule::in(array_keys(config('billing.plans')))],
            'cycle' => ['nullable', Rule::in(array_keys(config('billing.cycles')))],
            'billing_state' => [$workspace->billing_state ? 'nullable' : 'required', Rule::in(config('billing.states'))],
            'agree' => [$prepaid ? 'nullable' : 'accepted'],
        ], ['billing_state.required' => 'Choose your state (needed for the GST invoice).', 'agree.accepted' => 'Please accept the monthly auto-debit to continue.']);
        if (! CardBilling::gateway()) {
            return back()->withErrors(['plan' => 'Online payment is not set up yet. Please contact support.']);
        }
        if (! $prepaid && in_array($workspace->cardSubscription()?->status, ['active', 'pending'], true)) {
            return back()->withErrors(['plan' => 'Your card is already set for monthly payment.']);
        }
        if (! empty($data['billing_state'])) {
            $workspace->update(['billing_state' => $data['billing_state']]);
        }
        if ($prepaid) { // 3, 6 or 12 months at once: a normal one-time payment
            $request->merge(['gateway' => CardBilling::gateway()]);

            return app(SubscriptionController::class)->checkout($request);
        }

        try {
            $sub = $this->billing->start($workspace, $request->user(), $data['plan']);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['plan' => 'Could not open the card page. Please try again in a minute.']);
        }

        if ($sub->gateway === 'test') {
            $this->billing->authorized($sub);
            if (! $sub->is_trial) {
                $this->billing->charged($sub, 'test_'.Str::random(12));
            }

            return $this->started($sub);
        }

        return view('subscription.card', ['sub' => $sub, 'workspace' => $workspace]);
    }

    /** Browser callback after the bank approved the card. */
    public function razorpayCallback(Request $request, CardSubscription $cardSubscription)
    {
        $data = $request->validate([
            'razorpay_payment_id' => ['required', 'string'],
            'razorpay_signature' => ['required', 'string'],
        ]);
        if ($cardSubscription->gateway !== 'razorpay' || ! $cardSubscription->gateway_id
            || ! RazorpaySubscriptions::validSignature($cardSubscription->gateway_id, $data['razorpay_payment_id'], $data['razorpay_signature'])) {
            return redirect()->route('subscription.index')->withErrors(['plan' => 'We could not verify your card yet. If the bank approved it, your plan will start automatically in a few minutes.']);
        }
        $this->billing->authorized($cardSubscription);

        return $this->started($cardSubscription);
    }

    public function cancel()
    {
        $sub = $this->current->get()->cardSubscription();
        if (! $sub?->isLive()) {
            return back()->withErrors(['plan' => 'There is no active auto-debit to cancel.']);
        }
        try {
            $wasTrial = $sub->status === 'trial';
            $stopped = $this->billing->cancel($sub);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['plan' => 'We could not cancel right now, so auto-debit is still on. Please try again in a few minutes or contact support.']);
        }

        return back()->with('status', match (true) {
            $wasTrial => 'Trial cancelled. Your card will not be charged for the plan.',
            $stopped => 'Auto-debit cancelled. Your plan works until the end of the month you paid for.',
            default => 'Cancellation saved. '.$sub->monthsLeftInCommitment().' more monthly payments are left in your '.$sub->min_months.'-month minimum, then auto-debit stops by itself.',
        });
    }

    private function started(CardSubscription $sub)
    {
        return redirect()->route('subscription.index')->with('status', $sub->is_trial
            ? 'Card added. Your free trial has started.'
            : 'Card approved. Your '.$sub->planName().' plan is starting.');
    }
}
