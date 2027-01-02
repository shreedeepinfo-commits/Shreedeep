<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Meta "WhatsApp Flow": a form the customer fills inside WhatsApp. (App\Models\Flow is the chatbot.) */
class WaForm extends Model
{
    use BelongsToWorkspace;

    /** Meta still delivers throttled flows, only slower. */
    public const SENDABLE = ['published', 'throttled'];

    protected $fillable = [
        'workspace_id', 'whatsapp_account_id', 'waba_id', 'meta_flow_id', 'name', 'category', 'status', 'intro', 'questions',
        'submit_label', 'message', 'button', 'thank_you', 'last_error', 'published_at',
    ];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['questions' => 'array', 'published_at' => 'datetime'];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(WaFormResponse::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isSendable(): bool
    {
        return $this->meta_flow_id && in_array($this->status, self::SENDABLE, true);
    }

    /** @return array{0: string, 1: string} label and badge classes */
    public function badge(): array
    {
        return match ($this->status) {
            'published' => ['● Live', 'bg-emerald-50 text-emerald-700'],
            'throttled' => ['Slowed by Meta', 'bg-amber-50 text-amber-700'],
            'blocked' => ['Blocked by Meta', 'bg-red-50 text-red-700'],
            'deprecated' => ['Stopped', 'bg-slate-100 text-slate-600'],
            default => ['Draft', 'bg-slate-100 text-slate-600'],
        };
    }
}
