<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AutomationMediaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private WhatsappAccount $account;

    private int $uploads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['whatsapp.app_secret' => 'shh', 'whatsapp.graph_version' => 'v24.0', 'queue.default' => 'sync']);
        $this->user = User::factory()->create();
        $ws = $this->user->createWorkspace('Homes')->id;
        $this->account = WhatsappAccount::create([
            'workspace_id' => $ws, 'waba_id' => '999', 'phone_number_id' => '555', 'access_token' => 'tok', 'display_phone_number' => '+91 90000 00000',
        ]);
        Http::fake([
            '*/555/media' => function () {
                $this->uploads++;

                return Http::response(['id' => 'media-'.$this->uploads]);
            },
            '*/555/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);
    }

    private function text(string $t): void
    {
        $value = [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => '555'],
            'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919811111111']],
            'messages' => [['from' => '919811111111', 'id' => 'wamid.IN'.uniqid(), 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $t]]],
        ];
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '999', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'shh'),
        ], $body)->assertOk();
    }

    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_ends_with($r->url(), '/messages'))->map(fn ($r) => $r->data())->values()->all();
    }

    private function keyword(string $word, UploadedFile $file, string $reply = 'Here you go'): Automation
    {
        $this->actingAs($this->user)->post('/automations', [
            'type' => 'keyword', 'name' => $word, 'active' => 1, 'keywords' => $word, 'match' => 'contains', 'reply' => $reply, 'attachment' => $file,
        ])->assertSessionHasNoErrors()->assertRedirect('/automations');

        return Automation::where('name', $word)->firstOrFail();
    }

    public function test_keyword_replies_send_image_video_and_pdf(): void
    {
        $img = $this->keyword('photo', UploadedFile::fake()->image('flat.jpg'));
        $vid = $this->keyword('video', UploadedFile::fake()->create('tour.mp4', 1024, 'video/mp4'));
        $pdf = $this->keyword('price', UploadedFile::fake()->create('Price list.pdf', 200, 'application/pdf'), 'Price list for {{name}}');
        $this->assertSame('image', $img->config['media']['type']);
        $this->assertSame('video', $vid->config['media']['type']);
        $this->assertSame('document', $pdf->config['media']['type']);
        $this->get("/automations/{$pdf->id}/edit")->assertOk()->assertSee('Price list.pdf')->assertSee('Remove this file');

        $this->text('send photo');
        $this->text('video please');
        $this->text('price?');

        $sent = $this->sent();
        $this->assertSame(['image', 'video', 'document'], array_column($sent, 'type'));
        $this->assertSame(['id' => 'media-1', 'caption' => 'Here you go'], $sent[0]['image']);
        $this->assertSame('media-2', $sent[1]['video']['id']);
        $this->assertSame(['id' => 'media-3', 'caption' => 'Price list for Ravi', 'filename' => 'Price list.pdf'], $sent[2]['document']);
        $this->assertSame(1, $pdf->fresh()->sent_count);
        $this->assertSame(['image', 'video', 'document'], Message::withoutGlobalScopes()->where('direction', 'out')->orderBy('id')->pluck('type')->all());

        // The same file is not uploaded to Meta again.
        $this->text('price again');
        $this->assertSame(3, $this->uploads);
    }

    public function test_welcome_with_image_and_long_text_sends_both(): void
    {
        $long = str_repeat('Welcome to Shree Deep. ', 60); // > 1024 characters, too long for a caption
        $this->actingAs($this->user)->post('/automations', [
            'type' => 'welcome', 'name' => 'Welcome', 'active' => 1, 'message' => $long, 'attachment' => UploadedFile::fake()->image('logo.png'),
        ])->assertSessionHasNoErrors();

        $this->text('hello');
        $sent = $this->sent();
        $this->assertSame(['image', 'text'], array_column($sent, 'type'));
        $this->assertArrayNotHasKey('caption', $sent[0]['image']);
        $this->assertSame(trim($long), $sent[1]['text']['body']);
    }

    public function test_attachment_is_checked_kept_replaced_and_removed(): void
    {
        $kw = $this->keyword('brochure', UploadedFile::fake()->create('b.pdf', 100, 'application/pdf'));
        $first = $kw->config['media']['path'];
        $base = ['name' => 'brochure', 'active' => 1, 'keywords' => 'brochure', 'match' => 'contains', 'reply' => 'Edited'];

        // Saving without a new file keeps the old one.
        $this->put("/automations/{$kw->id}", $base)->assertSessionHasNoErrors();
        $this->assertSame($first, $kw->fresh()->config['media']['path']);

        // Wrong type and too large are refused.
        $this->put("/automations/{$kw->id}", $base + ['attachment' => UploadedFile::fake()->create('a.exe', 10)])->assertSessionHasErrors('attachment');
        $this->put("/automations/{$kw->id}", $base + ['attachment' => UploadedFile::fake()->create('big.png', 6 * 1024, 'image/png')])->assertSessionHasErrors('attachment');
        $this->assertSame($first, $kw->fresh()->config['media']['path']);

        // Replace, then remove.
        $this->put("/automations/{$kw->id}", $base + ['attachment' => UploadedFile::fake()->image('new.png')])->assertSessionHasNoErrors();
        $this->assertSame('image', $kw->fresh()->config['media']['type']);
        $this->put("/automations/{$kw->id}", $base + ['remove_attachment' => 1])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('media', $kw->fresh()->config);

        $this->text('brochure');
        $this->assertSame(['text'], array_column($this->sent(), 'type'));
    }
}
