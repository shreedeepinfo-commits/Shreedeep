@php
    use App\Services\WaForms\FormDefinition;
    $input = 'w-full border border-slate-200 rounded-xl px-3 py-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-100 outline-none';
    $label = 'block text-sm font-medium text-slate-700 mb-1.5';
    $card = 'bg-white rounded-2xl border border-slate-200 shadow-sm p-6';
    $locked = ! $form->isDraft();
    $oldQuestions = json_decode((string) old('questions'), true);
    $questions = is_array($oldQuestions) ? $oldQuestions : $form->questions;
    $accountId = old('whatsapp_account_id', $form->whatsapp_account_id ?? ($accounts->count() === 1 ? $accounts->first()->id : null));
@endphp
@extends('layouts.app', ['title' => 'WhatsApp Flows'])

@section('content')
<x-page-header :title="$form->exists ? $form->name : 'New form'" subtitle="Your customer fills this inside WhatsApp, without opening a website.">
    <x-btn :href="route('wa-forms.index')" variant="outline">← All forms</x-btn>
</x-page-header>

@if ($locked)
    <div class="mb-6 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 text-sm">
        WhatsApp does not allow changing the questions of a published form. You can change the chat messages here. To change the questions, go back and use <b>Duplicate</b>.
    </div>
@elseif ($form->last_error && ! $errors->any())
    <div class="mb-6 rounded-xl bg-red-50 border border-red-200 text-red-800 px-4 py-3 text-sm"><b>Not published yet.</b> {{ $form->last_error }}</div>
@endif

<form id="waForm" method="POST" action="{{ $form->exists ? route('wa-forms.update', $form) : route('wa-forms.store') }}" class="grid grid-cols-1 xl:grid-cols-3 gap-6">
    @csrf
    @if ($form->exists) @method('PUT') @endif

    <div class="xl:col-span-2 space-y-6">
        @unless ($locked)
            <div class="{{ $card }} space-y-4">
                <div class="grid sm:grid-cols-2 gap-4">
                    <div><label for="name" class="{{ $label }}">Form name</label><input id="name" name="name" value="{{ old('name', $form->name) }}" required maxlength="60" class="{{ $input }}"></div>
                    <div>
                        <label for="category" class="{{ $label }}">Type</label>
                        <select id="category" name="category" class="{{ $input }}">
                            @foreach (FormDefinition::CATEGORIES as $value => $text)<option value="{{ $value }}" @selected(old('category', $form->category) === $value)>{{ $text }}</option>@endforeach
                        </select>
                    </div>
                </div>
                <div>
                    <label for="account" class="{{ $label }}">WhatsApp number</label>
                    <select id="account" name="whatsapp_account_id" class="{{ $input }}">
                        <option value="">Choose a number</option>
                        @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((int) $accountId === $a->id)>{{ $a->label() }}</option>@endforeach
                    </select>
                    @if ($accounts->isEmpty())<p class="text-xs text-amber-700 mt-1.5">You can save a draft now. <a href="{{ route('whatsapp.index') }}" class="font-semibold underline">Connect a WhatsApp number</a> to publish it.</p>@endif
                </div>
                <div><label for="intro" class="{{ $label }}">Text at the top of the form <span class="text-slate-400">(optional)</span></label><textarea id="intro" name="intro" rows="2" maxlength="1000" class="{{ $input }}">{{ old('intro', $form->intro) }}</textarea></div>
            </div>

            <div class="{{ $card }}">
                <div class="font-semibold mb-4">Questions</div>
                <div id="questions" class="space-y-3"></div>
                <button type="button" id="addQuestion" class="mt-4 inline-flex items-center gap-2 rounded-xl border border-dashed border-brand-300 text-brand-700 hover:bg-brand-50 px-4 py-2.5 text-sm font-semibold"><x-icon name="plus" class="w-4 h-4" /> Add question</button>
                <input type="hidden" name="questions" id="questionsInput">
                <div class="mt-5"><label for="submitLabel" class="{{ $label }}">Submit button</label><input id="submitLabel" name="submit_label" value="{{ old('submit_label', $form->submit_label) }}" required maxlength="35" class="{{ $input }} sm:w-72"></div>
            </div>
        @endunless

        <div class="{{ $card }} space-y-4">
            <div class="font-semibold">Chat messages</div>
            <div><label for="message" class="{{ $label }}">Message sent with the form</label><textarea id="message" name="message" rows="2" required maxlength="1024" class="{{ $input }}">{{ old('message', $form->message) }}</textarea></div>
            <div><label for="button" class="{{ $label }}">Button that opens the form</label><input id="button" name="button" value="{{ old('button', $form->button) }}" required maxlength="30" class="{{ $input }} sm:w-72"></div>
            <div>
                <label for="thankYou" class="{{ $label }}">Reply after the form is submitted <span class="text-slate-400">(optional)</span></label>
                <textarea id="thankYou" name="thank_you" rows="2" maxlength="1000" class="{{ $input }}">{{ old('thank_you', $form->thank_you) }}</textarea>
                <p class="text-xs text-slate-500 mt-1">Write <code>@{{name}}</code> for the customer's name.</p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            @if ($locked)
                <x-btn icon="check">Save</x-btn>
            @else
                <x-btn name="action" value="publish" icon="send">Save and publish</x-btn>
                <x-btn name="action" value="draft" variant="outline">Save draft</x-btn>
                <span class="text-xs text-slate-500">After publishing, the questions cannot be changed.</span>
            @endif
        </div>
    </div>

    <div>
        <div class="xl:sticky xl:top-28">
            <div class="text-sm font-semibold text-slate-500 mb-3 text-center">Preview</div>
            <x-phone-preview :name="$currentWorkspace->name">
                <div class="bg-white rounded-xl rounded-tl-sm shadow-sm text-sm overflow-hidden">
                    <div id="pvMessage" class="px-3 py-2 whitespace-pre-line break-words"></div>
                    <div id="pvButton" class="border-t border-slate-100 text-center text-[#00a5f4] font-medium py-2"></div>
                </div>
                <div class="bg-white rounded-t-2xl shadow-lg mt-3 p-4">
                    <div id="pvTitle" class="font-semibold text-center text-sm border-b border-slate-100 pb-2 mb-3 truncate"></div>
                    <div id="pvIntro" class="text-xs text-slate-600 mb-3 whitespace-pre-line break-words"></div>
                    <div id="pvQuestions" class="space-y-3"></div>
                    <div id="pvSubmit" class="mt-4 rounded-full bg-[#008069] text-white text-center text-sm font-semibold py-2"></div>
                </div>
            </x-phone-preview>
        </div>
    </div>
</form>
@endsection

@push('scripts')
<script>
(() => {
    const TYPES = @json(FormDefinition::TYPES), CHOICE = @json(FormDefinition::CHOICE_TYPES), MAX = @json(FormDefinition::MAX_QUESTIONS), locked = @json($locked);
    const fixed = @json(['name' => $form->name, 'intro' => (string) $form->intro, 'submitLabel' => $form->submit_label]);
    let questions = @json(array_values($questions)).map(q => ({ type: q.type, label: q.label || '', required: !!q.required, options: q.options || [] }));
    const $ = id => document.getElementById(id);
    const el = (tag, cls, props = {}) => Object.assign(document.createElement(tag), { className: cls || '' }, props);
    const input = 'w-full border border-slate-200 rounded-xl px-3 py-2 text-sm bg-white focus:border-brand-500 outline-none';

    function preview() {
        const value = id => $(id) ? $(id).value : fixed[id];
        $('pvMessage').textContent = value('message'); $('pvButton').textContent = value('button') || 'Open form';
        $('pvTitle').textContent = value('name') || 'Form name'; $('pvIntro').textContent = value('intro');
        $('pvSubmit').textContent = value('submitLabel') || 'Send';
        $('pvQuestions').replaceChildren(...questions.map(q => {
            const box = el('div', 'text-xs');
            box.append(el('div', 'font-medium text-slate-700 mb-1 break-words', { textContent: (q.label || 'Question') + (q.required ? '' : ' (optional)') }));
            if (CHOICE.includes(q.type)) q.options.filter(o => o.trim()).forEach(o => {
                const row = el('div', 'flex items-center gap-2 py-1 text-slate-600');
                row.append(el('span', 'w-3.5 h-3.5 shrink-0 border border-slate-400 ' + (q.type === 'choice' ? 'rounded-full' : 'rounded')), el('span', 'break-words min-w-0', { textContent: o }));
                box.append(row);
            });
            else box.append(el('div', 'border border-slate-300 rounded-lg px-2 text-slate-400 ' + (q.type === 'textarea' ? 'h-12 py-1.5' : 'py-1.5'), { textContent: q.type === 'date' ? 'DD/MM/YYYY' : '\u00a0' }));
            return box;
        }));
        if ($('questionsInput')) $('questionsInput').value = JSON.stringify(questions);
    }

    function render() {
        $('questions').replaceChildren(...questions.map((q, i) => {
            const card = el('div', 'rounded-xl border border-slate-200 bg-slate-50 p-4');
            const top = el('div', 'flex flex-wrap gap-2');
            const label = el('input', input + ' flex-1 min-w-[12rem]', { value: q.label, maxLength: 80, placeholder: 'Write your question', ariaLabel: 'Question ' + (i + 1) });
            label.oninput = () => { q.label = label.value; preview(); };
            const type = el('select', input + ' sm:!w-44', { ariaLabel: 'Answer type' });
            Object.entries(TYPES).forEach(([v, t]) => type.add(new Option(t, v, false, v === q.type)));
            type.onchange = () => { q.type = type.value; if (CHOICE.includes(q.type) && !q.options.length) q.options = ['Option 1', 'Option 2']; render(); };
            top.append(label, type); card.append(top);

            if (CHOICE.includes(q.type)) {
                const options = el('textarea', input + ' mt-2', { value: q.options.join('\n'), rows: Math.max(3, q.options.length), placeholder: 'One option per line', ariaLabel: 'Options, one per line' });
                options.oninput = () => { q.options = options.value.split('\n').map(o => o.trim()).filter(Boolean); preview(); };
                card.append(options, el('div', 'text-xs text-slate-500 mt-1', { textContent: 'One option per line, up to 30 characters each.' }));
            }

            const bottom = el('div', 'flex items-center gap-3 mt-3 text-sm');
            const req = el('label', 'inline-flex items-center gap-2 mr-auto');
            const check = el('input', 'rounded', { type: 'checkbox', checked: q.required });
            check.onchange = () => { q.required = check.checked; preview(); };
            req.append(check, 'Must answer');
            const act = (text, title, disabled, fn) => { const b = el('button', 'px-2 py-1 rounded-lg hover:bg-slate-200 disabled:opacity-30', { type: 'button', textContent: text, title, ariaLabel: title, disabled }); b.onclick = () => { fn(); render(); }; return b; };
            bottom.append(req,
                act('↑', 'Move up', i === 0, () => questions.splice(i - 1, 0, questions.splice(i, 1)[0])),
                act('↓', 'Move down', i === questions.length - 1, () => questions.splice(i + 1, 0, questions.splice(i, 1)[0])),
                act('Remove', 'Remove question', questions.length === 1, () => questions.splice(i, 1)));
            card.append(bottom);
            return card;
        }));
        $('addQuestion').disabled = questions.length >= MAX;
        preview();
    }

    $('waForm').addEventListener('input', preview);
    if (!locked) {
        $('addQuestion').onclick = () => { questions.push({ type: 'text', label: '', required: false, options: [] }); render(); $('questions').lastElementChild.querySelector('input').focus(); };
        render();
    } else preview();
})();
</script>
@endpush
