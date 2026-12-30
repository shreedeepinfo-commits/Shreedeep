<?php

namespace App\Models;

use App\Services\Billing\Billing;
use App\Services\Billing\CardBilling;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Workspace extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'slug', 'owner_id', 'plan', 'plan_cycle', 'trial_ends_at', 'plan_ends_at', 'auto_assign', 'last_assigned_user_id',
        'billing_name', 'billing_gstin', 'billing_address', 'billing_state', 'billing_email', 'billing_phone',
        'reseller_id', 'auto_renew',
    ];

    protected function casts(): array
    {
        return ['trial_ends_at' => 'datetime', 'plan_ends_at' => 'datetime', 'suspended_at' => 'datetime', 'auto_assign' => 'boolean', 'requires_card' => 'boolean', 'auto_renew' => 'boolean', 'renew_failed_at' => 'datetime'];
    }

    public function reseller(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** trial, active, pending, no_card, expired or suspended: used by the super admin. */
    public function status(): string
    {
        return match (true) {
            $this->isSuspended() => 'suspended',
            $this->hasActivePlan() => 'active',
            $this->onTrial() => 'trial',
            $this->inBillingGrace() => 'pending',
            $this->needsFirstCard() => 'no_card',
            default => 'expired',
        };
    }

    /** Monthly value of the current paid plan (for MRR), before GST. */
    public function monthlyValue(): float
    {
        if (! $this->hasActivePlan()) {
            return 0;
        }

        return round(Billing::perMonth($this->plan, $this->plan_cycle ?: 'monthly'), 2);
    }

    // ---- Subscription ----

    /** A paid plan that has not run out yet. */
    public function hasActivePlan(): bool
    {
        return isset(config('billing.plans')[$this->plan]) && $this->plan_ends_at?->isFuture();
    }

    public function onTrial(): bool
    {
        return ! $this->hasActivePlan() && $this->trial_ends_at?->isFuture();
    }

    /** Neither a paid plan nor a trial: the panel is read-only until they renew. */
    public function isExpired(): bool
    {
        return ! $this->hasActivePlan() && ! $this->onTrial() && ! $this->inBillingGrace();
    }

    // ---- Card subscription (only when requires_card is set) ----

    /** The newest card subscription the bank approved. */
    public function cardSubscription(): ?CardSubscription
    {
        return $this->requires_card
            ? CardSubscription::withoutGlobalScopes()->where('workspace_id', $this->id)->whereNotNull('authorized_at')->latest('id')->first()
            : null;
    }

    /** The debit is due or being retried: the panel keeps working for a few days. */
    public function inBillingGrace(): bool
    {
        $sub = $this->cardSubscription();

        return $sub?->isLive()
            && collect([$this->plan_ends_at, $this->trial_ends_at, $sub->starts_at])->filter()->max()
                ->copy()->addDays((int) config('billing.card_trial.grace_days'))->isFuture();
    }

    /** Signed up and has not paid for a plan yet (or, with the card trial on, not added a card). */
    public function needsFirstCard(): bool
    {
        return $this->requires_card && ! $this->plan_ends_at && ! $this->trial_ends_at;
    }

    /** What a new customer has to do before anything can be sent. */
    public static function firstStep(): string
    {
        return CardBilling::enabled() ? 'Add your card or UPI to start your free trial.' : 'Choose a plan and pay to start using the panel.';
    }

    /** The trial message limit ends for good with the first paid month. */
    public function hasTrialMessageLimit(): bool
    {
        return $this->requires_card && $this->trial_message_limit !== null && $this->plan_ends_at === null;
    }

    /** Plan whose limits apply now. */
    public function planKey(): string
    {
        return $this->hasActivePlan() ? $this->plan : ($this->cardSubscription()?->plan ?? config('billing.trial_plan'));
    }

    /** Pipeline and follow-ups. Customers from before card billing keep them on every plan. */
    public function hasCrm(): bool
    {
        return ! $this->requires_card || config("billing.plans.{$this->planKey()}.crm", false);
    }

    public function planName(): string
    {
        return $this->hasActivePlan() ? config("billing.plans.{$this->plan}.name") : match (true) {
            $this->onTrial() => 'Free trial',
            $this->inBillingGrace() => $this->cardSubscription()->planName(),
            $this->needsFirstCard() => 'No plan yet',
            default => 'Expired',
        };
    }

    /** When the current plan or trial ends. */
    public function accessEndsAt(): ?\Illuminate\Support\Carbon
    {
        return $this->hasActivePlan() ? $this->plan_ends_at : $this->trial_ends_at;
    }

    public function daysLeft(): int
    {
        $end = $this->accessEndsAt();

        return $end && $end->isFuture() ? (int) ceil(now()->diffInSeconds($end) / 86400) : 0;
    }

    /** null = unlimited */
    public function limit(string $key): ?int
    {
        return config("billing.plans.{$this->planKey()}.limits.{$key}");
    }

    public function usage(string $key): int
    {
        return match ($key) {
            'numbers' => WhatsappAccount::withoutGlobalScopes()->where('workspace_id', $this->id)->count(),
            'members' => $this->users()->count() + TeamInvitation::withoutGlobalScopes()->where('workspace_id', $this->id)->where('expires_at', '>', now())->count(),
            'contacts' => Contact::withoutGlobalScopes()->where('workspace_id', $this->id)->count(),
            'flows' => Flow::withoutGlobalScopes()->where('workspace_id', $this->id)->count(),
            default => 0,
        };
    }

    /** Room left under a limit (null = unlimited). */
    public function remaining(string $key): ?int
    {
        $limit = $this->limit($key);

        return $limit === null ? null : max(0, $limit - $this->usage($key));
    }

    public function canAdd(string $key, int $count = 1): bool
    {
        $left = $this->remaining($key);

        return $left === null || $left >= $count;
    }

    public function limitMessage(string $key): string
    {
        return 'Your plan allows only '.number_format((int) $this->limit($key)).' '
            .strtolower(config("billing.limit_labels.{$key}")).'. Upgrade your plan to add more.';
    }

    protected static function booted(): void
    {
        static::creating(function (Workspace $workspace) {
            if (! $workspace->slug) {
                $base = Str::slug($workspace->name) ?: 'workspace';
                $workspace->slug = $base.'-'.Str::lower(Str::random(6));
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_user')->withPivot('role')->withTimestamps();
    }

    /** Next agent for round-robin chat assignment (agents first; admins and owner if there are no agents). */
    public function nextAgent(): ?User
    {
        $members = $this->users()->orderBy('users.id')->get();
        $pool = $members->filter(fn (User $u) => $u->pivot->role === 'agent')->values();
        if ($pool->isEmpty()) {
            $pool = $members;
        }
        if ($pool->isEmpty()) {
            return null;
        }

        return $pool->first(fn (User $u) => $u->id > (int) $this->last_assigned_user_id) ?? $pool->first();
    }
}
