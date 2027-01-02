@extends('layouts.app', ['title' => 'WhatsApp Profile'])

@php
    $input = 'mt-1.5 w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-100 outline-none';
@endphp

@section('content')
<x-page-header title="WhatsApp Profile" subtitle="What customers see when they open your number on WhatsApp.">
    @if ($accounts->count() > 1)
        <select onchange="window.location = this.value" aria-label="WhatsApp number" class="text-sm bg-white border border-slate-300 rounded-xl px-3 py-2.5">
            @foreach ($accounts as $a)<option value="{{ route('wa-profile.edit', $a) }}" @selected($a->is($account))>{{ $a->label() }}</option>@endforeach
        </select>
    @endif
</x-page-header>

@if ($inApp)
    <div class="bg-white rounded-2xl border border-slate-200 p-8 max-w-2xl">
        <div class="w-12 h-12 rounded-2xl bg-brand-50 text-brand-600 grid place-items-center"><x-icon name="phone" class="w-6 h-6" /></div>
        <h2 class="font-semibold text-lg mt-4">Edit this profile in the WhatsApp Business app</h2>
        <p class="text-sm text-slate-600 mt-2">{{ $account->label() }} is also used in the WhatsApp Business app on your phone. For such numbers Meta allows profile changes only in the app.</p>
        <p class="text-sm text-slate-600 mt-2">On your phone open <b>WhatsApp Business &gt; Settings</b> and tap your business name. There you can change the photo, cover photo, description, address and website.</p>
    </div>
@elseif (! $profile)
    <div class="bg-white rounded-2xl border border-slate-200 p-8 max-w-2xl">
        <div class="w-12 h-12 rounded-2xl bg-red-50 text-red-600 grid place-items-center"><x-icon name="alert" class="w-6 h-6" /></div>
        <h2 class="font-semibold text-lg mt-4">Could not load the profile from WhatsApp</h2>
        <p class="text-sm text-slate-600 mt-2">{{ $loadError }}</p>
        <x-btn :href="route('wa-profile.edit', $account)" icon="refresh" class="mt-5">Try again</x-btn>
    </div>
@else
@php
    $value = fn (string $field) => old($field, $profile[$field]);
    $sites = array_pad(array_values((array) old('websites', $profile['websites'])), 2, '');
@endphp
<div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_340px] gap-6 items-start">
    <div class="space-y-6 min-w-0">
        <form id="profile-form" method="POST" action="{{ route('wa-profile.update', $account) }}" enctype="multipart/form-data" class="bg-white rounded-2xl border border-slate-200 p-6">
            @csrf @method('PUT')
            <div class="flex flex-wrap items-center gap-5 pb-6 border-b border-slate-100">
                <div class="w-24 h-24 rounded-full overflow-hidden ring-1 ring-slate-200 bg-slate-100 text-slate-400 grid place-items-center shrink-0">
                    <img data-photo src="{{ $profile['photo'] }}" alt="Profile photo" class="w-full h-full object-cover {{ $profile['photo'] ? '' : 'hidden' }}">
                    <span data-no-photo class="{{ $profile['photo'] ? 'hidden' : '' }}"><x-icon name="user" class="w-10 h-10" /></span>
                </div>
                <div class="min-w-0">
                    <div class="font-semibold">Profile photo (DP)</div>
                    <p class="text-xs text-slate-500 mt-1">JPG or PNG. Best is a square image of 640 x 640 pixels.</p>
                    <div class="flex flex-wrap items-center gap-3 mt-3">
                        <label class="inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold bg-white border border-slate-300 hover:border-brand-400 hover:text-brand-700 cursor-pointer focus-within:ring-2 focus-within:ring-brand-100">
                            <x-icon name="upload" class="w-4 h-4" /> Choose photo
                            <input id="photo" type="file" name="photo" accept="image/jpeg,image/png" class="sr-only">
                        </label>
                        <div id="photo-fit" class="hidden text-sm rounded-xl border border-slate-300 overflow-hidden">
                            <button type="button" data-fit="fill" class="px-3 py-2.5">Fill circle</button><button type="button" data-fit="whole" class="px-3 py-2.5 border-l border-slate-300">Show whole image</button>
                        </div>
                    </div>
                    <p id="photo-error" role="alert" class="hidden text-sm text-red-700 mt-2"></p>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-5 pt-6">
                <label class="block md:col-span-2 text-sm font-medium">About
                    <span class="float-right text-xs font-normal text-slate-400" data-count="about"></span>
                    <input name="about" maxlength="139" value="{{ $value('about') }}" class="{{ $input }}" placeholder="One line under your name">
                </label>
                <label class="block md:col-span-2 text-sm font-medium">Description
                    <span class="float-right text-xs font-normal text-slate-400" data-count="description"></span>
                    <textarea name="description" rows="4" maxlength="512" class="{{ $input }}" placeholder="What your business does, timings, offers">{{ $value('description') }}</textarea>
                </label>
                <label class="block text-sm font-medium">Category
                    <select name="vertical" class="{{ $input }} bg-white">
                        @if ($profile['vertical'] === '')<option value="">Choose a category</option>@endif
                        @foreach ($categories as $key => $label)<option value="{{ $key }}" @selected($value('vertical') === $key)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label class="block text-sm font-medium">Email
                    <input type="email" name="email" maxlength="128" value="{{ $value('email') }}" class="{{ $input }}" placeholder="hello@example.com">
                </label>
                <label class="block md:col-span-2 text-sm font-medium">Address
                    <input name="address" maxlength="256" value="{{ $value('address') }}" class="{{ $input }}" placeholder="Shop, street, city, PIN code">
                </label>
                @foreach ($sites as $i => $site)
                    <label class="block text-sm font-medium">{{ $i === 0 ? 'Website' : 'Second website or social link' }}
                        <input name="websites[]" maxlength="256" value="{{ $site }}" class="{{ $input }}" placeholder="https://example.com" inputmode="url">
                    </label>
                @endforeach
            </div>
            <div class="flex justify-end mt-6"><x-btn id="save-profile" icon="check">Save on WhatsApp</x-btn></div>
        </form>

        <section class="bg-white rounded-2xl border border-slate-200 p-6">
            <h2 class="font-semibold">Display name</h2>
            <p class="text-sm text-slate-500 mt-1">Name now: <b class="text-slate-800">{{ $name['current'] ?? 'Not set' }}</b></p>

            @if ($name['state'] === 'ready')
                <form method="POST" action="{{ route('wa-profile.name.apply', $account) }}" class="mt-4 rounded-xl bg-emerald-50 border border-emerald-200 p-4">
                    @csrf
                    <div class="text-sm text-emerald-900"><b>{{ $name['new'] }}</b> is approved. Turn it on within 14 days of approval, or Meta will ask for a new review.</div>
                    <div class="flex flex-wrap items-end gap-3 mt-3">
                        <label class="text-sm font-medium">6-digit PIN (only if you set your own)
                            <input name="pin" inputmode="numeric" maxlength="6" autocomplete="off" class="{{ $input }} bg-white">
                        </label>
                        <x-btn icon="check">Use this name now</x-btn>
                    </div>
                </form>
            @elseif ($name['state'] === 'review')
                <div class="mt-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 p-4 text-sm"><b>{{ $name['new'] }}</b> is with Meta for review. Your current name stays until then. Open this page again to see the result.</div>
            @elseif ($name['state'] === 'declined')
                <div class="mt-4 rounded-xl bg-red-50 border border-red-200 text-red-800 p-4 text-sm">Meta did not approve <b>{{ $name['new'] }}</b>, or the approval expired. Use a name that matches your business and website, then send it again.</div>
            @endif

            @if (! in_array($name['state'], ['ready', 'review'], true))
                <form method="POST" action="{{ route('wa-profile.name', $account) }}" class="flex flex-wrap items-end gap-3 mt-4">
                    @csrf
                    <label class="flex-1 min-w-[14rem] text-sm font-medium">New name
                        <input name="display_name" value="{{ old('display_name') }}" minlength="3" maxlength="75" required class="{{ $input }}">
                    </label>
                    <x-btn variant="outline" icon="send">Send to Meta for review</x-btn>
                </form>
                <p class="text-xs text-slate-500 mt-3">Meta checks every new name and allows 10 changes in 30 days. If your number has the blue tick, Meta changes the name only through its support team.</p>
            @endif
        </section>
    </div>

    {{-- Live preview --}}
    <aside class="xl:sticky xl:top-28">
        <div class="text-sm font-semibold mb-3">Preview</div>
        <div class="rounded-3xl border border-slate-200 bg-white overflow-hidden shadow-sm">
            <div class="text-center px-5 pt-7 pb-5">
                <div class="w-28 h-28 mx-auto rounded-full overflow-hidden ring-1 ring-slate-200 bg-slate-100 text-slate-400 grid place-items-center">
                    <img data-photo src="{{ $profile['photo'] }}" alt="" class="w-full h-full object-cover {{ $profile['photo'] ? '' : 'hidden' }}">
                    <span data-no-photo class="{{ $profile['photo'] ? 'hidden' : '' }}"><x-icon name="user" class="w-12 h-12" /></span>
                </div>
                <div class="text-lg font-semibold mt-3 break-words">{{ $name['current'] ?? 'Your business' }}</div>
                <div class="text-sm text-slate-500">{{ $account->display_phone_number }}</div>
            </div>
            <div class="border-t-8 border-slate-100 px-5 py-4 space-y-3 text-sm break-words">
                <p data-show="description" class="whitespace-pre-line"></p>
                @foreach (['vertical' => 'cart', 'address' => 'home', 'email' => 'send', 'site0' => 'link', 'site1' => 'link'] as $key => $icon)
                    <div data-row class="flex gap-3"><x-icon :name="$icon" class="w-5 h-5 shrink-0 text-slate-400" /><span data-show="{{ $key }}" class="min-w-0 {{ in_array($key, ['email', 'site0', 'site1'], true) ? 'text-brand-600' : '' }}"></span></div>
                @endforeach
            </div>
            <div class="border-t-8 border-slate-100 px-5 py-4 text-sm break-words">
                <div class="text-xs text-slate-400 mb-1">About</div>
                <p data-show="about"></p>
            </div>
        </div>
        <p class="text-xs text-slate-500 mt-3">Meta does not offer a cover photo for numbers connected through the API.</p>
    </aside>
</div>
@endif
@endsection

@if ($profile)
@push('scripts')
<script>
(() => {
    const form = document.getElementById('profile-form');
    const sites = form.querySelectorAll('[name="websites[]"]');

    // Preview and letter counts follow the form.
    const show = (key, text) => {
        const el = document.querySelector(`[data-show="${key}"]`);
        el.textContent = text;
        (el.closest('[data-row]') || el).classList.toggle('hidden', !text);
    };
    const refresh = () => {
        ['about', 'description', 'address', 'email'].forEach((f) => show(f, form.elements[f].value.trim()));
        const category = form.elements.vertical;
        show('vertical', category.value ? category.selectedOptions[0].text : '');
        sites.forEach((s, i) => show('site' + i, s.value.trim()));
        form.querySelectorAll('[data-count]').forEach((c) => {
            const field = form.elements[c.dataset.count];
            c.textContent = `${field.value.length}/${field.maxLength}`;
        });
    };
    form.addEventListener('input', refresh);
    refresh();

    // Photo: make it a 640 x 640 square here, so WhatsApp does not cut it in an unexpected place.
    const input = document.getElementById('photo');
    const fitBox = document.getElementById('photo-fit');
    const errorBox = document.getElementById('photo-error');
    const save = document.getElementById('save-profile');
    const startPhoto = @json($profile['photo']);
    let image = null;

    const setPhoto = (src) => {
        document.querySelectorAll('[data-photo]').forEach((el) => { if (src) el.src = src; el.classList.toggle('hidden', !src); });
        document.querySelectorAll('[data-no-photo]').forEach((el) => el.classList.toggle('hidden', !!src));
    };
    const fail = (message) => {
        image = null;
        input.value = '';
        fitBox.classList.add('hidden');
        setPhoto(startPhoto);
        errorBox.textContent = message;
        errorBox.classList.remove('hidden');
    };
    const draw = (fit) => {
        const size = 640;
        const canvas = Object.assign(document.createElement('canvas'), { width: size, height: size });
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, size, size);
        const w = image.naturalWidth, h = image.naturalHeight;
        // "whole" keeps the full image inside the circle WhatsApp shows.
        const scale = fit === 'fill' ? size / Math.min(w, h) : size / Math.hypot(w, h);
        ctx.drawImage(image, (size - w * scale) / 2, (size - h * scale) / 2, w * scale, h * scale);
        fitBox.querySelectorAll('[data-fit]').forEach((b) => {
            const on = b.dataset.fit === fit;
            b.setAttribute('aria-pressed', on);
            b.classList.toggle('bg-brand-600', on);
            b.classList.toggle('text-white', on);
        });
        save.disabled = true;
        canvas.toBlob((blob) => {
            const files = new DataTransfer();
            files.items.add(new File([blob], 'profile.jpg', { type: 'image/jpeg' }));
            input.files = files.files;
            save.disabled = false;
        }, 'image/jpeg', 0.92);
        setPhoto(canvas.toDataURL('image/jpeg', 0.92));
    };
    input.addEventListener('change', () => {
        const file = input.files[0];
        errorBox.classList.add('hidden');
        if (!file) { // file picker was cancelled
            image = null;
            fitBox.classList.add('hidden');
            setPhoto(startPhoto);
            return;
        }
        const picked = new Image();
        const url = URL.createObjectURL(file);
        picked.onload = () => {
            URL.revokeObjectURL(url);
            if (Math.min(picked.naturalWidth, picked.naturalHeight) < 192) {
                fail('This photo is too small. Use at least 192 x 192 pixels.');
                return;
            }
            image = picked;
            fitBox.classList.remove('hidden');
            draw('fill');
        };
        picked.onerror = () => { URL.revokeObjectURL(url); fail('This file could not be opened. Choose a JPG or PNG photo.'); };
        picked.src = url;
    });
    fitBox.addEventListener('click', (e) => { const b = e.target.closest('[data-fit]'); if (b && image) draw(b.dataset.fit); });

    form.addEventListener('submit', () => { save.disabled = true; save.classList.add('opacity-60'); });
    window.addEventListener('pageshow', () => { save.disabled = false; save.classList.remove('opacity-60'); });
})();
</script>
@endpush
@endif
