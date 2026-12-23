{{-- New sign-ups who have not picked a plan yet: opens 5 seconds after the page loads, once per browser session.
     First only the plans, then the billing periods and prices of the plan that was clicked. --}}
@php
    use App\Models\CardSubscription;
    use App\Services\Billing\Billing;
    use App\Services\Billing\CardBilling;
    use App\Support\Num;
    $trial = config('billing.card_trial');
@endphp
<dialog id="plan-popup" aria-labelledby="plan-popup-title" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl p-6 shadow-xl text-slate-800 backdrop:bg-slate-900/50">
    <div data-step="plans">
        <h2 id="plan-popup-title" class="text-xl font-bold text-slate-900">Choose your plan and use your {{ $trial['days'] }}-day free trial</h2>
        <p class="text-sm text-slate-600 mt-2">Send {{ $trial['messages'] }} messages free for {{ $trial['days'] }} days. Click a plan to see its prices.</p>
        <div class="mt-4 space-y-2">
            @foreach (config('billing.plans') as $key => $p)
                <button type="button" data-plan="{{ $key }}" class="w-full flex items-center gap-3 text-left rounded-xl border border-slate-200 hover:border-brand-500 hover:bg-brand-50 px-4 py-3">
                    <span class="flex-1"><span class="block font-semibold text-slate-900">{{ $p['name'] }}</span><span class="block text-sm text-slate-500">{{ $p['tagline'] }}</span></span>
                    <span aria-hidden="true" class="text-xl text-slate-400">›</span>
                </button>
            @endforeach
        </div>
        <button type="button" data-close class="mt-3 w-full rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100">Later</button>
    </div>
    @foreach (config('billing.plans') as $key => $p)
        <form method="POST" action="{{ route('subscription.card.start') }}" data-step="{{ $key }}" hidden>
            @csrf
            <input type="hidden" name="plan" value="{{ $key }}">
            <button type="button" data-back class="text-sm font-semibold text-brand-700 hover:underline">‹ All plans</button>
            <h2 class="text-xl font-bold text-slate-900 mt-2">{{ $p['name'] }}: how do you want to pay?</h2>
            <div class="mt-4 space-y-2">
                @foreach (config('billing.cycles') as $ck => $c)
                    @php $price = Billing::price($key, $ck); $auto = CardBilling::autoDebit($key, $ck); @endphp
                    <label class="flex items-center gap-3 rounded-xl border border-slate-200 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50 px-4 py-2.5 cursor-pointer">
                        <input type="radio" name="cycle" value="{{ $ck }}" data-auto="{{ (int) $auto }}" @checked($loop->first)>
                        <span class="flex-1"><span class="block text-sm font-semibold">{{ $c['months'] === 1 || $c['months'] === 12 ? '1 ' : '' }}{{ CardSubscription::period($c['months']) }}</span><span class="block text-xs text-slate-500">{{ $auto ? $trial['days'].' days free, then auto-debit' : 'Pay now, '.$trial['refund_days'].'-day money back' }}</span></span>
                        <span class="text-right"><span class="block text-sm font-semibold">₹{{ Num::indian(Billing::perMonth($key, $ck)) }}/month</span><span class="block text-xs text-slate-500">₹{{ number_format($price + Billing::gst($price), 2) }} with GST</span></span>
                    </label>
                @endforeach
            </div>
            @if (! $currentWorkspace->billing_state)
                <label class="block mt-4 text-sm"><span class="font-medium">Your state (for the GST invoice)</span>
                    <select name="billing_state" required class="mt-1.5 w-full border border-slate-200 rounded-xl px-3 py-2.5">
                        <option value="">Choose…</option>
                        @foreach (config('billing.states') as $st)<option>{{ $st }}</option>@endforeach
                    </select>
                </label>
            @endif
            <label class="mt-4 flex gap-3 items-start text-sm"><input type="checkbox" name="agree" value="1" required class="mt-1">
                <span><span data-when="auto">I agree that this amount is debited from my card after the trial and again each time the period ends, until I cancel. If I cancel during the free trial, nothing is charged for the plan.@if ($trial['min_months'] > 0)<span data-when="monthly"> Paying by the month has a minimum of <b>{{ $trial['min_months'] }} monthly payments</b>.</span>@endif</span><span data-when="once" hidden>I agree to pay this amount now. I can cancel within {{ $trial['refund_days'] }} days for a full refund.</span></span>
            </label>
            <button class="mt-4 w-full rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white"><span data-when="auto">Add card and start free trial</span><span data-when="once" hidden>Pay now</span></button>
        </form>
    @endforeach
</dialog>
<script>
(() => {
    const popup = document.getElementById('plan-popup'), key = 'plan-popup-{{ $currentWorkspace->id }}';
    const show = step => { popup.querySelectorAll('[data-step]').forEach(el => el.hidden = el.dataset.step !== step); popup.scrollTop = 0; };
    const terms = form => {
        const cycle = form.querySelector('[name=cycle]:checked'), auto = cycle.dataset.auto === '1';
        const on = { auto, once: !auto, monthly: cycle.value === 'monthly' };
        form.querySelectorAll('[data-when]').forEach(el => el.hidden = !on[el.dataset.when]);
    };
    popup.querySelectorAll('[data-plan]').forEach(el => el.addEventListener('click', () => show(el.dataset.plan)));
    popup.querySelectorAll('[data-back]').forEach(el => el.addEventListener('click', () => show('plans')));
    popup.querySelectorAll('[data-close]').forEach(el => el.addEventListener('click', () => popup.close()));
    popup.querySelectorAll('form').forEach(form => { form.addEventListener('change', () => terms(form)); terms(form); });

    try { if (sessionStorage.getItem(key)) return; } catch {}
    // Someone already filling in a form is not interrupted.
    let busy = false;
    ['input', 'submit'].forEach(e => document.querySelector('main').addEventListener(e, () => busy = true, { once: true }));
    setTimeout(() => {
        if (busy) return;
        try { sessionStorage.setItem(key, '1'); } catch {}
        popup.showModal();
    }, 5000);
})();
</script>
