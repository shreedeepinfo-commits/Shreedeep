<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappAccount;
use App\Services\Flows\FlowDefinition;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stored image / video / document files that the bot and automatic replies send.
 * Files live on the local disk under flow-media/{workspace}; each file is uploaded to Meta
 * once per number and the media id is reused for 25 days (Meta keeps it for 30).
 */
class MediaSender
{
    /** WhatsApp media type for a file name, or null when WhatsApp cannot send it. */
    public static function typeFor(string $filename): ?string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        foreach (FlowDefinition::MEDIA_RULES as $type => [$extensions]) {
            if (in_array($ext, $extensions, true)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Check and store an uploaded file.
     *
     * @return array{type: string, path: string, name: string, mime: string}|string the stored media, or an error for the user
     */
    public static function store(UploadedFile $file, int $workspaceId, ?string $type = null): array|string
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $type ??= self::typeFor('x.'.$ext);
        if (! $type || ! isset(FlowDefinition::MEDIA_RULES[$type])) {
            return 'WhatsApp can send only JPG/PNG images, MP4 videos, and PDF, Word, Excel or PowerPoint files.';
        }
        [$extensions, $maxKb] = FlowDefinition::MEDIA_RULES[$type];
        if (! in_array($ext, $extensions, true)) {
            return 'WhatsApp accepts only '.strtoupper(implode(', ', $extensions)).' for '.['image' => 'an image', 'video' => 'a video', 'document' => 'a file'][$type].'.';
        }
        if ($file->getSize() > $maxKb * 1024) {
            return ($type === 'document' ? 'File' : ucfirst($type)).' is too large for WhatsApp (max '.($maxKb / 1024).' MB).';
        }

        $path = $file->storeAs('flow-media/'.$workspaceId, Str::random(32).'.'.$ext, 'local');
        $name = Str::limit(preg_replace('/[^\pL\pN ._()-]+/u', '_', $file->getClientOriginalName()) ?: 'file.'.$ext, 120, '');

        return ['type' => $type, 'path' => $path, 'name' => $name, 'mime' => $file->getMimeType() ?: 'application/octet-stream'];
    }

    /** Send a stored file with an optional caption. Throws CloudApiException when it cannot be sent. */
    public function send(WhatsappAccount $account, string $to, string $type, array $media, string $caption = ''): array
    {
        $path = (string) ($media['path'] ?? '');
        $disk = Storage::disk('local');
        if ($path === '' || ! $disk->exists($path)) {
            throw new CloudApiException('The '.($type === 'document' ? 'file' : $type).' to send is missing. Upload it again.');
        }

        $api = $account->api();
        $name = (string) ($media['name'] ?? basename($path));
        $mime = (string) ($media['mime'] ?? '') ?: ($disk->mimeType($path) ?: 'application/octet-stream');
        $key = 'flow-media:'.$account->id.':'.sha1($path);
        $send = fn (string $mediaId) => $api->sendMedia($account->phone_number_id, $to, $type, $mediaId, $caption, $name);

        if ($cached = Cache::get($key)) {
            try {
                return $send($cached);
            } catch (CloudApiException $e) {
                if ($e->getCode() === 402) {
                    throw $e; // plan or trial limit, not a problem with the file
                }
                Cache::forget($key); // media id expired or was deleted: upload again below
            }
        }

        $mediaId = $api->uploadMedia($account->phone_number_id, $disk->path($path), $mime, $name);
        Cache::put($key, $mediaId, now()->addDays(25));

        return $send($mediaId);
    }
}
