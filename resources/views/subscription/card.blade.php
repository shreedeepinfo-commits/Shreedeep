@extends('layouts.app', ['title' => 'Add your card'])

@section('content')
<div class="max-w-lg mx-auto bg-white rounded-2xl border border-slate-200 shadow-sm p-8 mt-6">
    <div class="text-center">
        <span class="w-14 h-14 mx-auto rounded-2xl bg-brand-50 text-brand-600 grid place-items-center"><x-icon name="card" class="w-7 h-7" /></span>
        <div class="font-bold text-xl mt-4">{{ $sub->planName() }} · {{ Str::ucfirst($sub->months() === 1 ? 'monthly' : $sub->every()) }}</div>
    </div>
    <dl class="mt-6 text-sm space-y-2">
        <div class="flex justify-between"><dt>Plan charge today</dt><dd class="font-semibold">₹{{ $sub->starts_at->isFuture() ? '0' : number_format($sub->total, 2) }}</dd></div>
        <div class="flex justify-between"><dt>{{ $sub->starts_at->isFuture() ? 'First debit on '.$sub->starts_at->format('d M Y') : 'Then every '.$sub->every() }}</dt><dd class="font-semibold">₹{{ number_format($sub->total, 2) }}</dd></div>
        <div class="text-xs text-slate-500">₹{{ number_format($sub->amount, 2) }} + GST ₹{{ number_format($sub->tax, 2) }}, debited every {{ $sub->every() }} until you cancel.@if ($sub->starts_at->isFuture()) Your bank may show a small card check, which is refunded automatically.@endif</div>
    </dl>
    <button id="pay" class="mt-6 w-full rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white shadow-sm shadow-brand-600/30">{{ $sub->is_trial ? 'Add card and start trial' : ($sub->starts_at->isFuture() ? 'Approve with card' : 'Pay with card') }}</button>
    <a href="{{ route('subscription.index') }}" class="block mt-3 text-sm text-slate-500 hover:text-brand-700 text-center">Back</a>
    <p class="text-xs text-slate-500 mt-4 text-center">Secure card page by Razorpay. Your card number is never stored in this panel.</p>
</div>
<form id="done" method="POST" action="{{ route('subscription.card.callback', $sub) }}">
    @csrf
    <input type="hidden" name="razorpay_payment_id"><input type="hidden" name="razorpay_signature">
</form>
@endsection

@push('scripts')
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
    const rzp = new Razorpay({
        key: @json(config('billing.razorpay.key_id')),
        subscription_id: @json($sub->gateway_id),
        name: @json(config('billing.seller.name')),
        description: @json($sub->planName().' plan, every '.$sub->every()),
        prefill: { name: @json($workspace->billing_name ?: $workspace->name), email: @json($workspace->billing_email ?: auth()->user()->email), contact: @json($workspace->billing_phone) },
        theme: { color: '#0B4E99' },
        handler: r => {
            const f = document.getElementById('done');
            ['razorpay_payment_id', 'razorpay_signature'].forEach(k => f.elements[k].value = r[k]);
            f.submit();
        },
    });
    document.getElementById('pay').addEventListener('click', () => rzp.open());
    rzp.open();
</script>
@endpush
