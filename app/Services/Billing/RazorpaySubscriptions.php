<?php

namespace App\Services\Billing;

use App\Models\CardSubscription;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Razorpay Subscriptions API: card debits once per billing cycle, with a future start date as the free trial. */
class RazorpaySubscriptions
{
    private const MONTHS = 120; // Razorpay needs an end; ten years, or until cancelled

    private function http(): PendingRequest
    {
        return Http::baseUrl('https://api.razorpay.com/v1')->acceptJson()->timeout(20)
            ->withBasicAuth(config('billing.razorpay.key_id'), config('billing.razorpay.key_secret'));
    }

    public function create(CardSubscription $sub): void
    {
        $data = [
            'plan_id' => $this->planId($sub),
            'total_count' => intdiv(self::MONTHS, $sub->months()),
            'customer_notify' => true,
            'expire_by' => now()->addHours(2)->timestamp, // time to finish adding the card
            'notes' => ['workspace_id' => (string) $sub->workspace_id, 'plan' => $sub->plan],
        ];
        if ($sub->starts_at->isFuture()) {
            $data['start_at'] = $sub->starts_at->timestamp;
        }
        $res = $this->http()->post('/subscriptions', $data);
        if (! $res->successful() || ! $res->json('id')) {
            throw new RuntimeException($res->json('error.description') ?? 'Could not start the Razorpay subscription.');
        }
        $sub->update(['gateway_id' => $res->json('id'), 'manage_url' => $res->json('short_url')]);
    }

    /** Stop all future debits now. Throws if Razorpay did not confirm, so we never show "cancelled" wrongly. */
    public function cancel(CardSubscription $sub): void
    {
        $res = $this->http()->post("/subscriptions/{$sub->gateway_id}/cancel", ['cancel_at_cycle_end' => false]);
        if ($res->successful()) {
            return;
        }
        $status = $this->http()->get("/subscriptions/{$sub->gateway_id}")->json('status');
        if (! in_array($status, ['cancelled', 'completed', 'expired'], true)) {
            throw new RuntimeException($res->json('error.description') ?? 'Razorpay did not cancel the subscription.');
        }
    }

    /** What Razorpay knows about this subscription now. */
    public function fetch(CardSubscription $sub): array
    {
        return $this->http()->timeout(8)->get("/subscriptions/{$sub->gateway_id}")->throw()->json();
    }

    /** Debits that went through, oldest first. */
    public function paidInvoices(CardSubscription $sub): array
    {
        return $this->http()->get('/invoices', ['subscription_id' => $sub->gateway_id, 'count' => 100])->throw()
            ->collect('items')->where('status', 'paid')->whereNotNull('payment_id')->sortBy('billing_start')->values()->all();
    }

    private function planId(CardSubscription $sub): string
    {
        $paise = (int) round($sub->total * 100);
        // The key id is part of it because test and live accounts have separate plans.
        $key = config('billing.razorpay.key_id').':'.$sub->plan.':'.$sub->cycle.':'.$paise;
        if ($id = DB::table('gateway_plans')->where('key', $key)->value('gateway_plan_id')) {
            return $id;
        }
        $res = $this->http()->post('/plans', [
            ...($sub->months() % 12 === 0 ? ['period' => 'yearly', 'interval' => $sub->months() / 12] : ['period' => 'monthly', 'interval' => $sub->months()]),
            'item' => [
                'name' => config('billing.seller.name').' '.$sub->planName(), 'amount' => $paise, 'currency' => config('billing.currency'),
                'description' => 'Every '.$sub->every().', including '.config('billing.gst_rate').'% GST',
            ],
        ]);
        $id = $res->json('id');
        if (! $res->successful() || ! $id) {
            throw new RuntimeException($res->json('error.description') ?? 'Could not create the Razorpay plan.');
        }
        DB::table('gateway_plans')->insertOrIgnore(['key' => $key, 'gateway_plan_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Checkout signature for a subscription: payment id first, then the subscription id we stored. */
    public static function validSignature(string $subscriptionId, string $paymentId, string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', $paymentId.'|'.$subscriptionId, (string) config('billing.razorpay.key_secret')), $signature);
    }
}
