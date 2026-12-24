<?php

namespace App\Http\Controllers;

use App\Models\WhatsappAccount;
use App\Services\WhatsApp\BusinessProfile;
use App\Services\WhatsApp\CloudApiException;
use App\Support\MetaErrors;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Edit the WhatsApp profile customers see: photo, about, description, contact details and display name. */
class WaProfileController extends Controller
{
    public function __construct(private BusinessProfile $profiles) {}

    public function index()
    {
        $account = WhatsappAccount::latest()->first();

        return $account
            ? redirect()->route('wa-profile.edit', $account)
            : redirect()->route('whatsapp.index')->with('status', 'Connect a WhatsApp number first. Then you can edit its profile.');
    }

    public function edit(WhatsappAccount $account)
    {
        $profile = $name = $error = null;
        // Numbers still used in the WhatsApp Business app keep their profile in the app; Meta does not allow editing it here.
        $inApp = $account->connected_via === 'coexistence';
        if (! $inApp) {
            try {
                $profile = $this->profiles->read($account);
            } catch (CloudApiException|ConnectionException $e) {
                $error = $this->explain($e);
            }
        }
        if ($profile) {
            try {
                $name = $this->profiles->name($account);
            } catch (CloudApiException|ConnectionException $e) {
                // The rest of the profile still works without the name status.
            }
        }

        return view('whatsapp.profile', [
            'account' => $account,
            'accounts' => WhatsappAccount::latest()->get(),
            'inApp' => $inApp,
            'profile' => $profile,
            'name' => $name ?? ['current' => $account->verified_name, 'new' => null, 'state' => null],
            'loadError' => $error,
            'categories' => BusinessProfile::CATEGORIES,
        ]);
    }

    public function update(Request $request, WhatsappAccount $account)
    {
        $this->refuseInApp($account);
        $clean = fn ($value) => is_string($value) ? trim(str_replace(["\r\n", "\r"], "\n", $value)) : $value;
        $request->merge(array_map($clean, $request->only('about', 'address', 'description', 'email', 'vertical')));
        if (is_array($request->input('websites'))) {
            $request->merge(['websites' => array_map(function ($url) use ($clean) {
                $url = $clean($url);

                return is_string($url) && $url !== '' && ! preg_match('#^https?://#i', $url) ? 'https://'.$url : $url;
            }, $request->input('websites'))]);
        }

        $data = $request->validate([
            'photo' => ['nullable', 'file', 'mimetypes:image/jpeg,image/png', 'max:5120', 'dimensions:min_width=192,min_height=192'],
            'about' => ['nullable', 'string', 'max:139'],
            'description' => ['nullable', 'string', 'max:512'],
            'address' => ['nullable', 'string', 'max:256'],
            'email' => ['nullable', 'email', 'max:128'],
            'vertical' => ['nullable', Rule::in(array_keys(BusinessProfile::CATEGORIES))],
            'websites' => ['nullable', 'array', 'max:2'],
            'websites.*' => ['nullable', 'url:http,https', 'max:256'],
        ], [
            'photo.mimetypes' => 'The photo must be a JPG or PNG image.',
            'photo.max' => 'The photo is too large (max 5 MB).',
            'photo.dimensions' => 'The photo is too small. Use at least 192 x 192 pixels, best 640 x 640.',
            'websites.*.url' => 'Enter a full website address, for example https://example.com.',
        ]);

        try {
            $current = $this->profiles->read($account);
            $new = ['websites' => array_values(array_filter($data['websites'] ?? []))];
            foreach (['about', 'description', 'address', 'email', 'vertical'] as $field) {
                $new[$field] = (string) ($data[$field] ?? '');
            }
            // WhatsApp does not allow these two to be emptied once they are set.
            foreach (['about' => 'About', 'vertical' => 'Category'] as $field => $label) {
                if ($new[$field] === '' && $current[$field] !== '') {
                    throw ValidationException::withMessages([$field => $label.' cannot be empty on WhatsApp.']);
                }
            }
            $saved = $this->profiles->save($account, $current, $new, $request->file('photo'));
        } catch (CloudApiException|ConnectionException $e) {
            return back()->withErrors(['profile' => 'Not saved: '.$this->explain($e)])->withInput($request->except('photo'));
        }

        return redirect()->route('wa-profile.edit', $account)->with('status', $saved
            ? 'Profile updated on WhatsApp. Customers can take a few minutes to see it.'
            : 'Nothing was changed.');
    }

    /** Ask Meta for a new display name. */
    public function requestName(Request $request, WhatsappAccount $account)
    {
        $this->refuseInApp($account);
        $data = $request->validate(['display_name' => ['required', 'string', 'min:3', 'max:75']]);

        try {
            $this->profiles->requestName($account, trim($data['display_name']));
        } catch (CloudApiException|ConnectionException $e) {
            return back()->withErrors(['display_name' => 'Name not sent: '.$this->explain($e)])->withInput();
        }

        return redirect()->route('wa-profile.edit', $account)->with('status', 'New name sent to Meta for review. Your current name stays until it is approved.');
    }

    /** Put an approved name live. */
    public function applyName(Request $request, WhatsappAccount $account)
    {
        $this->refuseInApp($account);
        $data = $request->validate(['pin' => ['nullable', 'digits:6']]);

        try {
            $name = $this->profiles->name($account);
            if ($name['state'] !== 'ready') {
                return back()->withErrors(['pin' => 'Meta has not approved the new name yet.']);
            }
            $this->profiles->applyName($account, $data['pin'] ?? null);
        } catch (CloudApiException|ConnectionException $e) {
            return back()->withErrors(['pin' => 'Name not changed: '.$this->explain($e)]);
        }
        $account->update(['verified_name' => $name['new']]);

        return redirect()->route('wa-profile.edit', $account)->with('status', 'Your new name '.$name['new'].' is on. Customers can take some time to see it.');
    }

    private function refuseInApp(WhatsappAccount $account): void
    {
        abort_if($account->connected_via === 'coexistence', 403, 'Edit this profile in the WhatsApp Business app on your phone.');
    }

    private function explain(CloudApiException|ConnectionException $e): string
    {
        return $e instanceof CloudApiException
            ? MetaErrors::explain($e->metaCode, $e->getMessage())
            : 'WhatsApp did not answer. Please try again.';
    }
}
