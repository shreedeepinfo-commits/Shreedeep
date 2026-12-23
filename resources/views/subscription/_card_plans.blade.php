{{-- Plans and auto-debit for workspaces under the card rules. --}}
@php
    use App\Models\CardSubscription;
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
    $offered = collect($cycles)->only(CardBilling::cyclesFor($workspace));
    $later = ! $trialOffer && $workspace->hasActivePlan() ? $workspace->plan_ends_at : null; // the new period waits for the paid time to end
    $refund = CardBilling::refundable($workspace);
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
            <div class="font-semibold">{{ $sub->planName() }} · ₹{{ number_format($sub->total, 2) }} every {{ $sub->every() }} @if ($sub->card)<span class="font-normal text-slate-500">from {{ $sub->card }}</span>@endif</div>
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
            <form method="POST" action="{{ route('subscription.card.cancel') }}" onsubmit="return confirm(@js($sub->status === 'trial' ? 'Cancel the trial? Your card will not be charged for the plan.' : ($left > 0 ? "Your {$sub->min_months}-month minimum has {$left} payments left. They will still be debited, then auto-debit stops. Continue?" : 'Stop auto-debit? Your plan works until '.$workspace->plan_ends_at?->format('d M Y').'.')))">
                @csrf
                <x-btn variant="outline">{{ $sub->status === 'trial' ? 'Cancel trial' : 'Cancel auto-debit' }}</x-btn>
            </form>
        @endif
    </div>
@endif

@if ($refund)
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 mb-6 flex flex-wrap items-center gap-4">
        <x-icon name="shield" class="w-6 h-6 text-emerald-600" />
        <div class="flex-1 min-w-[14rem]">
            <div class="font-semibold">Money back until {{ $refund->refundableUntil()->format('d M Y, h:i A') }}</div>
            <div class="text-sm text-slate-500">Not happy? Cancel before then and get the full ₹{{ number_format($refund->total, 2) }} back.</div>
        </div>
        <form method="POST" action="{{ route('subscription.refund') }}" onsubmit="return confirm(@js('Cancel the plan and get ₹'.number_format($refund->total, 2).' back? Sending stops right away.'))">
            @csrf
            <x-btn variant="outline">Cancel and refund</x-btn>
        </form>
    </div>
@endif

@if ($offered->isNotEmpty())
<h2 id="plans" class="scroll-mt-24 text-lg font-bold text-slate-900 mb-1">{{ match (true) { $trialOffer => 'Add your card to start your free trial', $live && $later !== null => 'Move to a longer period and save', $live => 'Start your paid plan now', default => 'Choose a plan' } }}</h2>
    <p class="text-sm text-slate-600 mb-4">
        @if ($trialOffer)
            Up to ₹{{ Num::indian($rules['auto_debit_max']) }}: {{ $rules['days'] }} days free with {{ $rules['messages'] }} messages, then your card is debited. Above that: pay now, and cancel within {{ $rules['refund_days'] }} days for a full refund.
        @elseif ($later)
            Auto-debit plans: nothing to pay today, the new plan starts on {{ $later->format('d M Y') }} when your paid time ends. Larger plans are paid now and the time you have left is added.
        @elseif ($live)
            No need to wait for the trial to end. You pay today and the message limit is removed.
        @else
            You pay today, and then the same card is debited each time the period ends.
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
                    <button type="button" data-cycle="{{ $ck }}" class="cycle-btn px-4 py-2 text-sm font-semibold rounded-lg">{{ $c['months'] === 1 || $c['months'] === 12 ? '1 ' : '' }}{{ CardSubscription::period($c['months']) }}</button>
                @endforeach
            </div>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                @foreach ($plans as $key => $p)
                    <div class="bg-white rounded-2xl border {{ ! empty($p['popular']) ? 'border-brand-500 ring-2 ring-brand-100' : 'border-slate-200' }} shadow-sm p-6 flex flex-col">
                        <div class="font-bold text-lg">{{ $p['name'] }}</div>
                        <div class="text-sm text-slate-500">{{ $p['tagline'] }}</div>
                        @foreach ($offered as $ck => $c)
                            @php $price = Billing::price($key, $ck); $total = $price + Billing::gst($price); $save = Billing::price($key, 'monthly') * $c['months'] - $price; @endphp
                            <div class="price mt-4" data-cycle="{{ $ck }}">
                                <div class="text-3xl font-bold text-slate-900">₹{{ Num::indian(Billing::perMonth($key, $ck)) }}<span class="text-sm font-normal text-slate-500">/month</span></div>
                                <div class="text-xs text-slate-500 mt-1">₹{{ Num::indian($price) }} + {{ config('billing.gst_rate') }}% GST = <b>₹{{ number_format($total, 2) }}</b> {{ CardBilling::autoDebit($key, $ck) ? 'every' : 'for' }} {{ CardBilling::autoDebit($key, $ck) || $c['months'] !== 12 ? '' : '1 ' }}{{ CardSubscription::period($c['months']) }}</div>
                                @if ($save > 0)<div class="text-xs font-semibold text-emerald-700 mt-1">You save ₹{{ Num::indian($save) }}</div>@endif
                                <div class="text-xs font-semibold text-brand-700 mt-1">{{ CardBilling::autoDebit($key, $ck) ? ($trialOffer ? $rules['days'].' days free, then auto-debit' : 'Auto-debit') : ($trialOffer ? 'Pay now, '.$rules['refund_days'].'-day money back' : 'Pay now, no auto-debit') }}</div>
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
                        <button name="plan" value="{{ $key }}" class="w-full rounded-xl px-4 py-2.5 text-sm font-semibold {{ ! empty($p['popular']) ? 'bg-brand-600 hover:bg-brand-700 text-white' : 'bg-white border border-slate-300 hover:border-brand-400 text-slate-700' }}">@foreach ($offered as $ck => $c)<span class="price" data-cycle="{{ $ck }}">{{ match (true) { ! CardBilling::autoDebit($key, $ck) => 'Pay now for '.$p['name'], $trialOffer => 'Start free trial', $later !== null => 'Choose '.$p['name'], default => 'Pay and start '.$p['name'] } }}</span>@endforeach</button>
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
                <label class="flex gap-3 items-start"><input type="checkbox" name="agree" value="1" required class="mt-1">
                    <span>I agree to pay the amount shown. Auto-debit plans are debited again each time the period ends, until I cancel. Plans marked “Pay now” are paid once.
                        @if ($rules['min_months'] > 0 && $offered->has('monthly')) <span class="monthly-only">Paying by the month has a minimum of <b>{{ $rules['min_months'] }} monthly payments</b>.</span>@endif
                        @if ($trialOffer) If I cancel during the free trial, nothing is charged for the plan.@endif</span>
                </label>
            </div>
        </form>
    @endif
@endif
