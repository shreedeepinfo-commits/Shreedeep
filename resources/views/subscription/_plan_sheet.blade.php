{{-- One sheet to pick a plan and a billing period. Opened by any [data-open-plan] button.
     New sign-ups without a card also get it as a popup, 5 seconds after the page loads, once per browser session. --}}
@php
    use App\Models\CardSubscription;
    use App\Services\Billing\Billing;
    use App\Services\Billing\CardBilling;
    use App\Support\Num;
    $ws = $currentWorkspace;
    $rules = config('billing.card_trial');
    $plans = config('billing.plans');
    $offered = collect(config('billing.cycles'))->only(CardBilling::cyclesFor($ws));
    $chosen = $offered->keys()->first(); // the shortest period: starts with the free trial
    $trialOffer = CardBilling::trialAvailable($ws);
    $later = ! $trialOffer && $ws->hasActivePlan() ? $ws->plan_ends_at : null; // the new period waits for the paid time to end
    $popup = $ws->needsFirstCard() && ! session('impersonator_id');
    $period = fn ($c) => (in_array($c['months'], [1, 12], true) ? '1 ' : '').CardSubscription::period($c['months']);
    $trialPeriods = fn ($plan) => $offered->filter(fn ($c, $ck) => CardBilling::autoDebit($plan, $ck))->map($period);
@endphp
<dialog id="plan-sheet" aria-labelledby="plan-sheet-title" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl p-6 shadow-xl text-slate-800 backdrop:bg-slate-900/50">
    @if ($popup)
        <div data-step="start" hidden>
            <span class="w-12 h-12 rounded-full bg-brand-50 text-brand-600 grid place-items-center"><x-icon name="card" class="w-6 h-6" /></span>
            <h2 class="text-xl font-bold text-slate-900 mt-4">Add your card or UPI and use your {{ $rules['days'] }}-day free trial</h2>
            <p class="text-sm text-slate-600 mt-2">Send {{ $rules['messages'] }} messages free for {{ $rules['days'] }} days. You choose your plan and see its price in the next step.</p>
            <button type="button" data-next class="mt-5 w-full rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white">Add card or UPI</button>
            <button type="button" data-close class="mt-2 w-full rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100">Later</button>
        </div>
    @endif
    <div data-step="sheet">
        <div class="flex items-start gap-3">
            <h2 id="plan-sheet-title" class="flex-1 text-xl font-bold text-slate-900">Choose your plan</h2>
            <button type="button" data-close aria-label="Close" class="-mt-1 -mr-2 w-9 h-9 rounded-lg text-2xl leading-none text-slate-500 hover:bg-slate-100">×</button>
        </div>
        <div class="mt-4 grid grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1">
            @foreach ($plans as $key => $p)
                <button type="button" data-plan="{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" class="rounded-lg px-2 py-2 text-sm font-semibold text-slate-600 aria-pressed:bg-white aria-pressed:text-brand-700 aria-pressed:shadow-sm">{{ $p['name'] }}</button>
            @endforeach
        </div>
        @foreach ($plans as $key => $p)
            <form method="POST" action="{{ route('subscription.card.start') }}" data-sheet="{{ $key }}" @if (! $loop->first) hidden @endif>
                @csrf
                <input type="hidden" name="plan" value="{{ $key }}">
                <p class="text-sm text-slate-500 mt-3">{{ $p['tagline'] }}{{ ! empty($p['crm']) ? ', with CRM' : '' }}</p>
                <div class="mt-3 space-y-2">
                    @foreach ($offered as $ck => $c)
                        @php
                            $price = Billing::price($key, $ck); $total = number_format($price + Billing::gst($price), 2);
                            $auto = CardBilling::autoDebit($key, $ck);
                            $save = Billing::price($key, 'monthly') * $c['months'] - $price;
                            $how = match (true) {
                                $auto => $trialOffer ? $rules['days'].' days free, then auto-debit' : 'Auto-debit',
                                default => $trialOffer ? 'Pay now, '.$rules['refund_days'].'-day money back' : 'Pay now, no auto-debit',
                            };
                            $button = match (true) {
                                ! $auto => "Pay ₹{$total} now",
                                $trialOffer => 'Start free trial',
                                $later !== null => 'Choose '.$p['name'],
                                default => 'Pay and start '.$p['name'],
                            };
                        @endphp
                        <label class="flex items-center gap-3 rounded-xl border border-slate-200 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50 px-4 py-2.5 cursor-pointer">
                            <input type="radio" name="cycle" value="{{ $ck }}" data-auto="{{ (int) $auto }}" data-button="{{ $button }}" @checked($ck === $chosen)>
                            <span class="flex-1"><span class="block text-sm font-semibold">{{ $period($c) }}@if ($save > 0) <span class="whitespace-nowrap text-xs text-emerald-700">Save ₹{{ Num::indian($save) }}</span>@endif</span><span class="block text-xs text-slate-500">{{ $how }}</span></span>
                            <span class="text-right"><span class="block text-sm font-semibold">₹{{ Num::indian(Billing::perMonth($key, $ck)) }}/month</span><span class="block text-xs text-slate-500">₹{{ $total }} with GST</span></span>
                        </label>
                    @endforeach
                </div>
                @if ($trialOffer && $trialPeriods($key)->isNotEmpty())
                    <p data-when="once" class="mt-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-2.5 text-sm">This period is paid today. Want {{ $rules['days'] }} days free first? Choose {{ $trialPeriods($key)->join(', ', ' or ') }}.</p>
                @endif
                @if (config('billing.auto_invoice') && ! $ws->billing_state)
                    <label class="block mt-4 text-sm"><span class="font-medium">Your state (for the GST invoice)</span>
                        <select name="billing_state" required class="mt-1.5 w-full border border-slate-200 rounded-xl px-3 py-2.5">
                            <option value="">Choose…</option>
                            @foreach (config('billing.states') as $st)<option @selected(old('billing_state') === $st)>{{ $st }}</option>@endforeach
                        </select>
                    </label>
                @endif
                <label class="mt-4 flex gap-3 items-start text-sm"><input type="checkbox" name="agree" value="1" required class="mt-1">
                    <span>
                        <span data-when="auto">I agree that this amount is debited from my card or UPI {{ match (true) { $trialOffer => 'after the trial', $later !== null => 'on '.$later->format('d M Y'), default => 'today' } }} and again each time the period ends, until I cancel.@if ($trialOffer) If I cancel during the free trial, nothing is charged for the plan.@endif</span>
                        @if ($rules['min_months'] > 0 && $offered->has('monthly'))<span data-when="monthly">Paying by the month has a minimum of <b>{{ $rules['min_months'] }} monthly payments</b>.</span>@endif
                        <span data-when="once">I agree to pay this amount now. It is paid once, without auto-debit.@if ($trialOffer) I can cancel within {{ $rules['refund_days'] }} days for a full refund.@endif</span>
                    </span>
                </label>
                <button data-pay class="mt-4 w-full rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white">Continue</button>
            </form>
        @endforeach
    </div>
</dialog>
<script>
(() => {
    const sheet = document.getElementById('plan-sheet');
    const show = step => sheet.querySelectorAll('[data-step]').forEach(el => el.hidden = el.dataset.step !== step);
    const pick = plan => {
        sheet.querySelectorAll('[data-plan]').forEach(el => el.setAttribute('aria-pressed', el.dataset.plan === plan));
        sheet.querySelectorAll('[data-sheet]').forEach(el => el.hidden = el.dataset.sheet !== plan);
    };
    const update = form => {
        const cycle = form.querySelector('[name=cycle]:checked'), auto = cycle.dataset.auto === '1';
        const on = { auto, once: !auto, monthly: cycle.value === 'monthly' };
        form.querySelectorAll('[data-when]').forEach(el => el.hidden = !on[el.dataset.when]);
        form.querySelector('[data-pay]').textContent = cycle.dataset.button;
    };
    sheet.querySelectorAll('[data-plan]').forEach(el => el.addEventListener('click', () => pick(el.dataset.plan)));
    sheet.querySelectorAll('[data-close]').forEach(el => el.addEventListener('click', () => sheet.close()));
    sheet.querySelectorAll('form').forEach(form => { form.addEventListener('change', () => update(form)); update(form); });
    document.querySelectorAll('[data-open-plan]').forEach(el => el.addEventListener('click', () => { pick(el.dataset.openPlan); show('sheet'); sheet.showModal(); }));
    @if ($popup)

    sheet.querySelector('[data-next]').addEventListener('click', () => show('sheet'));
    const key = 'add-card-popup-{{ $ws->id }}';
    try { if (sessionStorage.getItem(key)) return; } catch {}
    // Someone already filling in a form or looking at the sheet is not interrupted.
    let busy = false;
    ['input', 'submit'].forEach(e => document.querySelector('main').addEventListener(e, () => busy = true, { once: true }));
    document.querySelectorAll('[data-open-plan]').forEach(el => el.addEventListener('click', () => busy = true));
    setTimeout(() => {
        if (busy || document.querySelector('dialog[open]')) return;
        try { sessionStorage.setItem(key, '1'); } catch {}
        show('start');
        sheet.showModal();
    }, 5000);
    @endif
})();
</script>
