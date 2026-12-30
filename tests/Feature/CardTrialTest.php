<?php

namespace Tests\Feature;

use App\Models\CardSubscription;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\Workspace;
use App\Services\Billing\Billing;
use App\Services\Billing\CardBilling;
use App\Services\WhatsApp\CloudApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CardTrialTest extends TestCase
{
    use RefreshDatabase, \Tests\Concerns\SellsMonthlyPlans;

    private Workspace $ws;

    private int $subs = 0;

    private int $clock = 1000;

    private bool $cancelWorks = true;

    private bool $refundWorks = true;

    /** What Razorpay answers when asked about a subscription, and its paid invoices. */
    private array $remote = ['status' => 'created'];

    private array $paid = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sellMonthlyPlans([
            'starter' => ['quarterly' => 949, 'halfyearly' => 899, 'yearly' => 799, 'biennial' => 639],
            'growth' => ['quarterly' => 1424, 'halfyearly' => 1349, 'yearly' => 1199, 'biennial' => 959],
            'pro' => ['quarterly' => 1899, 'halfyearly' => 1799, 'yearly' => 1499, 'biennial' => 1199],
        ]);
        config(['billing.plans.growth.price' => 1499, 'billing.plans.pro.price' => 1999]);
        config([
            'billing.card_trial' => ['enabled' => true, 'days' => 3, 'messages' => 50, 'min_months' => 3, 'grace_days' => 4, 'auto_debit_max' => 15000, 'refund_days' => 3],
            'billing.razorpay' => ['key_id' => 'rzp_test_x', 'key_secret' => 'rzsecret', 'webhook_secret' => 'whsecret'],
        ]);
        Http::fake(function ($request) {
            $url = $request->url();

            return match (true) {
                str_ends_with($url, '/v1/orders') => Http::response(['id' => 'order_1']),
                str_ends_with($url, '/refund') => $this->refundWorks ? Http::response(['id' => 'rfnd_1']) : Http::response(['error' => ['description' => 'low balance']], 400),
                str_contains($url, '/v1/payments/') => Http::response(['amount_refunded' => 0]),
                str_ends_with($url, '/v1/plans') => Http::response(['id' => 'plan_1']),
                str_ends_with($url, '/cancel') => $this->cancelWorks ? Http::response(['status' => 'cancelled']) : Http::response(['error' => ['description' => 'down']], 500),
                str_ends_with($url, '/v1/subscriptions') => Http::response(['id' => 'sub_'.++$this->subs, 'short_url' => 'https://rzp.io/x']),
                str_contains($url, '/v1/subscriptions/') => Http::response($this->remote),
                str_contains($url, '/v1/invoices') => Http::response(['items' => $this->paid]),
                str_ends_with($url, '/messages') => $request['to'] === 'bad'
                    ? Http::response(['error' => ['message' => 'Bad number', 'code' => 100]], 400)
                    : Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]]),
                default => Http::response([], 404),
            };
        });
    }

    private function signUp(): void
    {
        $this->post('/register', ['name' => 'Asha', 'company' => 'Homes', 'email' => 'asha@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])
            ->assertRedirect('/subscription');
        $this->ws = Workspace::firstOrFail();
    }

    private function choose(string $plan = 'growth', string $cycle = 'monthly')
    {
        return $this->post('/subscription/card', ['plan' => $plan, 'cycle' => $cycle, 'billing_state' => 'Rajasthan', 'agree' => 1]);
    }

    private function approve(string $id = 'sub_1'): void
    {
        $sub = CardSubscription::where('gateway_id', $id)->firstOrFail();
        $this->post("/subscription/card/{$sub->id}/razorpay", [
            'razorpay_payment_id' => 'pay_auth', 'razorpay_signature' => hash_hmac('sha256', "pay_auth|{$id}", 'rzsecret'),
        ])->assertRedirect($sub->is_trial ? '/whatsapp' : '/subscription');
        $this->nextRequest();
    }

    /** A real request loads the user and workspace again; the test guard keeps the old objects. */
    private function nextRequest(): void
    {
        auth()->user()?->unsetRelations();
    }

    private function event(string $name, string $sub = 'sub_1', ?string $pay = null, int $paise = 176882, ?int $at = null, int $months = 1)
    {
        $payload = ['subscription' => ['entity' => ['id' => $sub, 'current_end' => now()->addMonthsNoOverflow($months)->timestamp]]];
        if ($pay) {
            $payload['payment'] = ['entity' => ['id' => $pay, 'amount' => $paise, 'card' => ['network' => 'Visa', 'last4' => '1111']]];
        }
        $body = json_encode(['event' => "subscription.{$name}", 'created_at' => $at ?? $this->clock++, 'payload' => $payload]);

        $this->nextRequest();

        return $this->call('POST', '/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsecret'),
        ], $body);
    }

    private function startTrial(): void
    {
        $this->signUp();
        $this->choose()->assertOk();
        $this->approve();
    }

    private function account(): WhatsappAccount
    {
        return WhatsappAccount::withoutGlobalScopes()->firstOrCreate(['workspace_id' => $this->ws->id], [
            'waba_id' => '1', 'phone_number_id' => '99', 'access_token' => 't', 'status' => 'connected',
        ]);
    }

    private function send(string $to = '919999999999'): array
    {
        return $this->account()->api()->sendText('99', $to, 'Hi');
    }

    private function sendError(): string
    {
        try {
            $this->send();
        } catch (CloudApiException $e) {
            return $e->getMessage();
        }

        return '';
    }

    public function test_popup_asks_new_signups_to_choose_a_plan_until_a_card_is_added(): void
    {
        $popup = 'Add your card or UPI and use your 3-day free trial';
        $this->signUp();
        $this->get('/subscription')->assertOk()->assertSee($popup)
            ->assertSeeInOrder(['₹959', 'when you pay for 2 years']) // the lowest price on the plan card
            ->assertSee('₹1,768.82 with GST')->assertSee('₹16,977.84 with GST');
        $this->get('/dashboard')->assertOk()->assertSee($popup);
        $this->choose()->assertOk()->assertDontSee($popup); // not over the card page
        $this->approve();
        $this->get('/dashboard')->assertOk()->assertDontSee($popup);
        $this->get('/subscription')->assertOk()->assertDontSee($popup);
    }

    public function test_approval_is_found_without_a_webhook_or_browser_return(): void
    {
        $this->signUp();
        $this->choose()->assertOk();
        $this->get('/subscription')->assertOk();
        $this->assertSame('no_card', $this->ws->fresh()->status());

        $this->remote = ['status' => 'authenticated', 'paid_count' => 0]; // approved in the UPI app, page closed
        $this->nextRequest();
        $this->get('/subscription')->assertOk()->assertSee('0 / 50 sent')->assertSee('Cancel trial');
        $this->assertSame('trial', CardSubscription::first()->status);
        $ends = $this->ws->fresh()->trial_ends_at;

        // The first debit is found too, once.
        $this->travel(3)->days();
        $end = now()->addMonth()->startOfSecond();
        $this->remote = ['status' => 'active', 'paid_count' => 1];
        $this->paid = [['status' => 'paid', 'payment_id' => 'pay_1', 'amount_paid' => 176882, 'billing_start' => now()->timestamp, 'billing_end' => $end->timestamp]];
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->event('charged', pay: 'pay_1')->assertOk();
        $this->assertSame(1, Payment::count());
        $this->assertSame('active', CardSubscription::first()->status);
        $this->assertTrue($this->ws->fresh()->hasActivePlan());
        $this->assertNotNull($ends);

        $this->remote = ['status' => 'cancelled', 'paid_count' => 1]; // cancelled in the UPI app
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame('cancelled', CardSubscription::first()->status);
        $this->assertTrue($this->ws->fresh()->hasActivePlan());
    }

    public function test_unapproved_page_is_closed_and_gateway_trouble_does_not_break_the_page(): void
    {
        $this->signUp();
        $this->choose()->assertOk();
        $this->remote = ['status' => 'cancelled'];
        $this->artisan('subscriptions:sync --waiting')->assertSuccessful();
        $this->assertSame('cancelled', CardSubscription::first()->status);
        $this->assertSame('no_card', $this->ws->fresh()->status());

        $this->choose()->assertOk();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response([], 500)]);
        $this->get('/subscription')->assertOk()->assertSee('Start free trial');
    }

    public function test_nothing_works_until_a_card_is_added(): void
    {
        $this->signUp();
        $this->assertSame('no_card', $this->ws->status());
        $this->get('/subscription')->assertOk()->assertSee('Start free trial')->assertSee('3 monthly payments')->assertSee('1 year')->assertSee('2 years');
        $this->get('/dashboard')->assertOk()->assertSee('Add your card or UPI to start your free trial');
        $this->post('/groups', ['name' => 'VIP'])->assertRedirect('/subscription');
        $this->assertStringContainsString('no active plan', $this->sendError());
        $this->post('/subscription/checkout', ['plan' => 'starter', 'cycle' => 'monthly', 'gateway' => 'razorpay'])->assertSessionHasErrors('plan');
        $this->post('/subscription/card', ['plan' => 'growth', 'cycle' => 'yearly', 'billing_state' => 'Rajasthan'])->assertSessionHasErrors('agree');
        $this->get('/whatsapp')->assertOk()->assertSee('Add card or UPI to connect WhatsApp')->assertDontSee('id="connect-whatsapp"', false);
        $this->postJson('/whatsapp/connect', ['code' => 'x', 'waba_id' => '1', 'phone_number_id' => '2'])->assertStatus(402);
        $ticket = \App\Http\Controllers\WhatsappSignupBridgeController::ticket($this->ws, 1, 'https://x.test');
        $this->get('/connect/whatsapp?t='.urlencode($ticket))->assertForbidden();
    }

    public function test_card_starts_a_three_day_trial_and_charges_nothing(): void
    {
        $this->signUp();
        $this->choose('pro')->assertOk()->assertSee('sub_1')->assertSee('checkout.razorpay.com')->assertSee("sequence: ['block.card', 'block.upi']", false);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/plans') && $r['period'] === 'monthly' && $r['item']['amount'] === 235882);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/subscriptions') && abs($r['start_at'] - now()->addDays(3)->timestamp) < 5);
        $this->assertTrue($this->ws->fresh()->isExpired()); // the bank has not approved it yet

        $sub = CardSubscription::firstOrFail();
        $this->post("/subscription/card/{$sub->id}/razorpay", ['razorpay_payment_id' => 'pay_auth', 'razorpay_signature' => 'forged'])->assertSessionHasErrors('plan');
        $this->assertTrue($this->ws->fresh()->isExpired());

        $this->approve();
        $this->event('authenticated')->assertOk();
        $ws = $this->ws->fresh();
        $this->assertSame('trial', $ws->status());
        $this->assertSame(3, $ws->daysLeft());
        $this->assertSame(15, $ws->limit('members'));
        $this->assertSame(0, Payment::count());
        $this->get('/subscription')->assertOk()->assertSee('0 / 50 sent')->assertSee('Cancel trial');
        $this->get('/dashboard')->assertOk()->assertSee('will be debited');
    }

    public function test_only_fifty_trial_messages_and_failed_ones_do_not_count(): void
    {
        $this->startTrial();
        try {
            $this->send('bad');
        } catch (CloudApiException) {
        }
        $this->assertSame(0, (int) $this->ws->fresh()->trial_messages_used);

        for ($i = 0; $i < 50; $i++) {
            $this->send();
        }
        $this->nextRequest();
        $this->assertStringContainsString('50 messages is used up', $this->sendError());
        $this->assertSame(50, (int) $this->ws->fresh()->trial_messages_used);
        $this->get('/subscription')->assertSee('Limit reached');

        $this->event('charged', pay: 'pay_1')->assertOk();
        $this->assertSame('', $this->sendError());
    }

    public function test_monthly_debit_activates_plan_with_invoice_once(): void
    {
        $this->startTrial();
        $this->travel(3)->days();
        $this->travel(1)->hours();
        $this->assertFalse($this->ws->fresh()->isExpired()); // waiting for the debit

        $this->event('charged', pay: 'pay_1', paise: 100)->assertStatus(422);
        $this->event('charged', pay: 'pay_1')->assertOk();
        $this->event('charged', pay: 'pay_1')->assertOk();
        $ws = $this->ws->fresh();
        $this->assertSame('active', $ws->status());
        $this->assertSame(now()->addMonthNoOverflow()->timestamp, $ws->plan_ends_at->timestamp);
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, Invoice::count());
        $this->get('/subscription')->assertOk()->assertSee('Visa 1111')->assertSee('2 of 3 minimum months left')->assertDontSee('Start your paid plan now')->assertSee('Move to a longer period and save');

        $this->travel(1)->months();
        $this->event('charged', pay: 'pay_2')->assertOk();
        $this->assertSame(2, Invoice::count());
        $this->assertSame(now()->addMonthNoOverflow()->timestamp, $this->ws->fresh()->plan_ends_at->timestamp);
    }

    public function test_failed_debit_keeps_access_during_retries_then_pauses(): void
    {
        $this->startTrial();
        $this->travel(3)->days();
        $this->travel(2)->hours();
        $this->event('pending')->assertOk();
        $this->assertSame('pending', $this->ws->fresh()->status());
        $this->assertFalse($this->ws->fresh()->isExpired());
        $this->get('/subscription')->assertOk()->assertSee('Update payment')->assertSee('https://rzp.io/x');

        $this->travel(3)->days();
        $this->event('halted')->assertOk();
        $this->event('pending', at: 5)->assertOk(); // late, older event
        $this->assertTrue($this->ws->fresh()->isExpired());
        $this->assertStringContainsString('paused', $this->sendError());

        // Pays with a new card: charged today, no second trial.
        $this->get('/subscription')->assertOk()->assertSee('Pay and start Growth');
        $this->choose()->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/subscriptions') && ! isset($r['start_at']));
        $this->approve('sub_2');
        $this->event('charged', 'sub_2', 'pay_9')->assertOk();
        $this->assertSame('active', $this->ws->fresh()->status());
        $this->assertSame('cancelled', CardSubscription::where('gateway_id', 'sub_1')->value('status'));
    }

    public function test_access_ends_by_itself_if_the_gateway_never_reports(): void
    {
        $this->startTrial();
        $this->travel(8)->days();
        $this->assertTrue($this->ws->fresh()->isExpired());
    }

    public function test_cancel_in_trial_never_charges_and_trial_is_once(): void
    {
        $this->startTrial();
        $this->cancelWorks = false;
        $this->post('/subscription/card/cancel')->assertSessionHasErrors('plan');
        $this->assertSame('trial', CardSubscription::first()->status);

        $this->cancelWorks = true;
        $this->post('/subscription/card/cancel')->assertSessionHas('status', fn ($s) => str_contains($s, 'will not be charged'));
        $this->assertSame('cancelled', CardSubscription::first()->status);
        $this->assertTrue($this->ws->fresh()->onTrial());
        $this->travel(4)->days();
        $this->assertTrue($this->ws->fresh()->isExpired());
        $this->assertFalse(CardBilling::trialAvailable($this->ws->fresh()));
    }

    public function test_cancel_before_the_minimum_stops_after_the_last_payment(): void
    {
        $this->startTrial();
        $this->event('charged', pay: 'pay_1')->assertOk();
        $this->post('/subscription/card/cancel')->assertSessionHas('status', fn ($s) => str_contains($s, '2 more monthly payments'));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/cancel'));

        foreach (range(2, 3) as $n) {
            $this->assertTrue(CardSubscription::first()->isLive());
            $this->travel(1)->months();
            $this->event('charged', pay: "pay_{$n}")->assertOk();
        }
        $this->assertSame('cancelled', CardSubscription::first()->status);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sub_1/cancel'));
        $this->assertTrue($this->ws->fresh()->hasActivePlan()); // the last month is still used up
    }

    public function test_paying_early_removes_the_limit_and_stops_the_trial_debit(): void
    {
        $this->startTrial();
        $this->get('/subscription')->assertSee('Start your paid plan now');
        $this->choose('growth')->assertOk();
        $this->approve('sub_2');
        $this->event('charged', 'sub_2', 'pay_1')->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sub_1/cancel'));
        $this->assertFalse($this->ws->fresh()->hasTrialMessageLimit());
        $this->choose()->assertSessionHasErrors('plan'); // cannot be billed twice
    }

    public function test_crm_is_only_in_the_pro_plan_for_card_customers(): void
    {
        $this->startTrial(); // Growth
        $contact = Contact::create(['workspace_id' => $this->ws->id, 'phone' => '919800000001', 'name' => 'Ravi']);
        $this->nextRequest();
        $this->get('/crm/pipeline')->assertRedirect('/subscription')->assertSessionHasErrors('plan');
        $this->get('/crm/follow-ups')->assertRedirect('/subscription');
        $this->get('/contacts')->assertOk()->assertSee('Ravi')->assertDontSee('Pipeline')->assertDontSee('Contacts & CRM');
        $this->get("/contacts/{$contact->id}")->assertOk()->assertDontSee('Deal value');
        $this->post("/contacts/{$contact->id}/lead", ['lead_status' => 'won', 'opt_in_source' => 'Walk-in'])->assertRedirect();
        $this->assertSame(['new', 'Walk-in'], [$contact->fresh()->lead_status, $contact->fresh()->opt_in_source]);

        $this->ws->fresh()->forceFill(['plan' => 'pro', 'plan_ends_at' => now()->addMonth()])->save();
        $this->nextRequest();
        $this->get('/crm/pipeline')->assertOk();
        $this->get("/contacts/{$contact->id}")->assertOk()->assertSee('Deal value');

        $this->ws->fresh()->forceFill(['plan' => 'growth', 'requires_card' => false])->save(); // a customer from before card billing
        $this->nextRequest();
        $this->get('/crm/pipeline')->assertOk();
    }

    public function test_longer_terms_cost_less_per_month(): void
    {
        foreach (['starter' => [999, 949, 899, 799, 639], 'growth' => [1499, 1424, 1349, 1199, 959], 'pro' => [1999, 1899, 1799, 1499, 1199]] as $plan => $rates) {
            $this->assertSame(array_map('floatval', $rates), array_map(fn ($c) => Billing::perMonth($plan, $c), ['monthly', 'quarterly', 'halfyearly', 'yearly', 'biennial']));
        }
        $this->assertSame(15336.0, Billing::price('starter', 'biennial'));
        $this->assertSame(9588.0, Billing::price('starter', 'yearly'));
        $this->assertSame(10794.0, Billing::price('pro', 'halfyearly'));
    }

    public function test_smaller_plans_get_the_trial_and_are_debited_for_the_chosen_period(): void
    {
        $this->signUp();
        foreach (['quarterly' => ['monthly', 3, 504096], 'halfyearly' => ['monthly', 6, 955092], 'yearly' => ['yearly', 1, 1131384]] as $cycle => [$period, $interval, $paise]) {
            $this->choose($cycle === 'yearly' ? 'starter' : 'growth', $cycle)->assertOk()->assertSee(number_format($paise / 100, 2));
            Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/plans') && [$r['period'], $r['interval'], $r['item']['amount']] === [$period, $interval, $paise]);
        }
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/subscriptions') && $r['total_count'] === 10 && isset($r['start_at']));

        $this->approve('sub_1'); // 3 months
        $this->assertSame('trial', $this->ws->fresh()->status());
        $this->assertSame(0, Payment::count());
        $this->travel(3)->days();
        $this->event('charged', pay: 'pay_1', paise: 504096, months: 3)->assertOk();
        $ws = $this->ws->fresh();
        $this->assertSame('quarterly', $ws->plan_cycle);
        $this->assertSame(now()->addMonthsNoOverflow(3)->timestamp, $ws->plan_ends_at->timestamp);
        $this->assertSame(1424.0, $ws->monthlyValue());
        $this->get('/subscription')->assertOk()->assertSee('every 3 months')->assertDontSee('minimum months left');

        $this->travel(3)->months(); // renews by itself for the same period
        $this->event('charged', pay: 'pay_2', paise: 504096, months: 3)->assertOk();
        $this->assertSame(2, Invoice::count());
        $this->post('/subscription/card/cancel')->assertSessionHas('status', fn ($s) => str_contains($s, 'Auto-debit cancelled'));
        $this->assertTrue($this->ws->fresh()->hasActivePlan());
    }

    /** Razorpay tells us that the one-time order was paid. */
    private function orderPaid(int $paise)
    {
        $this->nextRequest();
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_Y', 'order_id' => 'order_1', 'amount' => $paise]]]]);

        return $this->call('POST', '/webhooks/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsecret')], $body);
    }

    public function test_plans_above_the_auto_debit_limit_are_paid_at_once_and_refunded_in_three_days(): void
    {
        $this->assertTrue(CardBilling::autoDebit('starter', 'yearly'));
        foreach ([['growth', 'yearly'], ['pro', 'yearly'], ['starter', 'biennial'], ['growth', 'biennial'], ['pro', 'biennial']] as [$plan, $cycle]) {
            $this->assertFalse(CardBilling::autoDebit($plan, $cycle));
        }
        $this->signUp();
        $this->choose('growth', 'yearly')->assertOk()->assertSee('16,977.84')->assertSee('Cancel within 3 days');
        $this->assertSame(0, CardSubscription::count());
        $this->orderPaid(1697784)->assertOk();
        $ws = $this->ws->fresh();
        $this->assertSame('active', $ws->status());
        $this->assertFalse($ws->hasTrialMessageLimit());
        $this->get('/subscription')->assertOk()->assertSee('Money back until')->assertSee('Cancel and refund');
        $this->nextRequest();
        $this->get('/whatsapp')->assertOk()->assertDontSee('Add card or UPI to connect WhatsApp');

        $this->refundWorks = false;
        $this->post('/subscription/refund')->assertSessionHasErrors('plan');
        $this->assertSame('paid', Payment::first()->status);
        $this->assertTrue($this->ws->fresh()->hasActivePlan());

        $this->refundWorks = true;
        $this->travel(2)->days();
        $this->post('/subscription/refund')->assertSessionHas('status', fn ($s) => str_contains($s, '16,977.84'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/payments/pay_Y/refund') && $r['amount'] === 1697784);
        $this->assertSame('refunded', Payment::first()->status);
        $this->assertStringStartsWith('CN/', Invoice::first()->credit_note_number);
        $this->assertTrue($this->ws->fresh()->isExpired());
        $this->get('/subscription/invoices/'.Invoice::first()->id)->assertOk()->assertSee('Refunded on');

        $this->post('/subscription/refund')->assertSessionHasErrors('plan'); // only once
        $this->orderPaid(1697784)->assertOk(); // a late webhook does not bring the plan back
        $this->assertTrue($this->ws->fresh()->isExpired());
        $this->assertFalse(CardBilling::trialAvailable($this->ws->fresh())); // no second trial or money-back offer
        $this->nextRequest();
        $this->choose('growth', 'yearly')->assertOk()->assertDontSee('Cancel within 3 days');
    }

    public function test_refund_works_without_automatic_invoices(): void
    {
        config(['billing.auto_invoice' => false]);
        $this->signUp();
        $this->choose('growth', 'yearly')->assertOk();
        $this->orderPaid(1697784)->assertOk();
        $this->refundWorks = true;
        $this->post('/subscription/refund')->assertSessionHas('status');
        $this->assertSame('refunded', Payment::first()->status);
        $this->assertSame(0, Invoice::count());
        $this->assertTrue($this->ws->fresh()->isExpired());
    }

    public function test_refund_ends_after_three_days(): void
    {
        $this->signUp();
        $this->choose('pro', 'yearly');
        $this->orderPaid(2122584)->assertOk();
        $this->travel(3)->days();
        $this->travel(1)->minutes();
        $this->nextRequest();
        $this->get('/subscription')->assertOk()->assertDontSee('Cancel and refund');
        $this->post('/subscription/refund')->assertSessionHasErrors('plan');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/refund'));
    }

    public function test_paying_a_larger_plan_stops_the_card_debit(): void
    {
        $this->startTrial();
        $this->choose('growth', 'yearly')->assertOk();
        $this->cancelWorks = false; // Razorpay is down: the webhook must be sent again
        $this->orderPaid(1697784)->assertStatus(500);
        $this->cancelWorks = true;
        $this->orderPaid(1697784)->assertOk();
        $this->assertSame('cancelled', CardSubscription::first()->status);
        $this->assertSame(1, Invoice::count());
        $this->assertNull(CardBilling::refundable($this->ws->fresh())); // the free trial was already used
    }

    public function test_paying_customer_moves_to_a_longer_period_without_paying_twice(): void
    {
        $this->startTrial();
        $this->event('charged', pay: 'pay_1')->assertOk();
        $end = $this->ws->fresh()->plan_ends_at;
        $this->nextRequest();
        $this->choose('growth', 'monthly')->assertSessionHasErrors('plan');
        $this->choose('growth', 'halfyearly')->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/subscriptions') && ($r['start_at'] ?? 0) === $end->timestamp);

        $this->cancelWorks = false; // Razorpay is down: the webhook must be sent again
        $this->approve('sub_2');
        $this->event('authenticated', 'sub_2')->assertStatus(500);
        $this->assertTrue(CardSubscription::where('gateway_id', 'sub_1')->first()->isLive());
        $this->cancelWorks = true;
        $this->event('authenticated', 'sub_2')->assertOk();
        $this->assertSame('cancelled', CardSubscription::where('gateway_id', 'sub_1')->value('status'));
        $this->assertSame($end->timestamp, $this->ws->fresh()->plan_ends_at->timestamp);
        $this->assertSame(1, Payment::count());

        $this->travelTo($end);
        $this->event('charged', 'sub_2', 'pay_2', 955092, months: 6)->assertOk();
        $this->assertSame(now()->addMonthsNoOverflow(6)->timestamp, $this->ws->fresh()->plan_ends_at->timestamp);
    }

    public function test_existing_customers_are_untouched(): void
    {
        $old = User::factory()->create();
        $this->ws = $old->createWorkspace('Shop'); // from before card billing
        $this->actingAs($old);
        $this->assertTrue($this->ws->onTrial());
        $this->assertSame('', $this->sendError());
        $this->get('/subscription')->assertOk()->assertSee('Quarterly')->assertDontSee('Trial messages');
        $this->choose()->assertNotFound();
    }

    public function test_other_workspaces_cannot_use_a_card_and_admin_sees_the_state(): void
    {
        $this->startTrial();
        $sub = CardSubscription::firstOrFail();
        $stranger = User::factory()->create();
        $stranger->createWorkspace('Other');
        $this->actingAs($stranger)->post("/subscription/card/{$sub->id}/razorpay", ['razorpay_payment_id' => 'x', 'razorpay_signature' => 'y'])->assertNotFound();

        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        app(\App\Support\CurrentWorkspace::class)->set(null, null);
        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Payment pending');
        $this->get("/admin/customers/{$this->ws->id}")->assertOk()->assertSee('Auto-debit')->assertSee('Trial messages: 0 / 50');
    }

    public function test_customer_added_by_the_admin_is_live_at_once_without_a_trial(): void
    {
        $admin = \App\Models\User::factory()->create();
        $admin->createWorkspace('Owner');
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($admin);
        $this->get('/admin/customers')->assertOk()->assertDontSee('free trial')->assertSee('Paid for 24 months');
        $this->get('/admin/plans')->assertOk()->assertSee('3 days')->assertDontSee('14 days');

        $this->post('/admin/customers', ['company' => 'No Plan', 'name' => 'A', 'email' => 'a@x.test'])->assertSessionHasErrors(['plan', 'months']);

        foreach (['starter' => false, 'pro' => true] as $plan => $crm) {
            $this->post('/admin/customers', ['company' => "Direct {$plan}", 'name' => 'B', 'email' => "{$plan}@direct.test", 'plan' => $plan, 'months' => 24])->assertSessionHasNoErrors();
            $ws = \App\Models\Workspace::where('name', "Direct {$plan}")->firstOrFail();
            $this->assertSame(['active', 'biennial', null], [$ws->status(), $ws->plan_cycle, $ws->trial_ends_at]);
            $this->assertFalse($ws->needsFirstCard() || $ws->hasTrialMessageLimit());
            $this->assertSame($crm, $ws->hasCrm());
        }
        $this->actingAs($ws->owner)->get('/dashboard')->assertOk()->assertDontSee('id="plan-sheet"', false);
    }

    public function test_billing_details_are_optional_when_the_owner_makes_invoices_by_hand(): void
    {
        config(['billing.auto_invoice' => false]);
        $this->signUp();
        $this->get('/subscription')->assertOk()->assertDontSee('for the GST invoice');
        $this->post('/subscription/card', ['plan' => 'starter', 'cycle' => 'monthly', 'agree' => 1])->assertOk()->assertSee('sub_1');
        $this->post('/subscription/card', ['plan' => 'pro', 'cycle' => 'biennial', 'agree' => 1])->assertOk()->assertSee('order_1');
        $this->put('/subscription/billing', ['billing_name' => '', 'billing_state' => ''])->assertSessionHasNoErrors();
    }
}
