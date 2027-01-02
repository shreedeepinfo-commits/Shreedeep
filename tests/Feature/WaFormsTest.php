<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Contact;
use App\Models\Message;
use App\Models\User;
use App\Models\WaForm;
use App\Models\WaFormResponse;
use App\Models\WhatsappAccount;
use App\Services\WaForms\FormDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaFormsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $ws;

    private WhatsappAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['whatsapp.app_secret' => 'shh', 'whatsapp.graph_version' => 'v24.0']);
        $this->user = User::factory()->create();
        $this->ws = $this->user->createWorkspace('Shop')->id;
        $this->account = WhatsappAccount::create([
            'workspace_id' => $this->ws, 'waba_id' => '999', 'phone_number_id' => '555', 'access_token' => 'tok', 'display_phone_number' => '+91 90000 00000',
        ]);
    }

    private function input(array $over = []): array
    {
        $starter = FormDefinition::starters()['lead'][2];

        return array_merge($starter, ['questions' => json_encode($starter['questions']), 'whatsapp_account_id' => $this->account->id, 'action' => 'publish'], $over);
    }

    private function liveForm(array $over = []): WaForm
    {
        return WaForm::create(array_merge(FormDefinition::starters()['lead'][2], [
            'workspace_id' => $this->ws, 'whatsapp_account_id' => $this->account->id, 'waba_id' => '999', 'meta_flow_id' => '777', 'status' => 'published',
        ], $over));
    }

    private function contact(array $over = []): Contact
    {
        return Contact::create(array_merge(['workspace_id' => $this->ws, 'phone' => '919811111111', 'name' => 'Ravi', 'last_inbound_at' => now(), 'last_message_at' => now()], $over));
    }

    private function hook(array $value, string $field = 'messages')
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '999', 'changes' => [['field' => $field, 'value' => $value]]]]]);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'shh'),
        ], $body);
    }

    private function submission(array $answers, ?string $context = null, string $id = 'wamid.F1'): array
    {
        return [
            'metadata' => ['phone_number_id' => '555'],
            'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919811111111']],
            'messages' => [array_filter([
                'context' => $context ? ['from' => '919000000000', 'id' => $context] : null,
                'from' => '919811111111', 'id' => $id, 'timestamp' => (string) time(), 'type' => 'interactive',
                'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['name' => 'flow', 'body' => 'Sent', 'response_json' => json_encode($answers)]],
            ])],
        ];
    }

    public function test_pages_render_and_old_address_redirects(): void
    {
        $this->actingAs($this->user)->get('/soon/whatsapp-flows')->assertRedirect('/whatsapp-flows');
        $this->get('/whatsapp-flows')->assertOk()->assertSee('No forms yet');
        foreach (['', 'lead', 'booking', 'feedback', 'nope'] as $starter) {
            $this->get('/whatsapp-flows/create?starter='.$starter)->assertOk()->assertSee('Save and publish');
        }
        $form = $this->liveForm();
        $this->get('/whatsapp-flows')->assertSee('Enquiry form')->assertSee('● Live');
        $this->get("/whatsapp-flows/{$form->id}")->assertOk()->assertSee('No answers yet');
        $this->get("/whatsapp-flows/{$form->id}/edit")->assertOk()->assertSee('does not allow changing the questions')->assertDontSee('Add question');
    }

    public function test_publish_creates_the_flow_on_meta(): void
    {
        Http::fake(['*/999/flows' => Http::response(['id' => '777', 'success' => true, 'validation_errors' => []]), '*/777/publish' => Http::response(['success' => true])]);

        $this->actingAs($this->user)->post('/whatsapp-flows', $this->input())->assertSessionHasNoErrors();

        $form = WaForm::firstOrFail();
        $this->assertSame(['published', '777', '999'], [$form->status, $form->meta_flow_id, $form->waba_id]);
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/999/flows')) {
                return false;
            }
            $screen = json_decode($request['flow_json'], true)['screens'][0];
            $children = $screen['layout']['children'][0]['children'];
            $this->assertSame(['LEAD_GENERATION'], $request['categories']);
            $this->assertTrue($screen['terminal']);
            $footer = end($children);
            $this->assertSame(['name' => 'complete', 'payload' => ['q1' => '${form.q1}', 'q2' => '${form.q2}', 'q3' => '${form.q3}', 'q4' => '${form.q4}', 'q5' => '${form.q5}']], $footer['on-click-action']);

            return true;
        });
    }

    public function test_flow_json_respects_meta_limits_and_neutralises_expressions(): void
    {
        $long = 'Which of our services are you interested in right now?';
        $options = array_map(fn ($i) => "Option {$i}", range(1, 12));
        $form = new WaForm(['name' => str_repeat('n', 60), 'intro' => 'Hi ${data.x} `y`', 'submit_label' => 'Send', 'questions' => [
            ['type' => 'choice', 'label' => $long, 'required' => true, 'options' => $options],
            ['type' => 'checkbox', 'label' => $long, 'required' => false, 'options' => ['A', 'B']],
            ['type' => 'email', 'label' => $long, 'required' => false, 'options' => []],
        ]]);
        $screen = FormDefinition::toFlowJson($form)['screens'][0];
        $children = $screen['layout']['children'][0]['children'];

        $this->assertLessThanOrEqual(30, mb_strlen($screen['title']));
        $this->assertSame("Hi $ {data.x} 'y'", $children[0]['text']);
        $this->assertSame(['TextBody', 'TextBody', 'Dropdown', 'TextBody', 'CheckboxGroup', 'TextBody', 'TextInput', 'Footer'], array_column($children, 'type'));
        foreach ($children as $c) {
            $this->assertLessThanOrEqual(20, mb_strlen($c['label'] ?? ''));
        }
    }

    public function test_meta_refusal_keeps_a_draft_that_can_be_published_later(): void
    {
        Http::fake(['*/999/flows' => Http::response(['id' => '777', 'validation_errors' => []]),
            '*/777/publish' => Http::sequence()->push(['error' => ['message' => 'Business is not verified', 'code' => 139000]], 400)->push(['success' => true]),
            '*/777/assets' => Http::response(['success' => true, 'validation_errors' => []]),
            '*/777?*' => Http::response(['id' => '777', 'status' => 'DRAFT'])]);

        $this->actingAs($this->user)->post('/whatsapp-flows', $this->input())->assertSessionHasErrors('form');
        $form = WaForm::firstOrFail();
        $this->assertTrue($form->isDraft());
        $this->assertStringContainsString('not verified', $form->last_error);

        $this->put("/whatsapp-flows/{$form->id}", $this->input(['name' => 'Second try']))->assertSessionHasNoErrors();
        $this->assertSame(['published', null, 'Second try'], [$form->refresh()->status, $form->last_error, $form->name]);
        Http::assertSentCount(5);
    }

    public function test_questions_are_checked(): void
    {
        $this->actingAs($this->user);
        $bad = fn ($questions) => $this->post('/whatsapp-flows', $this->input(['action' => 'draft', 'questions' => json_encode($questions)]))->assertSessionHasErrors('questions');
        $bad([]);
        $bad(['x']);
        $bad([['type' => 'nope', 'label' => 'A']]);
        $bad([['type' => ['a'], 'label' => 'A']]);
        $bad([['type' => 'text', 'label' => ' ']]);
        $bad([['type' => 'choice', 'label' => 'A', 'options' => ['One']]]);
        $bad([['type' => 'choice', 'label' => 'A', 'options' => ['One', 'one']]]);
        $bad([['type' => 'checkbox', 'label' => 'A', 'options' => ['One', str_repeat('x', 31)]]]);
        $bad(array_fill(0, 21, ['type' => 'text', 'label' => 'A']));
        $this->assertSame(0, WaForm::count());

        $this->post('/whatsapp-flows', $this->input(['whatsapp_account_id' => null]))->assertSessionHasErrors('whatsapp_account_id');
        $this->post('/whatsapp-flows', $this->input(['whatsapp_account_id' => null, 'action' => 'draft']))->assertSessionHasNoErrors();
    }

    public function test_send_from_chat_then_answers_are_saved_with_one_thank_you(): void
    {
        $form = $this->liveForm();
        $contact = $this->contact();
        Automation::create(['workspace_id' => $this->ws, 'type' => 'welcome', 'name' => 'W', 'active' => true, 'config' => ['message' => 'WELCOME']]);
        Http::fake(['*/555/messages' => Http::sequence()->push(['messages' => [['id' => 'wamid.OUT']]])->push(['messages' => [['id' => 'wamid.TY']]])]);

        $this->actingAs($this->user)->get("/inbox/{$contact->id}")->assertOk()->assertSee('Enquiry form');
        $this->postJson("/inbox/{$contact->id}/form", ['form_id' => $form->id])->assertOk()->assertSee('Fill the form');
        Http::assertSent(fn ($r) => $r['type'] === 'interactive' && $r['interactive']['action']['parameters']['flow_id'] === '777'
            && $r['interactive']['action']['parameters']['flow_cta'] === 'Fill the form');

        $value = $this->submission(['q1' => 'Ravi Kumar', 'q2' => '9811111111', 'q3' => '', 'q4' => 'o1', 'flow_token' => 'unused'], 'wamid.OUT');
        $this->hook($value)->assertOk();
        $this->hook($value)->assertOk(); // Meta delivers it twice

        $response = WaFormResponse::withoutGlobalScopes()->sole();
        $this->assertSame(['q1' => 'Ravi Kumar', 'q2' => '9811111111', 'q4' => 'Product demo'], $response->answers);
        $in = Message::withoutGlobalScopes()->where('direction', 'in')->sole();
        $this->assertStringContainsString('What are you looking for?: Product demo', $in->body);
        $this->assertSame(1, Message::withoutGlobalScopes()->where('body', 'like', 'Thank you Ravi!%')->count());
        $this->assertSame(0, Message::withoutGlobalScopes()->where('body', 'WELCOME')->count());

        $this->get("/whatsapp-flows/{$form->id}")->assertSee('Ravi Kumar')->assertSee('Product demo');
        $this->assertStringContainsString('"Product demo"', $this->get("/whatsapp-flows/{$form->id}/export")->streamedContent());
    }

    public function test_answers_match_by_token_only_inside_the_same_workspace(): void
    {
        $other = User::factory()->create()->createWorkspace('Other')->id;
        $foreign = $this->liveForm(['workspace_id' => $other, 'whatsapp_account_id' => null]);
        $own = $this->liveForm(['meta_flow_id' => '778', 'thank_you' => null, 'questions' => [
            ['type' => 'date', 'label' => 'Date', 'required' => true, 'options' => []],
            ['type' => 'checkbox', 'label' => 'Likes', 'required' => false, 'options' => ['Price', 'Quality']],
        ]]);

        $this->hook($this->submission(['q1' => 'x', 'flow_token' => "form-{$foreign->id}-abc"]))->assertOk();
        $this->assertSame(0, WaFormResponse::withoutGlobalScopes()->count());

        $this->hook($this->submission(['q1' => '2026-12-25', 'q2' => ['o0', 'o1'], 'flow_token' => "form-{$own->id}-abc"], null, 'wamid.F2'))->assertOk();
        $this->assertSame(['q1' => '25 Dec 2026', 'q2' => ['Price', 'Quality']], WaFormResponse::withoutGlobalScopes()->sole()->answers);
    }

    public function test_form_is_not_sent_when_window_closed_blocked_or_not_live(): void
    {
        $form = $this->liveForm();
        $this->actingAs($this->user);
        $send = fn (Contact $c, WaForm $f) => $this->postJson("/inbox/{$c->id}/form", ['form_id' => $f->id])->assertStatus(422);

        $send($this->contact(['phone' => '911', 'last_inbound_at' => now()->subHours(25)]), $form);
        $send($this->contact(['phone' => '912', 'blocked_at' => now()]), $form);
        $open = $this->contact();
        $send($open, $this->liveForm(['meta_flow_id' => '1', 'status' => 'deprecated']));
        $send($open, $this->liveForm(['meta_flow_id' => '2', 'waba_id' => 'another']));
        Http::assertNothingSent();
    }

    public function test_status_webhook_stop_duplicate_and_delete(): void
    {
        $form = $this->liveForm();
        $this->hook(['event' => 'FLOW_STATUS_CHANGE', 'flow_id' => '777', 'old_status' => 'PUBLISHED', 'new_status' => 'THROTTLED'], 'flows')->assertOk();
        $this->assertSame('throttled', $form->refresh()->status);

        Http::fake(['*/777/deprecate' => Http::response(['success' => true])]);
        $this->actingAs($this->user)->delete("/whatsapp-flows/{$form->id}")->assertSessionHasErrors('form');
        $this->post("/whatsapp-flows/{$form->id}/stop")->assertSessionHasNoErrors();
        $this->assertSame('deprecated', $form->refresh()->status);

        $this->post("/whatsapp-flows/{$form->id}/duplicate");
        $copy = WaForm::latest('id')->first();
        $this->assertTrue($copy->isDraft());
        $this->assertNull($copy->meta_flow_id);

        $this->delete("/whatsapp-flows/{$form->id}")->assertSessionHasNoErrors();
        $this->assertSame([$copy->id], WaForm::pluck('id')->all());
    }

    public function test_published_questions_stay_locked(): void
    {
        $form = $this->liveForm();
        $this->actingAs($this->user)->put("/whatsapp-flows/{$form->id}", $this->input(['questions' => '[]', 'name' => 'Changed', 'button' => 'Open']))->assertSessionHasNoErrors();
        $this->assertSame(['Enquiry form', 'Open', 5], [$form->refresh()->name, $form->button, count($form->questions)]);
    }

    public function test_export_does_not_run_customer_text_as_formula(): void
    {
        $form = $this->liveForm();
        $form->responses()->create(['workspace_id' => $this->ws, 'phone' => '919811111111', 'answers' => ['q1' => '=HYPERLINK("x")', 'q2' => '+919811111111']]);
        $csv = $this->actingAs($this->user)->get("/whatsapp-flows/{$form->id}/export")->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString(',+919811111111,', $csv);
    }

    public function test_agents_and_other_workspaces_cannot_manage_forms(): void
    {
        $form = $this->liveForm();
        $stranger = User::factory()->create();
        $stranger->createWorkspace('Other');
        $this->actingAs($stranger)->get("/whatsapp-flows/{$form->id}")->assertNotFound();
        $this->post("/whatsapp-flows/{$form->id}/stop")->assertNotFound();

        $agent = User::factory()->create();
        \App\Models\Workspace::find($this->ws)->users()->attach($agent->id, ['role' => 'agent']);
        $agent->forceFill(['current_workspace_id' => $this->ws])->save();
        $this->actingAs($agent)->get('/whatsapp-flows')->assertForbidden();
        Http::fake(['*/555/messages' => Http::response(['messages' => [['id' => 'wamid.A']]])]);
        $this->postJson('/inbox/'.$this->contact()->id.'/form', ['form_id' => $form->id])->assertOk();
    }
}
