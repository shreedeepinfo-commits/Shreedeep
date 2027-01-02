<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorPopupTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = ['Sec-Fetch-Dest' => 'document'];

    private function signIn(): User
    {
        $user = User::factory()->create(['email' => 'asha@example.com']);
        $user->createWorkspace('Homes');
        $this->actingAs($user);

        return $user;
    }

    public function test_signed_in_person_stays_on_the_page_and_sees_a_popup(): void
    {
        $this->signIn();
        $this->get('/contacts', self::PAGE)->assertOk()->assertDontSee('id="error-popup"', false);

        $this->get('/campaigns'); // a background request, not the page they are on
        $this->get('/admin', self::PAGE)->assertRedirect('/contacts');
        $this->get('/contacts', self::PAGE)->assertOk()->assertSee('id="error-popup"', false)->assertSee('signed in as asha@example.com');
        $this->get('/contacts', self::PAGE)->assertOk()->assertDontSee('id="error-popup"', false);

        $this->get('/no-such-page', self::PAGE)->assertRedirect('/contacts')->assertSessionHas('error_popup', fn ($m) => str_starts_with($m, 'We could not find'));
        $this->get('/contacts/999', self::PAGE)->assertRedirect()->assertSessionHas('error_popup', fn ($m) => ! str_contains($m, 'App\\Models'));
    }

    public function test_old_soon_addresses(): void
    {
        $this->signIn();
        $this->get('/soon/subscription', self::PAGE)->assertRedirect('/subscription');
        $this->from(url('/dashboard'))->get('/soon/anything', self::PAGE)->assertRedirect('/dashboard')->assertSessionHas('error_popup');
    }

    public function test_repeated_errors_end_on_a_plain_page_and_never_loop(): void
    {
        config(['app.debug' => false]);
        $this->signIn();
        Route::middleware(['web', 'auth'])->get('/broken', fn () => throw new \RuntimeException('secret detail'));
        $this->from(url('/broken'))->get('/no-such-page', self::PAGE)->assertRedirect('/broken');
        $this->get('/broken', self::PAGE)->assertRedirect('/dashboard')->assertSessionHas('error_popup');
        $this->get('/dashboard', self::PAGE)->assertOk()->assertSee('We could not find');

        $this->from(url('/dashboard'))->get('/broken', self::PAGE)->assertRedirect('/dashboard')
            ->assertSessionHas('error_popup', fn ($m) => ! str_contains($m, 'secret'));
        $this->from('https://other.example/x')->get('/no-such-page', self::PAGE)->assertRedirect('/dashboard');
    }

    public function test_guests_files_and_api_calls_keep_the_real_status(): void
    {
        $this->get('/no-such-page', self::PAGE)->assertNotFound()->assertSee('Go to the panel')->assertDontSee('Not Found');
        $this->signIn();
        $this->get('/no-such-image.png', ['Sec-Fetch-Dest' => 'image'])->assertNotFound();
        $this->getJson('/no-such-page')->assertNotFound();
        $this->get('/api/no-such', self::PAGE)->assertNotFound();
    }

    public function test_form_errors_show_in_the_popup(): void
    {
        $this->signIn();
        $this->from('/subscription')->put('/subscription/billing', [])->assertRedirect('/subscription');
        $this->get('/subscription')->assertOk()->assertSee('id="error-popup"', false)->assertSee('Please check these');
    }

    public function test_reopening_the_payment_address_goes_to_the_subscription_page(): void
    {
        $this->signIn();
        $this->get('/subscription/card', self::PAGE)->assertRedirect('/subscription');
    }
}
