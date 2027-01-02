<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaProfileTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE = [
        'about' => 'Open daily', 'address' => 'MG Road, Indore', 'description' => "Shoes\nand bags", 'email' => 'hi@acme.test',
        'vertical' => 'RETAIL', 'websites' => ['https://acme.test/'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.app_id' => '111', 'whatsapp.graph_version' => 'v24.0']);
    }

    private function account(string $via = 'embedded_signup', string $phoneId = '555'): WhatsappAccount
    {
        $user = User::factory()->create();
        $workspace = $user->createWorkspace('Acme');
        $this->actingAs($user);

        return WhatsappAccount::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id, 'waba_id' => '999', 'phone_number_id' => $phoneId, 'verified_name' => 'Acme',
            'display_phone_number' => '+91 98765 43210', 'access_token' => 'tok', 'pin' => '123456', 'status' => 'connected', 'connected_via' => $via,
        ]);
    }

    private function fakeMeta(array $name = [], array $extra = []): void
    {
        Http::fake($extra + [
            '*/555/whatsapp_business_profile*' => fn ($r) => Http::response($r->method() === 'GET' ? ['data' => [self::LIVE]] : ['success' => true]),
            '*/111/uploads' => Http::response(['id' => 'upload:abc']),
            '*/upload:abc' => Http::response(['h' => 'HANDLE']),
            '*/555/register' => Http::response(['success' => true]),
            '*/555*' => Http::response($name + ['verified_name' => 'Acme', 'success' => true]),
        ]);
    }

    private function saved(): ?array
    {
        return Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), 'whatsapp_business_profile'))->map(fn ($pair) => $pair[0]->data())->first();
    }

    public function test_page_shows_the_live_profile(): void
    {
        $account = $this->account();
        $this->fakeMeta();

        $this->get('/whatsapp-profile')->assertRedirect(route('wa-profile.edit', $account));
        $this->get(route('wa-profile.edit', $account))->assertOk()
            ->assertSee('Open daily')->assertSee('MG Road, Indore')->assertSee('https://acme.test/')->assertSee('Save on WhatsApp');
    }

    public function test_only_changed_fields_are_sent(): void
    {
        $account = $this->account();
        $this->fakeMeta();

        $this->put(route('wa-profile.update', $account), [
            'about' => 'Open till 9', 'websites' => ['https://acme.test/', 'instagram.com/acme'], 'address' => '', 'description' => "Shoes\r\nand bags",
        ] + self::LIVE)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertEquals([
            'messaging_product' => 'whatsapp', 'about' => 'Open till 9', 'address' => '',
            'websites' => ['https://acme.test/', 'https://instagram.com/acme'],
        ], $this->saved());
    }

    public function test_photo_is_uploaded_and_its_handle_saved(): void
    {
        $account = $this->account();
        $this->fakeMeta();

        $this->put(route('wa-profile.update', $account), ['photo' => UploadedFile::fake()->image('dp.jpg', 640, 640)] + self::LIVE)
            ->assertSessionHasNoErrors();

        $this->assertEquals(['messaging_product' => 'whatsapp', 'profile_picture_handle' => 'HANDLE'], $this->saved());
    }

    public function test_bad_input_and_unchanged_form_send_nothing(): void
    {
        $account = $this->account();
        $this->fakeMeta();
        $url = route('wa-profile.update', $account);

        $this->put($url, self::LIVE)->assertSessionHas('status', 'Nothing was changed.');
        $this->put($url, ['about' => ''] + self::LIVE)->assertSessionHasErrors('about');
        $this->put($url, ['description' => str_repeat('a', 513)] + self::LIVE)->assertSessionHasErrors('description');
        $this->put($url, ['vertical' => 'NOPE'] + self::LIVE)->assertSessionHasErrors('vertical');
        $this->put($url, ['photo' => UploadedFile::fake()->image('dp.jpg', 100, 100)] + self::LIVE)->assertSessionHasErrors('photo');
        $this->put($url, ['photo' => UploadedFile::fake()->create('dp.pdf', 10, 'application/pdf')] + self::LIVE)->assertSessionHasErrors('photo');
        $this->assertNull($this->saved());
    }

    public function test_meta_errors_are_shown_and_no_empty_form_is_offered(): void
    {
        $account = $this->account();
        Http::fake(['*' => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 401)]);

        $this->get(route('wa-profile.edit', $account))->assertOk()
            ->assertSee('Session has expired')->assertSee('Reconnect the number')->assertDontSee('Save on WhatsApp');
        $this->put(route('wa-profile.update', $account), self::LIVE)->assertSessionHasErrors('profile');
    }

    public function test_new_name_goes_to_review_and_is_applied_after_approval(): void
    {
        $account = $this->account();
        $this->fakeMeta(['new_display_name' => 'Acme Shoes', 'new_name_status' => 'PENDING_REVIEW']);

        $this->post(route('wa-profile.name', $account), ['display_name' => 'Acme Shoes'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/555') && $r['new_display_name'] === 'Acme Shoes');
        $this->get(route('wa-profile.edit', $account))->assertSee('is with Meta for review')->assertDontSee('Use this name now');

        $this->post(route('wa-profile.name.apply', $account))->assertSessionHasErrors('pin');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/register'));
    }

    public function test_approved_name_registers_the_number_again(): void
    {
        $account = $this->account();
        $this->fakeMeta(['new_display_name' => 'Acme Shoes', 'new_name_status' => 'APPROVED']);

        $this->get(route('wa-profile.edit', $account))->assertSee('Use this name now');
        $this->post(route('wa-profile.name.apply', $account), ['pin' => '654321'])->assertSessionHasNoErrors();

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/555/register') && $r['pin'] === '654321');
        $this->assertSame('Acme Shoes', $account->fresh()->verified_name);
        $this->assertSame('654321', $account->fresh()->pin);
    }

    public function test_business_app_numbers_are_sent_to_the_app(): void
    {
        $account = $this->account('coexistence');
        Http::fake();

        $this->get(route('wa-profile.edit', $account))->assertOk()->assertSee('Edit this profile in the WhatsApp Business app');
        $this->put(route('wa-profile.update', $account), self::LIVE)->assertForbidden();
        $this->post(route('wa-profile.name.apply', $account))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_other_workspaces_cannot_open_or_change_it(): void
    {
        $theirs = $this->account();
        $this->account(phoneId: '777');
        Http::fake();

        $this->get(route('wa-profile.edit', $theirs))->assertNotFound();
        $this->put(route('wa-profile.update', $theirs), self::LIVE)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_without_a_number_it_asks_to_connect_one(): void
    {
        $user = User::factory()->create();
        $user->createWorkspace('New');

        $this->actingAs($user)->get('/whatsapp-profile')->assertRedirect(route('whatsapp.index'));
    }
}
