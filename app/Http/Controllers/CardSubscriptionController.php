<?php

namespace App\Http\Controllers;

use App\Models\CardSubscription;
use App\Services\Billing\Billing;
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
        abort_unless(CardBilling::enabled() && $workspace->requires_card && ! $workspace->reseller_id, 404);
        $data = $request->validate([
            'plan' => ['required', Rule::in(array_keys(Billing::plans()))],
            'cycle' => ['required', Rule::in(array_keys(config('billing.cycles')))],
            'billing_state' => [config('billing.auto_invoice') && ! $workspace->billing_state ? 'required' : 'nullable', Rule::in(config('billing.states'))],
            'agree' => ['accepted'],
        ], ['billing_state.required' => 'Choose your state (needed for the GST invoice).', 'agree.accepted' => 'Please accept the payment terms to continue.']);
        if (! CardBilling::gateway()) {
            return back()->withErrors(['plan' => 'Online payment is not set up yet. Please contact support.']);
        }
        if (! in_array($data['cycle'], CardBilling::cyclesFor($workspace), true)) {
            return back()->withErrors(['plan' => 'Auto-debit is already set up. You can only move to a longer period.']);
        }
        if (! empty($data['billing_state'])) {
            $workspace->update(['billing_state' => $data['billing_state']]);
        }

        if (! CardBilling::autoDebit($data['plan'], $data['cycle'])) {
            $request->merge(['gateway' => CardBilling::gateway()]);

            return app(SubscriptionController::class)->checkout($request);
        }

        try {
            $sub = $this->billing->start($workspace, $request->user(), $data['plan'], $data['cycle']);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['plan' => 'Could not open the payment page. Please try again in a minute.']);
        }

        if ($sub->gateway === 'test') {
            $this->billing->authorized($sub);
            if ($sub->starts_at->isPast()) {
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
            return redirect()->route('subscription.index')->withErrors(['plan' => 'We could not confirm your approval yet. If your bank or UPI app approved it, your plan will start automatically in a few minutes.']);
        }
        try {
            $this->billing->authorized($cardSubscription);
        } catch (Throwable $e) {
            report($e); // an older auto-debit could not be stopped yet: the webhook tries again
            if (! $cardSubscription->fresh()->authorized_at) {
                throw $e;
            }
        }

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
            $wasTrial => 'Trial cancelled. You will not be charged for the plan.',
            $stopped => 'Auto-debit cancelled. Your plan works until '.$sub->workspace->plan_ends_at?->format('d M Y').'.',
            default => 'Cancellation saved. '.$sub->monthsLeftInCommitment().' more monthly payments are left in your '.$sub->min_months.'-month minimum, then auto-debit stops by itself.',
        });
    }

    /** Larger plans: cancel within the refund window and get the full amount back. */
    public function refund()
    {
        $payment = CardBilling::refundable($this->current->get());
        if (! $payment) {
            return back()->withErrors(['plan' => 'The refund period is over for this plan.']);
        }
        try {
            $this->billing->refund($payment);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['plan' => 'We could not start the refund right now. Your plan is still active. Please try again in a few minutes or contact support.']);
        }

        return back()->with('status', 'Plan cancelled. ₹'.number_format($payment->total, 2).' is being refunded to the same card or account you paid with. Banks usually take 5 to 7 working days.');
    }

    private function started(CardSubscription $sub)
    {
        if ($sub->is_trial) {
            return redirect()->route('whatsapp.index')->with('status', 'Auto-debit is set up. Your free trial has started. Now connect your WhatsApp number.');
        }

        return redirect()->route('subscription.index')->with('status', $sub->starts_at->isFuture()
            ? 'Approved. Your '.$sub->planName().' plan for '.$sub->every().' starts on '.$sub->starts_at->format('d M Y').'.'
            : 'Approved. Your '.$sub->planName().' plan is starting.');
    }
}
