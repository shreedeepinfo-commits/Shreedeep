<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\CardSubscription;
use App\Models\Payment;
use App\Services\Billing\Billing;
use App\Services\Billing\CardBilling;
use App\Services\Billing\Cashfree;
use App\Services\Billing\Razorpay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;

/** Server-to-server payment confirmations, so a plan is activated even if the customer closes the browser. */
class PaymentWebhookController extends Controller
{
    public function razorpay(Request $request)
    {
        $body = $request->getContent();
        if (! Razorpay::validWebhookSignature($body, $request->header('X-Razorpay-Signature'))) {
            Log::warning('Razorpay webhook rejected: the webhook secret in Razorpay does not match the one on this server.');

            return response('Invalid signature', 401);
        }

        $event = (string) $request->json('event');
        if (str_starts_with($event, 'subscription.')) {
            return $this->cardSubscription($request, $event);
        }
        $entity = $request->json('payload.payment.entity') ?? [];
        $orderId = $entity['order_id'] ?? $request->json('payload.order.entity.id');
        $payment = $orderId ? Payment::withoutGlobalScopes()->where('gateway', 'razorpay')->where('meta->razorpay_order_id', $orderId)->first() : null;
        if (! $payment) {
            return response('ok');
        }

        if (in_array($event, ['payment.captured', 'order.paid'], true)) {
            $paise = (int) ($entity['amount'] ?? $request->json('payload.order.entity.amount_paid') ?? 0);
            if ($paise !== (int) round($payment->total * 100)) {
                return response('Amount mismatch', 422);
            }
            Billing::markPaid($payment, $entity['id'] ?? null);
        } elseif ($event === 'payment.failed') {
            Billing::markFailed($payment, ['error' => $entity['error_description'] ?? 'Payment failed']);
        }

        return response('ok');
    }

    /** Monthly card debits (Razorpay Subscriptions). */
    private function cardSubscription(Request $request, string $event)
    {
        $entity = $request->json('payload.subscription.entity') ?? [];
        $sub = CardSubscription::withoutGlobalScopes()->where('gateway', 'razorpay')->where('gateway_id', (string) ($entity['id'] ?? ''))->first();
        if (! $sub) {
            return response('ok');
        }
        $billing = app(CardBilling::class);
        $at = (int) $request->json('created_at');

        switch ($event) {
            case 'subscription.authenticated':
                $billing->authorized($sub);
                break;
            case 'subscription.charged':
                $payment = $request->json('payload.payment.entity') ?? [];
                if (empty($payment['id']) || (int) ($payment['amount'] ?? 0) !== (int) round($sub->total * 100)) {
                    return response('Amount mismatch', 422);
                }
                $card = trim(($payment['card']['network'] ?? '').' '.($payment['card']['last4'] ?? ''));
                $billing->charged($sub, $payment['id'], empty($entity['current_end']) ? null : Carbon::createFromTimestamp($entity['current_end'], config('app.timezone')), $card ?: null);
                $sub->refresh();
                if ($sub->isLive()) {
                    $billing->statusEvent($sub, 'active', $at);
                }
                break;
            case 'subscription.pending':
                $billing->statusEvent($sub, 'pending', $at);
                break;
            case 'subscription.halted':
                $billing->statusEvent($sub, 'halted', $at);
                break;
            case 'subscription.cancelled':
            case 'subscription.completed':
                $billing->statusEvent($sub, 'cancelled', $at);
                break;
        }

        return response('ok');
    }

    public function cashfree(Request $request)
    {
        $body = $request->getContent();
        if (! Cashfree::validWebhookSignature($body, $request->header('x-webhook-timestamp'), $request->header('x-webhook-signature'))) {
            return response('Invalid signature', 401);
        }

        $payment = Payment::withoutGlobalScopes()->where('gateway', 'cashfree')
            ->where('order_id', (string) $request->json('data.order.order_id'))->first();
        if (! $payment) {
            return response('ok');
        }

        $status = $request->json('data.payment.payment_status');
        if ($status === 'SUCCESS') {
            if (abs((float) $request->json('data.payment.payment_amount') - (float) $payment->total) > 0.01) {
                return response('Amount mismatch', 422);
            }
            Billing::markPaid($payment, (string) $request->json('data.payment.cf_payment_id'));
        } elseif (in_array($status, ['FAILED', 'USER_DROPPED'], true)) {
            Billing::markFailed($payment, ['error' => $request->json('data.error_details.error_description') ?? $status]);
        }

        return response('ok');
    }
}
