{{-- New sign-ups who have not picked a plan yet: opens 5 seconds after the page loads, once per browser session.
     First only an "Add card" button, then one sheet with the plans, their billing periods and prices. --}}
@php
    use App\Models\CardSubscription;
    use App\Services\Billing\Billing;
    use App\Services\Billing\CardBilling;
    use App\Support\Num;
    $trial = config('billing.card_trial');
@endphp
<dialog id="plan-popup" aria-labelledby="plan-popup-title" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl p-6 shadow-xl text-slate-800 backdrop:bg-slate-900/50">
    <div data-step="start">
        <span class="w-12 h-12 rounded-full bg-brand-50 text-brand-600 grid place-items-center"><x-icon name="card" class="w-6 h-6" /></span>
        <h2 id="plan-popup-title" class="text-xl font-bold text-slate-900 mt-4">Add your card and use your {{ $trial['days'] }}-day free trial</h2>
        <p class="text-sm text-slate-600 mt-2">Send {{ $trial['messages'] }} messages free for {{ $trial['days'] }} days. You choose your plan and see its price in the next step.</p>
        <button type="button" data-next class="mt-5 w-full rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white">Add card</button>
        <button type="button" data-close class="mt-2 w-full rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100">Later</button>
    </div>
    <div data-step="sheet" hidden>
        <div class="flex items-start gap-3">
            <h2 class="flex-1 text-xl font-bold text-slate-900">Choose your plan</h2>
            <button type="button" data-close aria-label="Close" class="-mt-1 -mr-2 w-9 h-9 rounded-lg text-2xl leading-none text-slate-500 hover:bg-slate-100">×</button>
        </div>
        <div class="mt-4 grid grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1">
            @foreach (config('billing.plans') as $key => $p)
                <button type="button" data-plan="{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" class="rounded-lg px-2 py-2 text-sm font-semibold text-slate-600 aria-pressed:bg-white aria-pressed:text-brand-700 aria-pressed:shadow-sm">{{ $p['name'] }}</button>
            @endforeach
        </div>
    @foreach (config('billing.plans') as $key => $p)
        <form method="POST" action="{{ route('subscription.card.start') }}" data-sheet="{{ $key }}" @if (! $loop->first) hidden @endif>
            @csrf
            <input type="hidden" name="plan" value="{{ $key }}">
            <p class="text-sm text-slate-500 mt-3">{{ $p['tagline'] }}{{ ! empty($p['crm']) ? ', with CRM' : '' }}</p>
            <div class="mt-3 space-y-2">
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
    </div>
</dialog>
<script>
(() => {
    const popup = document.getElementById('plan-popup'), key = 'add-card-popup-{{ $currentWorkspace->id }}';
    const show = step => popup.querySelectorAll('[data-step]').forEach(el => el.hidden = el.dataset.step !== step);
    const pick = plan => {
        popup.querySelectorAll('[data-plan]').forEach(el => el.setAttribute('aria-pressed', el.dataset.plan === plan));
        popup.querySelectorAll('[data-sheet]').forEach(el => el.hidden = el.dataset.sheet !== plan);
    };
    const terms = form => {
        const cycle = form.querySelector('[name=cycle]:checked'), auto = cycle.dataset.auto === '1';
        const on = { auto, once: !auto, monthly: cycle.value === 'monthly' };
        form.querySelectorAll('[data-when]').forEach(el => el.hidden = !on[el.dataset.when]);
    };
    popup.querySelector('[data-next]').addEventListener('click', () => show('sheet'));
    popup.querySelectorAll('[data-plan]').forEach(el => el.addEventListener('click', () => pick(el.dataset.plan)));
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
