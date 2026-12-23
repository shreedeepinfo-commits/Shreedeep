{{-- New sign-ups who have not picked a plan yet: opens 5 seconds after the page loads, once per browser session. --}}
@php
    $trial = config('billing.card_trial');
    $onPlans = request()->routeIs('subscription.index');
@endphp
<dialog id="plan-popup" aria-labelledby="plan-popup-title" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl p-6 shadow-xl text-slate-800 backdrop:bg-slate-900/50">
    <h2 id="plan-popup-title" class="text-xl font-bold text-slate-900">Choose your plan and use your {{ $trial['days'] }}-day free trial</h2>
    <p class="text-sm text-slate-600 mt-2">Add your card and send {{ $trial['messages'] }} messages free for {{ $trial['days'] }} days. Cancel before the trial ends and you pay nothing for the plan.</p>
    <ul class="mt-4 rounded-xl border border-slate-200 divide-y divide-slate-100 text-sm">
        @foreach (config('billing.plans') as $key => $p)
            <li class="flex justify-between px-4 py-2.5"><span class="font-semibold">{{ $p['name'] }}</span><span>₹{{ \App\Support\Num::indian(\App\Services\Billing\Billing::price($key, 'monthly')) }}/month + GST</span></li>
        @endforeach
    </ul>
    <p class="text-xs text-slate-500 mt-2">Pay for a longer period and the monthly price is lower. Plans marked “Pay now” are paid at once, with {{ $trial['refund_days'] }}-day money back.</p>
    <a href="{{ $onPlans ? '#plans' : route('subscription.index').'#plans' }}" data-close class="mt-5 block text-center rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white">Choose your plan</a>
    <button type="button" data-close class="mt-2 w-full rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100">Later</button>
</dialog>
<script>
(() => {
    const popup = document.getElementById('plan-popup'), key = 'plan-popup-{{ $currentWorkspace->id }}';
    const seen = () => { try { return sessionStorage.getItem(key); } catch { return null; } };
    const remember = () => { try { sessionStorage.setItem(key, '1'); } catch {} };
    if (seen()) return;
    // Someone already filling in a form is not interrupted.
    let busy = false;
    document.querySelector('main').addEventListener('input', () => busy = true, { once: true });
    document.querySelector('main').addEventListener('submit', () => busy = true, { once: true });
    popup.querySelectorAll('[data-close]').forEach(el => el.addEventListener('click', () => popup.close()));
    setTimeout(() => { if (!busy) { remember(); popup.showModal(); } }, 5000);
})();
</script>
