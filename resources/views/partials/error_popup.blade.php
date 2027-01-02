{{-- Errors open in a popup on the page the person was on. --}}
@php $popupErrors = session('error_popup') ? [session('error_popup')] : $errors->all(); @endphp
@if ($popupErrors)
<dialog id="error-popup" aria-labelledby="error-popup-title" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl p-6 shadow-xl text-slate-800 backdrop:bg-slate-900/50">
    <h2 id="error-popup-title" class="text-xl font-bold text-slate-900">{{ count($popupErrors) > 1 ? 'Please check these' : 'Please check this' }}</h2>
    <div class="mt-3 space-y-2 text-sm text-slate-700">@foreach ($popupErrors as $error)<p>{{ $error }}</p>@endforeach</div>
    <form method="dialog"><button class="mt-5 w-full rounded-xl px-4 py-3 text-sm font-semibold bg-brand-600 hover:bg-brand-700 text-white">OK</button></form>
</dialog>
<script>document.getElementById('error-popup').showModal();</script>
@endif
