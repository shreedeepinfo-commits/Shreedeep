<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Reseller;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Billing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Today's price list, and new customers who pay at once instead of starting a free trial. */
class PlanPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    /** What Razorpay says about the order. */
    private array $attempts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'billing.card_trial.enabled' => false, 'billing.auto_invoice' => false, 'billing.test_payments' => false,
            'billing.razorpay' => ['key_id' => 'rzp_test_x', 'key_secret' => 'rzsecret', 'webhook_secret' => 'whsecret'],
        ]);
        Http::fake(fn ($r) => str_ends_with($r->url(), '/orders/order_1/payments') ? Http::response(['items' => $this->attempts]) : Http::response(['id' => 'order_1']));
        $this->post('/register', ['name' => 'Asha', 'company' => 'Homes', 'email' => 'asha@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])
            ->assertRedirect('/subscription');
        $this->ws = Workspace::firstOrFail();
    }

    public function test_price_list(): void
    {
        $this->assertSame(['growth', 'pro', 'premium'], array_keys(Billing::plans()));
        $this->assertSame(['halfyearly', 'yearly', 'biennial'], array_keys(Billing::cycles()));
        $prices = fn ($plan) => array_map(fn ($c) => Billing::price($plan, $c), array_keys(Billing::cycles()));
        $this->assertSame([7500.0, 12000.0, 20000.0], $prices('growth'));
        $this->assertSame([9000.0, 15000.0, 25000.0], $prices('pro'));
        $this->assertSame([12000.0, 18000.0, 30000.0], $prices('premium'));

        $this->get('/subscription')->assertOk()->assertSeeInOrder(['₹8,850', '₹14,160', '₹23,600', '₹10,620', '₹17,700', '₹29,500', '₹14,160', '₹21,240', '₹35,400'])
            ->assertDontSee('Basic')->assertDontSee('free trial')->assertDontSee('Add your card');
    }

    public function test_plan_limits(): void
    {
        $this->assertSame([
            'growth' => ['numbers' => 1, 'members' => 2, 'contacts' => 5000, 'flows' => 15],
            'pro' => ['numbers' => 1, 'members' => 5, 'contacts' => 25000, 'flows' => null],
            'premium' => ['numbers' => 2, 'members' => 10, 'contacts' => null, 'flows' => null],
        ], array_map(fn ($p) => $p['limits'], Billing::plans()));
        $this->get('/subscription')->assertSee('1 WhatsApp number')->assertSee('2 WhatsApp numbers')->assertSee('25,000 contacts');
    }

    public function test_nothing_can_be_sent_before_the_first_payment_and_there_is_no_trial(): void
    {
        $this->assertFalse($this->ws->onTrial());
        $this->get('/dashboard')->assertOk()->assertSee('Choose a plan and pay')->assertDontSee('id="plan-sheet"', false);
        $this->get('/whatsapp')->assertOk()->assertSee('Choose a plan to connect WhatsApp');
        $this->post('/contacts', ['phone' => '919800000001'])->assertRedirect('/subscription');
        $this->post('/subscription/card', ['plan' => 'growth', 'cycle' => 'halfyearly', 'agree' => 1])->assertNotFound();
    }

    public function test_customer_pays_once_and_the_plan_starts(): void
    {
        foreach (['starter' => 'yearly', 'growth' => 'monthly'] as $plan => $cycle) { // no longer sold
            $this->post('/subscription/checkout', ['plan' => $plan, 'cycle' => $cycle, 'gateway' => 'razorpay'])->assertSessionHasErrors();
        }
        $this->post('/subscription/checkout', ['plan' => 'premium', 'cycle' => 'biennial', 'gateway' => 'razorpay'])->assertOk()->assertSee('35,400')->assertDontSee('full amount back');
        Http::assertSent(fn ($r) => $r['amount'] === 3540000);

        $payment = Payment::firstOrFail();
        $this->post("/subscription/payments/{$payment->id}/razorpay", [
            'razorpay_payment_id' => 'pay_1', 'razorpay_order_id' => 'order_1', 'razorpay_signature' => hash_hmac('sha256', 'order_1|pay_1', 'rzsecret'),
        ])->assertRedirect('/subscription');
        $ws = $this->ws->fresh();
        $this->assertSame(['premium', 2, true], [$ws->plan, $ws->limit('numbers'), $ws->hasCrm()]);
        $this->assertEqualsWithDelta(now()->addYears(2)->timestamp, $ws->plan_ends_at->timestamp, 60);
        auth()->user()->unsetRelations();
        $this->get('/subscription')->assertOk()->assertSee('Renew Premium');
    }

    public function test_plan_starts_even_if_the_browser_was_closed_and_no_webhook_came(): void
    {
        $this->post('/subscription/checkout', ['plan' => 'pro', 'cycle' => 'yearly', 'gateway' => 'razorpay'])->assertOk();
        foreach ([[], [['id' => 'pay_1', 'status' => 'failed', 'amount' => 1770000]], [['id' => 'pay_2', 'status' => 'captured', 'amount' => 100]]] as $this->attempts) {
            $this->artisan('payments:sync')->assertSuccessful();
            $this->assertFalse($this->ws->fresh()->hasActivePlan());
        }
        $this->attempts = [['id' => 'pay_1', 'status' => 'failed', 'amount' => 1770000], ['id' => 'pay_3', 'status' => 'captured', 'amount' => 1770000]];
        $this->artisan('payments:sync')->assertSuccessful();
        $ends = $this->ws->fresh()->plan_ends_at;
        $this->artisan('payments:sync')->assertSuccessful(); // not added twice
        $this->assertSame(['pro', 'pay_3'], [$this->ws->fresh()->plan, Payment::firstOrFail()->gateway_payment_id]);
        $this->assertEquals($ends, $this->ws->fresh()->plan_ends_at);
    }

    public function test_resellers_keep_their_plans(): void
    {
        $this->assertSame(['starter', 'growth', 'pro'], array_keys(Billing::resellerPlans()));
        $this->assertSame(1499.0, (new Reseller)->price('growth'));
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($admin);
        $this->get('/admin/resellers')->assertOk()->assertSee('costs[starter]', false)->assertDontSee('costs[premium]', false);
        $this->get('/admin/plans')->assertOk()->assertSee('Premium')->assertSee('No free trial');
    }
}
