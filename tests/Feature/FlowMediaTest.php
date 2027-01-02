<?php

namespace Tests\Feature;

use App\Models\Flow;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FlowMediaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private WhatsappAccount $account;

    private int $uploads = 0;

    /** A Meta media id that Meta no longer knows. */
    private ?string $forgotten = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['whatsapp.app_secret' => 'shh', 'whatsapp.graph_version' => 'v24.0']);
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
            '*/555/messages' => fn ($request) => $this->forgotten && ($request->data()['image']['id'] ?? null) === $this->forgotten
                ? Http::response(['error' => ['message' => 'Media not found', 'code' => 131053]], 400)
                : Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);
    }

    private function upload(string $type, UploadedFile $file)
    {
        return $this->actingAs($this->user)->postJson('/flows/media', ['type' => $type, 'file' => $file]);
    }

    /** Upload one image, one video and one PDF and return the stored media for each. */
    private function uploadAll(): array
    {
        return [
            'image' => $this->upload('image', UploadedFile::fake()->image('flat.jpg', 400, 300))->assertOk()->json(),
            'video' => $this->upload('video', UploadedFile::fake()->create('tour.mp4', 2048, 'video/mp4'))->assertOk()->json(),
            'document' => $this->upload('document', UploadedFile::fake()->create('Price list.pdf', 300, 'application/pdf'))->assertOk()->json(),
        ];
    }

    private function definition(array $m): array
    {
        $media = fn ($x) => ['path' => $x['path'], 'name' => $x['name'], 'mime' => $x['mime']];

        return [
            'start' => 'img',
            'nodes' => [
                'img' => ['type' => 'image', 'text' => 'Our new project 🏡', 'media' => $media($m['image']), 'next' => 'vid'],
                'vid' => ['type' => 'video', 'text' => '', 'media' => $media($m['video']), 'next' => 'pdf'],
                'pdf' => ['type' => 'document', 'text' => 'Price list attached', 'media' => $media($m['document']), 'next' => 'end'],
                'end' => ['type' => 'end', 'text' => 'Reply hi to see it again.'],
            ],
        ];
    }

    private function sayHi(): void
    {
        $value = [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => '555'],
            'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919811111111']],
            'messages' => [['from' => '919811111111', 'id' => 'wamid.IN'.uniqid(), 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'hi']]],
        ];
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '999', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'shh'),
        ], $body)->assertOk();
    }

    private function sentMessages(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($r) => str_ends_with($r->url(), '/messages'))->map(fn ($r) => $r->data())->values()->all();
    }

    public function test_image_video_and_pdf_upload_and_preview(): void
    {
        $m = $this->uploadAll();
        $ws = $this->account->workspace_id;
        foreach (['image' => 'jpg', 'video' => 'mp4', 'document' => 'pdf'] as $type => $ext) {
            $this->assertMatchesRegularExpression("#^flow-media/{$ws}/[A-Za-z0-9]{32}\\.{$ext}$#", $m[$type]['path']);
            Storage::disk('local')->assertExists($m[$type]['path']);
            $this->actingAs($this->user)->get($m[$type]['url'])->assertOk();
        }
        $this->assertSame('Price list.pdf', $m['document']['name']);

        // Wrong kind of file, or too large for WhatsApp, is refused with a clear message.
        $this->upload('image', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertStatus(422)->assertJsonFragment(['message' => 'WhatsApp accepts only JPG, JPEG, PNG for an image.']);
        $this->upload('image', UploadedFile::fake()->create('big.jpg', 6 * 1024, 'image/jpeg'))->assertStatus(422)->assertJsonFragment(['message' => 'Image is too large for WhatsApp (max 5 MB).']);
        $this->upload('video', UploadedFile::fake()->create('big.mp4', 17 * 1024, 'video/mp4'))->assertStatus(422);
        $this->upload('sticker', UploadedFile::fake()->image('x.png'))->assertStatus(422);
    }

    public function test_flow_with_media_steps_saves_and_sends_all_three(): void
    {
        $m = $this->uploadAll();
        $this->actingAs($this->user)->post('/flows', [
            'name' => 'Brochure bot', 'triggers' => 'hi', 'status' => 'active', 'definition' => json_encode($this->definition($m)),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $flow = Flow::firstOrFail();
        $this->get("/flows/{$flow->id}/edit")->assertOk()->assertSee('PDF / File');

        $this->sayHi();
        $sent = $this->sentMessages();
        $this->assertCount(4, $sent);
        $this->assertSame('image', $sent[0]['type']);
        $this->assertSame(['id' => 'media-1', 'caption' => 'Our new project 🏡'], $sent[0]['image']);
        $this->assertSame('video', $sent[1]['type']);
        $this->assertSame(['id' => 'media-2'], $sent[1]['video']);
        $this->assertSame('document', $sent[2]['type']);
        $this->assertSame(['id' => 'media-3', 'caption' => 'Price list attached', 'filename' => 'Price list.pdf'], $sent[2]['document']);
        $this->assertSame('Reply hi to see it again.', $sent[3]['text']['body']);
        $this->assertSame(3, $this->uploads);

        // Live Chat shows the files the bot sent.
        $out = Message::withoutGlobalScopes()->where('direction', 'out')->orderBy('id')->get();
        $this->assertSame(['image', 'video', 'document', 'text'], $out->pluck('type')->all());
        $this->assertSame($m['document']['path'], $out[2]->media_path);
        $this->assertSame(['sent'], $out->pluck('status')->unique()->values()->all());

        // The second time, Meta media ids are reused: no new uploads.
        $this->sayHi();
        $this->assertSame(3, $this->uploads);
        $this->assertSame('media-1', $this->sentMessages()[4]['image']['id']);
        $this->assertSame(2, $flow->fresh()->completed_count);
    }

    public function test_expired_media_id_is_uploaded_again(): void
    {
        $m = $this->uploadAll();
        Flow::withoutGlobalScopes()->create([
            'workspace_id' => $this->account->workspace_id, 'name' => 'B', 'triggers' => ['hi'], 'status' => 'active', 'definition' => $this->definition($m),
        ]);
        $this->sayHi();
        $this->assertSame(3, $this->uploads);

        // Meta forgot media-1: the first send with it fails, then the file is uploaded again and sent.
        $this->forgotten = 'media-1';
        $this->sayHi();
        $this->assertSame(4, $this->uploads);
        $last = Message::withoutGlobalScopes()->where('type', 'image')->latest('id')->first();
        $this->assertSame('sent', $last->status);
    }

    public function test_missing_file_is_logged_and_flow_continues(): void
    {
        $m = $this->uploadAll();
        Flow::withoutGlobalScopes()->create([
            'workspace_id' => $this->account->workspace_id, 'name' => 'B', 'triggers' => ['hi'], 'status' => 'active', 'definition' => $this->definition($m),
        ]);
        Storage::disk('local')->delete($m['image']['path']);
        $this->sayHi();

        $img = Message::withoutGlobalScopes()->where('type', 'image')->first();
        $this->assertSame('failed', $img->status);
        $this->assertStringContainsString('missing', $img->error_message);
        $this->assertCount(3, $this->sentMessages()); // video, pdf and the end message still go out
    }

    public function test_media_steps_need_a_file_of_this_workspace(): void
    {
        $m = $this->uploadAll();
        $def = $this->definition($m);
        $post = fn ($d) => $this->actingAs($this->user)->post('/flows', ['name' => 'X', 'triggers' => 'x', 'status' => 'draft', 'definition' => json_encode($d)]);

        $noFile = $def;
        unset($noFile['nodes']['vid']['media']);
        $post($noFile)->assertSessionHasErrors('definition');

        $wrongKind = $def;
        $wrongKind['nodes']['img']['media'] = $def['nodes']['pdf']['media'];
        $post($wrongKind)->assertSessionHasErrors('definition');

        $other = User::factory()->create();
        $ows = $other->createWorkspace('Other')->id;
        Storage::disk('local')->put("flow-media/{$ows}/secretsecretsecretsecretsecret12.pdf", 'x');
        $foreign = $def;
        $foreign['nodes']['pdf']['media']['path'] = "flow-media/{$ows}/secretsecretsecretsecretsecret12.pdf";
        $post($foreign)->assertSessionHasErrors('definition');
        $this->actingAs($this->user)->get('/flows/media?path='.urlencode("flow-media/{$ows}/secretsecretsecretsecretsecret12.pdf"))->assertNotFound();
        $this->actingAs($this->user)->get('/flows/media?path='.urlencode('../.env'))->assertNotFound();

        $post($def)->assertSessionHasNoErrors();
    }
}
