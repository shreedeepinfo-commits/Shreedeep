@extends('layouts.app', ['title' => 'WhatsApp Flows'])

@section('content')
<x-page-header title="WhatsApp Flows" subtitle="Forms your customers fill inside WhatsApp: leads, bookings and feedback.">
    <x-btn :href="route('wa-forms.create')" icon="plus">Create form</x-btn>
</x-page-header>

<div class="grid grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
    <x-stat-card label="Total forms" :value="$stats['total']" :sub="$stats['live'].' live'" icon="form" />
    <x-stat-card label="Answers received" :value="\App\Support\Num::indian($stats['responses'])" sub="All time" icon="check" tone="green" />
    <x-stat-card label="This week" :value="\App\Support\Num::indian($stats['week'])" sub="Last 7 days" icon="calendar" tone="sky" />
    <x-stat-card label="Live forms" :value="$stats['live']" sub="Ready to send" icon="send" tone="amber" />
</div>

<section class="relative overflow-hidden rounded-3xl bg-gradient-to-r from-brand-950 via-brand-800 to-brand-600 text-white p-6 mb-6">
    <div class="absolute -right-10 -top-10 w-48 h-48 rounded-full bg-white/5"></div>
    <div class="relative flex items-center gap-4">
        <span class="w-12 h-12 rounded-2xl bg-white/10 grid place-items-center shrink-0"><x-icon name="form" class="w-6 h-6" /></span>
        <div>
            <div class="font-semibold text-lg">Start with a ready-made form</div>
            <div class="text-brand-100 text-sm">Change the questions, publish it to WhatsApp, then send it from any open chat. The answers come back here.</div>
        </div>
    </div>
    <div class="relative grid grid-cols-1 md:grid-cols-3 gap-3 mt-5">
        @foreach ($starters as $key => [$label, $desc])
            <a href="{{ route('wa-forms.create', ['starter' => $key]) }}" class="rounded-2xl bg-white/10 border border-white/10 hover:bg-white/15 p-4">
                <div class="font-semibold">{{ $label }}</div>
                <div class="text-xs text-brand-100 mt-1">{{ $desc }}</div>
                <div class="text-xs font-semibold mt-3">Use this →</div>
            </a>
        @endforeach
    </div>
</section>

@if ($forms->isEmpty())
    <div class="bg-white rounded-2xl border border-slate-200 p-12 text-center">
        <div class="w-14 h-14 mx-auto rounded-2xl bg-brand-50 text-brand-600 grid place-items-center"><x-icon name="form" class="w-7 h-7" /></div>
        <div class="font-semibold mt-4">No forms yet</div>
        <p class="text-sm text-slate-500 mt-1">Pick a ready-made form above, or create your own.</p>
    </div>
@else
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        @foreach ($forms as $f)
            @php [$badge, $badgeClass] = $f->badge(); @endphp
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5">
                <div class="flex items-start gap-3">
                    <span class="w-10 h-10 rounded-xl bg-brand-50 text-brand-600 grid place-items-center shrink-0"><x-icon name="form" class="w-5 h-5" /></span>
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2">
                            <a href="{{ $f->isDraft() ? route('wa-forms.edit', $f) : route('wa-forms.show', $f) }}" class="font-semibold text-slate-900 hover:text-brand-700 truncate">{{ $f->name }}</a>
                            <span class="text-xs font-semibold px-2 py-0.5 rounded-full whitespace-nowrap {{ $badgeClass }}">{{ $badge }}</span>
                        </div>
                        <div class="text-xs text-slate-500 mt-1">{{ count($f->questions) }} questions · {{ \App\Services\WaForms\FormDefinition::CATEGORIES[$f->category] ?? 'Form' }}</div>
                        @if ($f->last_error)<div class="text-xs text-red-600 mt-2 line-clamp-2">{{ $f->last_error }}</div>@endif
                    </div>
                    <div class="text-right shrink-0"><div class="text-lg font-bold">{{ \App\Support\Num::indian($f->responses_count) }}</div><div class="text-xs text-slate-500">answers</div></div>
                </div>
                <div class="flex flex-wrap gap-2 mt-4">
                    @unless ($f->isDraft())<x-btn :href="route('wa-forms.show', $f)" variant="outline" icon="list">Answers</x-btn>@endunless
                    <x-btn :href="route('wa-forms.edit', $f)" variant="outline" icon="pencil">Edit</x-btn>
                    <form method="POST" action="{{ route('wa-forms.duplicate', $f) }}">@csrf<x-btn variant="outline">Duplicate</x-btn></form>
                    @unless ($f->isSendable())
                        <form method="POST" action="{{ route('wa-forms.destroy', $f) }}" onsubmit="return confirm('Delete this form and all its answers?')" class="ml-auto">@csrf @method('DELETE')<x-btn variant="danger" icon="trash">Delete</x-btn></form>
                    @endunless
                </div>
            </div>
        @endforeach
    </div>
@endif
@endsection
