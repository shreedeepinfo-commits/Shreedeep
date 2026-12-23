<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** A monthly auto-debit on the customer's card. The card number itself stays with the gateway. */
class CardSubscription extends Model
{
    use BelongsToWorkspace;

    /** Statuses in which the gateway will still try to debit the card. */
    public const LIVE = ['trial', 'active', 'pending'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2', 'is_trial' => 'boolean',
            'starts_at' => 'datetime', 'authorized_at' => 'datetime', 'cancel_requested_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    public function planName(): string
    {
        return config("billing.plans.{$this->plan}.name", ucfirst($this->plan));
    }

    /** Monthly debits already paid by this workspace, over all its card subscriptions. */
    public function paidMonths(): int
    {
        return Payment::withoutGlobalScopes()->where('workspace_id', $this->workspace_id)
            ->whereNotNull('card_subscription_id')->where('status', 'paid')->count();
    }

    public function monthsLeftInCommitment(): int
    {
        return max(0, $this->min_months - $this->paidMonths());
    }

    /** The next automatic debit, or null when none will happen. */
    public function nextDebitAt(): ?Carbon
    {
        if (! $this->isLive() || ($this->cancel_requested_at && $this->monthsLeftInCommitment() === 0)) {
            return null;
        }

        return $this->status === 'trial' ? $this->starts_at : ($this->workspace?->plan_ends_at ?? $this->starts_at);
    }
}
