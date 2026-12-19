<?php

namespace App\Http\Controllers;

use App\Models\Flow;
use App\Models\FlowSession;
use App\Models\WhatsappAccount;
use App\Services\Flows\FlowDefinition;
use App\Services\Flows\FlowStarters;
use App\Support\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FlowController extends Controller
{
    public function index()
    {
        $flows = Flow::with('whatsappAccount')->latest()->get();

        return view('flows.index', [
            'flows' => $flows,
            'stats' => [
                'total' => $flows->count(),
                'active' => $flows->where('status', 'active')->count(),
                'triggered' => $flows->sum('triggered_count'),
                'completed' => $flows->sum('completed_count'),
                'live' => FlowSession::where('status', 'active')->where('last_interaction_at', '>=', now()->subDay())->count(),
            ],
            'starters' => FlowStarters::all(),
        ]);
    }

    public function create(Request $request)
    {
        $starter = array_key_exists($request->query('starter'), FlowStarters::all()) ? $request->query('starter') : 'blank';

        return $this->builder(new Flow([
            'name' => FlowStarters::all()[$starter][0],
            'triggers' => FlowStarters::all()[$starter][2],
            'status' => 'draft',
            'definition' => FlowStarters::definition($starter),
        ]));
    }

    public function edit(Flow $flow)
    {
        return $this->builder($flow);
    }

    public function store(Request $request)
    {
        if ($limit = $this->planLimitReached('flows', 1, 'name')) {
            return $limit;
        }
        $flow = Flow::create($this->validated($request));

        return redirect()->route('flows.edit', $flow)->with('status', 'Flow saved.'.($flow->status === 'active' ? ' It is live now.' : ''));
    }

    public function update(Request $request, Flow $flow)
    {
        $flow->update($this->validated($request, $flow));

        return redirect()->route('flows.edit', $flow)->with('status', 'Flow saved.'.($flow->status === 'active' ? ' It is live now.' : ''));
    }

    public function toggle(Flow $flow)
    {
        if ($flow->status !== 'active') {
            if ($errors = FlowDefinition::errors($flow->definition)) {
                return back()->withErrors($errors);
            }
            if ($clash = $this->triggerClash(collect($flow->triggers), $flow)) {
                return back()->withErrors(['triggers' => "The live flow \"{$clash->name}\" already uses one of these keywords. Pause it first or change the keywords."]);
            }
        }
        $flow->update(['status' => $flow->status === 'active' ? 'draft' : 'active']);

        return back()->with('status', $flow->status === 'active' ? "\"{$flow->name}\" is live." : "\"{$flow->name}\" is paused.");
    }

    public function duplicate(Flow $flow)
    {
        if ($limit = $this->planLimitReached('flows')) {
            return $limit;
        }
        $copy = $flow->replicate(['triggered_count', 'completed_count']);
        $copy->name = $flow->name.' (copy)';
        $copy->status = 'draft';
        $copy->save();

        return redirect()->route('flows.edit', $copy)->with('status', 'Flow duplicated as a draft.');
    }

    public function destroy(Flow $flow)
    {
        $flow->delete();

        return redirect()->route('flows.index')->with('status', 'Flow deleted.');
    }

    /** Upload the file for an image, video or PDF step. Returns what the step stores. */
    public function uploadMedia(Request $request)
    {
        $request->validate([
            'type' => ['required', Rule::in(FlowDefinition::MEDIA_TYPES)],
            'file' => ['required', 'file'],
        ], ['file.required' => 'Choose a file to upload.', 'file.file' => 'The upload failed. The file may be too large.']);

        $type = $request->input('type');
        [$extensions, $maxKb] = FlowDefinition::MEDIA_RULES[$type];
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        $label = ['image' => 'an image', 'video' => 'a video', 'document' => 'a file'][$type];

        if (! in_array($ext, $extensions, true)) {
            return response()->json(['message' => 'WhatsApp accepts only '.strtoupper(implode(', ', $extensions))." for {$label}."], 422);
        }
        if ($file->getSize() > $maxKb * 1024) {
            return response()->json(['message' => ($type === 'document' ? 'File' : ucfirst($type)).' is too large for WhatsApp (max '.($maxKb / 1024).' MB).'], 422);
        }

        $ws = app(CurrentWorkspace::class)->id();
        $path = $file->storeAs('flow-media/'.$ws, Str::random(32).'.'.$ext, 'local');
        $name = Str::limit(preg_replace('/[^\pL\pN ._()-]+/u', '_', $file->getClientOriginalName()) ?: 'file.'.$ext, 120, '');

        return response()->json([
            'path' => $path,
            'name' => $name,
            'mime' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'url' => route('flows.media.show', ['path' => $path]),
        ]);
    }

    /** Show a step's file in the builder (only to the workspace that uploaded it). */
    public function showMedia(Request $request)
    {
        $path = (string) $request->query('path');
        abort_unless($this->ownsMedia($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** Another live flow that already starts on one of these keywords. */
    private function triggerClash(\Illuminate\Support\Collection $triggers, ?Flow $flow): ?Flow
    {
        return Flow::where('status', 'active')->when($flow, fn ($q) => $q->whereKeyNot($flow->id))->get()
            ->first(fn (Flow $f) => $triggers->contains(fn ($t) => $f->matches((string) $t)));
    }

    private function ownsMedia(string $path): bool
    {
        return (bool) preg_match('#^flow-media/'.app(CurrentWorkspace::class)->id().'/[A-Za-z0-9._-]+$#', $path);
    }

    private function builder(Flow $flow)
    {
        return view('flows.builder', ['flow' => $flow, 'accounts' => WhatsappAccount::all()]);
    }

    private function validated(Request $request, ?Flow $flow = null): array
    {
        $ws = app(CurrentWorkspace::class)->id();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'triggers' => ['required', 'string', 'max:500'],
            'whatsapp_account_id' => ['nullable', Rule::exists('whatsapp_accounts', 'id')->where('workspace_id', $ws)],
            'status' => ['required', 'in:draft,active'],
            'definition' => ['required', 'json'],
        ]);

        $triggers = collect(preg_split('/[,\n]+/', $data['triggers']))->map(fn ($t) => trim($t))->filter()->unique(fn ($t) => mb_strtolower($t))->values();
        if ($triggers->isEmpty()) {
            throw ValidationException::withMessages(['triggers' => 'Add at least one trigger keyword.']);
        }

        $definition = json_decode($data['definition'], true);
        if (! is_array($definition) || ($errors = FlowDefinition::errors($definition))) {
            throw ValidationException::withMessages(['definition' => $errors ?? ['The flow could not be read. Reload the page and try again.']]);
        }
        foreach ($definition['nodes'] as $node) {
            $path = $node['media']['path'] ?? null;
            if (in_array($node['type'] ?? null, FlowDefinition::MEDIA_TYPES, true) && (! $this->ownsMedia((string) $path) || ! Storage::disk('local')->exists($path))) {
                throw ValidationException::withMessages(['definition' => 'A file in this flow is missing. Upload it again on its step.']);
            }
        }

        if ($data['status'] === 'active') {
            if ($clash = $this->triggerClash($triggers, $flow)) {
                throw ValidationException::withMessages(['triggers' => "The live flow \"{$clash->name}\" already uses one of these keywords."]);
            }
        }

        return [
            'name' => $data['name'],
            'triggers' => $triggers->all(),
            'whatsapp_account_id' => $data['whatsapp_account_id'] ?? null,
            'status' => $data['status'],
            'definition' => $definition,
        ];
    }
}
