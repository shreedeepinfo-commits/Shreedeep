<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappAccount;
use Illuminate\Http\UploadedFile;

/** The public WhatsApp profile of a number: photo, about, description, contact details and display name. */
class BusinessProfile
{
    /** Categories Meta accepts for "vertical". */
    public const CATEGORIES = [
        'AUTO' => 'Automotive', 'BEAUTY' => 'Beauty, spa and salon', 'APPAREL' => 'Clothing and apparel', 'EDU' => 'Education',
        'ENTERTAIN' => 'Entertainment', 'EVENT_PLAN' => 'Event planning and service', 'FINANCE' => 'Finance and banking',
        'GROCERY' => 'Food and grocery', 'ALCOHOL' => 'Alcoholic drinks', 'GOVT' => 'Public service', 'HOTEL' => 'Hotel and lodging',
        'HEALTH' => 'Medical and health', 'OTC_DRUGS' => 'Over-the-counter medicines', 'NONPROFIT' => 'Non-profit',
        'PROF_SERVICES' => 'Professional services', 'RETAIL' => 'Shopping and retail', 'TRAVEL' => 'Travel and transportation',
        'RESTAURANT' => 'Restaurant', 'ONLINE_GAMBLING' => 'Online gambling and gaming', 'PHYSICAL_GAMBLING' => 'Offline gambling and gaming',
        'OTHER' => 'Other',
    ];

    public function __construct(private TemplateService $uploads) {}

    /** @return array{about:string, address:string, description:string, email:string, vertical:string, websites:array<int,string>, photo:?string} */
    public function read(WhatsappAccount $account): array
    {
        $data = $account->api()->get("{$account->phone_number_id}/whatsapp_business_profile", [
            'fields' => 'about,address,description,email,profile_picture_url,websites,vertical',
        ])['data'][0] ?? [];
        $vertical = (string) ($data['vertical'] ?? '');

        return [
            'about' => (string) ($data['about'] ?? ''),
            'address' => (string) ($data['address'] ?? ''),
            'description' => (string) ($data['description'] ?? ''),
            'email' => (string) ($data['email'] ?? ''),
            'vertical' => isset(self::CATEGORIES[$vertical]) ? $vertical : '',
            'websites' => array_values($data['websites'] ?? []),
            'photo' => $data['profile_picture_url'] ?? null,
        ];
    }

    /**
     * Send only what changed, so untouched fields stay as they are on WhatsApp. Returns false when nothing changed.
     *
     * @param  array{about:string, address:string, description:string, email:string, vertical:string, websites:array<int,string>}  $new
     */
    public function save(WhatsappAccount $account, array $current, array $new, ?UploadedFile $photo): bool
    {
        $changes = array_filter($new, fn ($value, $field) => $value !== $current[$field], ARRAY_FILTER_USE_BOTH);
        if ($photo) {
            $mime = $photo->getMimeType();
            $changes['profile_picture_handle'] = $this->uploads->uploadSample(
                $account, $photo->getRealPath(), $mime, $mime === 'image/png' ? 'profile.png' : 'profile.jpg',
            );
        }
        if (! $changes) {
            return false;
        }
        $account->api()->post("{$account->phone_number_id}/whatsapp_business_profile", ['messaging_product' => 'whatsapp'] + $changes);

        return true;
    }

    /**
     * The live display name, and the new one waiting at Meta if there is one.
     *
     * @return array{current:?string, new:?string, state:?string} state: review, ready, declined or null
     */
    public function name(WhatsappAccount $account): array
    {
        $info = $account->api()->get($account->phone_number_id, ['fields' => 'verified_name,name_status,new_display_name,new_name_status']);
        $new = trim((string) ($info['new_display_name'] ?? '')) ?: null;

        return [
            'current' => $info['verified_name'] ?? $account->verified_name,
            'new' => $new,
            'state' => $new ? match ($info['new_name_status'] ?? null) {
                'APPROVED', 'AVAILABLE_WITHOUT_REVIEW' => 'ready',
                'DECLINED', 'EXPIRED' => 'declined',
                'NONE' => null,
                default => 'review',
            } : null,
        ];
    }

    public function requestName(WhatsappAccount $account, string $name): void
    {
        $account->api()->post($account->phone_number_id, ['new_display_name' => $name]);
    }

    /** Meta shows an approved name only after the number is registered again (within 14 days). */
    public function applyName(WhatsappAccount $account, ?string $pin): void
    {
        $pin = $pin ?: (string) $account->pin;
        $account->api()->registerPhone($account->phone_number_id, $pin);
        $account->update(['pin' => $pin]);
    }
}
