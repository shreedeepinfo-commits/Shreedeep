@extends('layouts.app', ['title' => $form->name])
@php [$badge, $badgeClass] = $form->badge(); @endphp

@section('content')
<x-page-header :title="$form->name" subtitle="Answers your customers sent with this form.">
    <x-btn :href="route('wa-forms.index')" variant="outline">← All forms</x-btn>
    @if ($responses->total())<x-btn :href="route('wa-forms.export', $form)" variant="outline" icon="download">Download CSV</x-btn>@endif
    <x-btn :href="route('wa-forms.edit', $form)" icon="pencil">Edit</x-btn>
</x-page-header>

<div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 mb-6 flex flex-wrap items-center gap-4">
    <span class="text-xs font-semibold px-2.5 py-1 rounded-full {{ $badgeClass }}">{{ $badge }}</span>
    <div class="text-sm text-slate-600 flex-1 min-w-[14rem]">
        @if ($form->status === 'blocked')
            Meta has blocked this form. Open WhatsApp Manager to see why.
        @elseif ($form->isSendable())
            To send it, open a chat in <a href="{{ route('inbox.index') }}" class="font-semibold text-brand-700 underline">Live Chat</a> and tap the form button next to the message box.
        @elseif ($form->isDraft())
            Publish this form before you can send it.
        @else
            This form is stopped. Customers can no longer open it. Duplicate it to use it again.
        @endif
    </div>
    @if ($form->meta_flow_id)
        <form method="POST" action="{{ route('wa-forms.refresh', $form) }}">@csrf<x-btn variant="outline" icon="refresh">Check status</x-btn></form>
    @endif
    <form method="POST" action="{{ route('wa-forms.duplicate', $form) }}">@csrf<x-btn variant="outline">Duplicate</x-btn></form>
    @if ($form->isSendable())
        <form method="POST" action="{{ route('wa-forms.stop', $form) }}" onsubmit="return confirm('Stop this form? Customers will not be able to open it, and this cannot be undone.')">@csrf<x-btn variant="danger" icon="pause">Stop</x-btn></form>
    @endif
</div>

@if ($responses->isEmpty())
    <div class="bg-white rounded-2xl border border-slate-200 p-12 text-center">
        <div class="w-14 h-14 mx-auto rounded-2xl bg-brand-50 text-brand-600 grid place-items-center"><x-icon name="form" class="w-7 h-7" /></div>
        <div class="font-semibold mt-4">No answers yet</div>
        <p class="text-sm text-slate-500 mt-1">They appear here as soon as a customer submits the form.</p>
    </div>
@else
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs text-slate-500">
                <tr>
                    <th class="px-4 py-3 font-semibold whitespace-nowrap">Customer</th>
                    @foreach ($form->questions as $q)<th class="px-4 py-3 font-semibold min-w-[9rem]">{{ $q['label'] }}</th>@endforeach
                    <th class="px-4 py-3 font-semibold whitespace-nowrap">Received</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($responses as $r)
                    <tr class="align-top hover:bg-slate-50">
                        <td class="px-4 py-3 whitespace-nowrap">
                            @if ($r->contact)<a href="{{ route('inbox.show', $r->contact) }}" class="font-semibold text-brand-700 hover:underline">{{ $r->contact->name ?: 'Unknown' }}</a>@endif
                            <div class="text-xs text-slate-500">+{{ $r->phone }}</div>
                        </td>
                        @foreach ($form->questions as $i => $q)<td class="px-4 py-3 break-words max-w-xs whitespace-pre-line">{{ $r->answer($i) !== '' ? $r->answer($i) : '—' }}</td>@endforeach
                        <td class="px-4 py-3 text-slate-500 whitespace-nowrap">{{ $r->created_at->format('d M, h:i A') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $responses->links() }}</div>
@endif
@endsection
