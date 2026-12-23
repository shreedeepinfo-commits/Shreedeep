{{-- Plans and auto-debit for workspaces under the card rules (monthly only). --}}
@php
    use App\Services\Billing\Billing;
    use App\Services\Billing\CardBilling;
    use App\Support\Num;
    $sub = $workspace->cardSubscription();
    $live = $sub?->isLive();
    $trialOffer = CardBilling::trialAvailable($workspace);
    $rules = config('billing.card_trial');
    $next = $sub?->nextDebitAt();
    $limited = $workspace->hasTrialMessageLimit() && ! $workspace->isExpired();
    $left = $live ? $sub->monthsLeftInCommitment() : 0;
    $canMonthly = ! $live || $sub->status === 'trial'; // an active card can only move to a longer payment
    $offered = collect($cycles)->when(! $canMonthly, fn ($c) => $c->except('monthly'));
    $first = $offered->keys()->first();
@endphp

@if ($limited)
    @php $used = $workspace->trial_messages_used; $limit = $workspace->trial_message_limit; @endphp
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 mb-6">
        <div class="flex justify-between font-semibold"><span>Trial messages</span><span>{{ $used }} / {{ $limit }} sent</span></div>
        <div class="h-2 rounded-full bg-slate-100 mt-3 overflow-hidden"><div class="h-full rounded-full {{ $used >= $limit ? 'bg-red-600' : 'bg-brand-600' }}" style="width: {{ min(100, $used * 100 / max(1, $limit)) }}%"></div></div>
        <p class="text-sm text-slate-500 mt-2">{{ $used >= $limit ? 'Limit reached. Start your paid plan below to send more now.' : ($limit - $used).' messages left in your free trial.' }}</p>
    </div>
@endif

@if ($sub && $sub->status !== 'cancelled')
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 mb-6 flex flex-wrap items-center gap-4">
        <x-icon name="card" class="w-6 h-6 text-brand-600" />
        <div class="flex-1 min-w-[14rem]">
            <div class="font-semibold">{{ $sub->planName() }} · ₹{{ number_format($sub->total, 2) }} every month @if ($sub->card)<span class="font-normal text-slate-500">from {{ $sub->card }}</span>@endif</div>
            <div class="text-sm text-slate-500">
                @if ($sub->status === 'halted')
                    The card could not be debited, so sending is paused. Choose a plan below to pay with a new card.
                @elseif ($sub->status === 'pending')
                    The last debit failed. We try again once a day for 3 days. Your panel still works.
                @elseif ($sub->cancel_requested_at)
                    Cancellation saved. {{ $left }} more monthly {{ Str::plural('payment', $left) }}, then auto-debit stops by itself.
                @elseif ($next)
                    Next debit on {{ $next->format('d M Y') }}.@if ($sub->status !== 'trial' && $left > 0) {{ $left }} of {{ $sub->min_months }} minimum months left.@endif
                @endif
            </div>
        </div>
        @if ($sub->status === 'pending' && $sub->manage_url)
            <a href="{{ $sub->manage_url }}" target="_blank" rel="noopener" class="rounded-xl px-4 py-2.5 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white">Update card</a>
        @endif
        @if ($live && ! $sub->cancel_requested_at)
            <form method="POST" action="{{ route('subscription.card.cancel') }}" onsubmit="return confirm(@js($sub->status === 'trial' ? 'Cancel the trial? Your card will not be charged for the plan.' : ($left > 0 ? "Your {$sub->min_months}-month minimum has {$left} payments left. They will still be debited, then auto-debit stops. Continue?" : 'Stop auto-debit? Your plan works until the end of this month\'s payment.')))">
                @csrf
                <x-btn variant="outline">{{ $sub->status === 'trial' ? 'Cancel trial' : 'Cancel auto-debit' }}</x-btn>
            </form>
        @endif
    </div>
@endif

<h2 class="text-lg font-bold text-slate-900 mb-1">{{ $trialOffer ? 'Add your card to start your free trial' : ($canMonthly && $live ? 'Start your paid plan now' : ($live ? 'Pay for longer and save' : 'Choose a plan')) }}</h2>
    <p class="text-sm text-slate-600 mb-4">
        @if ($trialOffer)
            Monthly: {{ $rules['days'] }} days free with {{ $rules['messages'] }} messages, then your card is debited every month. Or pay for longer at a lower price and start right away.
        @elseif (! $canMonthly)
            Your monthly auto-debit stops and the new months are added after the time you already paid for.
        @elseif ($live)
            No need to wait for the trial to end. You pay today and the message limit is removed.
        @else
            Pay monthly by card auto-debit, or pay for longer at a lower price.
        @endif
    </p>
    @if (! $gateway = CardBilling::gateway())
        <p class="mb-8 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 text-sm">Online payment is being set up. Contact support to activate.</p>
    @else
        <form method="POST" action="{{ route('subscription.card.start') }}" class="mb-8">
            @csrf
            <input type="hidden" name="cycle" class="cycle-input" value="{{ $first }}">
            <div class="flex flex-wrap rounded-xl bg-white border border-slate-200 p-1 mb-4 w-fit">
                @foreach ($offered as $ck => $c)
                    <button type="button" data-cycle="{{ $ck }}" class="cycle-btn px-4 py-2 text-sm font-semibold rounded-lg">{{ match (true) { $c['months'] === 1 => '1 month', $c['months'] === 12 => '1 year', $c['months'] % 12 === 0 => ($c['months'] / 12).' years', default => $c['months'].' months' } }}</button>
                @endforeach
            </div>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                @foreach ($plans as $key => $p)
                    <div class="bg-white rounded-2xl border {{ ! empty($p['popular']) ? 'border-brand-500 ring-2 ring-brand-100' : 'border-slate-200' }} shadow-sm p-6 flex flex-col">
                        <div class="font-bold text-lg">{{ $p['name'] }}</div>
                        <div class="text-sm text-slate-500">{{ $p['tagline'] }}</div>
                        @foreach ($offered as $ck => $c)
                            @php $price = Billing::price($key, $ck); $save = Billing::price($key, 'monthly') * $c['months'] - $price; @endphp
                            <div class="price mt-4" data-cycle="{{ $ck }}">
                                <div class="text-3xl font-bold text-slate-900">₹{{ Num::indian(Billing::perMonth($key, $ck)) }}<span class="text-sm font-normal text-slate-500">/month</span></div>
                                <div class="text-xs text-slate-500 mt-1">₹{{ Num::indian($price) }} + {{ config('billing.gst_rate') }}% GST = <b>₹{{ number_format($price + Billing::gst($price), 2) }}</b> {{ $c['months'] === 1 ? 'every month' : 'for '.$c['months'].' months' }}</div>
                                @if ($save > 0)<div class="text-xs font-semibold text-emerald-700 mt-1">You save ₹{{ Num::indian($save) }}</div>@endif
                            </div>
                        @endforeach
                        <ul class="mt-5 mb-6 space-y-2 text-sm flex-1">
                            @foreach ($p['limits'] as $lk => $lv)
                                <li class="flex gap-2"><x-icon name="check" class="w-4 h-4 text-brand-600 mt-0.5" />{{ $lv === null ? 'Unlimited' : Num::indian($lv) }} {{ strtolower(config("billing.limit_labels.$lk")) }}</li>
                            @endforeach
                            @foreach ($p['features'] as $f)
                                <li class="flex gap-2"><x-icon name="check" class="w-4 h-4 text-emerald-600 mt-0.5" />{{ $f }}</li>
                            @endforeach
                        </ul>
                        <button name="plan" value="{{ $key }}" class="w-full rounded-xl px-4 py-2.5 text-sm font-semibold {{ ! empty($p['popular']) ? 'bg-brand-600 hover:bg-brand-700 text-white' : 'bg-white border border-slate-300 hover:border-brand-400 text-slate-700' }}"><span class="monthly-only">{{ $trialOffer ? 'Start free trial' : 'Pay and start '.$p['name'] }}</span><span class="prepaid-only">Pay once for {{ $p['name'] }}</span></button>
                    </div>
                @endforeach
            </div>
            <div class="mt-4 bg-white rounded-2xl border border-slate-200 p-5 space-y-3 text-sm">
                @if (! $workspace->billing_state)
                    <label class="block max-w-xs"><span class="font-medium">Your state (for the GST invoice)</span>
                        <select name="billing_state" required class="mt-1.5 w-full border border-slate-200 rounded-xl px-3 py-2.5">
                            <option value="">Choose…</option>
                            @foreach (config('billing.states') as $st)<option @selected(old('billing_state') === $st)>{{ $st }}</option>@endforeach
                        </select>
                    </label>
                @endif
                <p class="prepaid-only text-slate-600">One-time payment by card, UPI or net banking. Nothing is debited automatically; you renew it yourself.</p>
                <label class="monthly-only flex gap-3 items-start"><input type="checkbox" name="agree" value="1" required class="mt-1">
                    <span>I agree to the plan amount being debited from my card every month.
                        @if ($rules['min_months'] > 0) The plan has a minimum of <b>{{ $rules['min_months'] }} monthly payments</b>.@endif
                        @if ($trialOffer) If I cancel during the free trial, nothing is charged for the plan.@endif</span>
                </label>
            </div>
        </form>
    @endif
