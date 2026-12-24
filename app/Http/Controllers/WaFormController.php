<?php

namespace App\Http\Controllers;

use App\Models\WaForm;
use App\Models\WaFormResponse;
use App\Models\WhatsappAccount;
use App\Services\WaForms\FormDefinition;
use App\Services\WaForms\FormPublisher;
use App\Services\WhatsApp\CloudApiException;
use App\Support\CurrentWorkspace;
use App\Support\MetaErrors;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** WhatsApp Flows: build a form, publish it to Meta, read the answers. Sending is in the Live Chat. */
class WaFormController extends Controller
{
    public function __construct(private FormPublisher $publisher) {}

    public function index()
    {
        $forms = WaForm::withCount('responses')->withMax('responses', 'created_at')->latest('id')->get();

        return view('wa-forms.index', [
            'forms' => $forms,
            'starters' => FormDefinition::starters(),
            'stats' => [
                'total' => $forms->count(),
                'live' => $forms->filter->isSendable()->count(),
                'responses' => $forms->sum('responses_count'),
                'week' => WaFormResponse::where('created_at', '>=', now()->subDays(7))->count(),
            ],
        ]);
    }

    public function create(Request $request)
    {
        $starter = FormDefinition::starters()[(string) $request->query('starter')][2] ?? FormDefinition::blank();

        return $this->form(new WaForm($starter));
    }

    public function store(Request $request)
    {
        return $this->saved($request, WaForm::create($this->validated($request)));
    }

    public function show(WaForm $form)
    {
        return view('wa-forms.show', ['form' => $form, 'responses' => $form->responses()->with('contact')->latest('id')->paginate(50)]);
    }

    public function edit(WaForm $form)
    {
        return $this->form($form);
    }

    public function update(Request $request, WaForm $form)
    {
        $form->update($this->validated($request, $form));

        return $this->saved($request, $form);
    }

    public function duplicate(WaForm $form)
    {
        $copy = WaForm::create([
            'name' => mb_substr($form->name, 0, 53).' (copy)',
        ] + $form->only(['whatsapp_account_id', 'category', 'intro', 'questions', 'submit_label', 'message', 'button', 'thank_you']));

        return redirect()->route('wa-forms.edit', $copy)->with('status', 'Copy created. Change it, then publish.');
    }

    public function refresh(WaForm $form)
    {
        abort_unless($form->meta_flow_id, 404);

        return $this->onMeta(fn () => $this->publisher->refresh($form)) ?? back()->with('status', 'Status updated from Meta.');
    }

    public function stop(WaForm $form)
    {
        abort_unless($form->isSendable(), 404);

        return $this->onMeta(fn () => $this->publisher->stop($form)) ?? back()->with('status', 'Form stopped. The answers stay here.');
    }

    public function destroy(WaForm $form)
    {
        if ($form->isSendable()) {
            return back()->withErrors(['form' => 'Stop this form before you delete it.']);
        }
        if ($form->isDraft() && $form->meta_flow_id) {
            try {
                $this->publisher->deleteDraft($form);
            } catch (CloudApiException|ConnectionException) {
                // An unused draft left on Meta does no harm; the customer still wants it gone here.
            }
        }
        $form->delete();

        return redirect()->route('wa-forms.index')->with('status', 'Form deleted.');
    }

    public function export(WaForm $form): StreamedResponse
    {
        return response()->streamDownload(function () use ($form) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel shows Hindi correctly
            fputcsv($out, array_map($this->cell(...), ['Date', 'Phone', 'Name', ...array_column($form->questions, 'label')]), escape: '\\');
            $form->responses()->with('contact:id,name')->orderBy('id')->chunk(500, function ($responses) use ($out, $form) {
                foreach ($responses as $r) {
                    $answers = array_map(fn ($i) => $r->answer($i), array_keys($form->questions));
                    fputcsv($out, array_map($this->cell(...), [$r->created_at->format('Y-m-d H:i'), $r->phone, (string) $r->contact?->name, ...$answers]), escape: '\\');
                }
            });
            fclose($out);
        }, 'whatsapp-form-'.$form->id.'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Customers type these values, so Excel must not run them as formulas. */
    private function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) && ! preg_match('/^[+-]?[\d\s.]+$/', $value) ? "'".$value : $value;
    }

    private function form(WaForm $form)
    {
        return view('wa-forms.form', ['form' => $form, 'accounts' => WhatsappAccount::orderBy('id')->get()]);
    }

    private function saved(Request $request, WaForm $form)
    {
        if (! $form->isDraft() || $request->input('action') !== 'publish') {
            return redirect()->route($form->isDraft() ? 'wa-forms.index' : 'wa-forms.show', $form->isDraft() ? [] : $form)->with('status', "\"{$form->name}\" saved.");
        }

        $lock = Cache::lock('wa-form-publish:'.$form->id, 120);
        if (! $lock->get()) {
            return redirect()->route('wa-forms.edit', $form)->withErrors(['form' => 'This form is already being published. Wait a minute and reload.']);
        }
        try {
            if ($form->refresh()->isDraft()) {
                $failed = $this->onMeta(fn () => $this->publisher->publish($form), $form);
            }
        } finally {
            $lock->release();
        }

        return $failed ?? redirect()->route('wa-forms.show', $form)->with('status', 'Form is live. Open a chat in Live Chat and use the form button to send it.');
    }

    /** Run a Meta call; returns a redirect with the reason when it fails. $draft is the form being published. */
    private function onMeta(callable $call, ?WaForm $draft = null)
    {
        try {
            $call();

            return null;
        } catch (CloudApiException $e) {
            $message = MetaErrors::explain($e->metaCode, $e->getMessage());
        } catch (ConnectionException) {
            $message = 'Could not reach Meta. Try again in a minute.';
        }
        if (! $draft) {
            return back()->withErrors(['form' => $message]);
        }
        $draft->update(['last_error' => $message]);

        return redirect()->route('wa-forms.edit', $draft)->withErrors(['form' => 'Saved as draft, but not published. '.$message]);
    }

    private function validated(Request $request, ?WaForm $form = null): array
    {
        $chat = [
            'message' => ['required', 'string', 'max:1024'],
            'button' => ['required', 'string', 'max:30'],
            'thank_you' => ['nullable', 'string', 'max:1000'],
        ];
        if ($form && ! $form->isDraft()) {
            return $request->validate($chat); // Meta locks a published form; only the chat texts are ours to change
        }

        $data = $request->validate($chat + [
            'name' => ['required', 'string', 'max:60'],
            'category' => ['required', Rule::in(array_keys(FormDefinition::CATEGORIES))],
            'whatsapp_account_id' => [
                Rule::requiredIf($request->input('action') === 'publish'), 'nullable',
                Rule::exists('whatsapp_accounts', 'id')->where('workspace_id', app(CurrentWorkspace::class)->id()),
            ],
            'intro' => ['nullable', 'string', 'max:1000'],
            'submit_label' => ['required', 'string', 'max:35'],
            'questions' => ['required', 'json'],
        ], ['whatsapp_account_id.required' => 'Connect and choose a WhatsApp number to publish this form.']);

        [$data['questions'], $errors] = FormDefinition::clean(json_decode($data['questions'], true));
        if ($errors) {
            throw ValidationException::withMessages(['questions' => $errors]);
        }

        return $data;
    }
}
