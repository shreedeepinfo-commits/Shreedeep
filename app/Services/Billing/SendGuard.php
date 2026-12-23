<?php

namespace App\Services\Billing;

use App\Models\Workspace;
use App\Services\WhatsApp\CloudApiException;

/**
 * Every WhatsApp message (campaign, chat, chatbot, automation, API, test) passes here before it goes to Meta.
 * Only workspaces under the card rules are limited; everyone else is untouched.
 */
class SendGuard
{
    /** @return bool true when a trial message was counted and must be given back if the send fails */
    public static function reserve(int $workspaceId): bool
    {
        $workspace = Workspace::find($workspaceId);
        if (! $workspace?->requires_card) {
            return false;
        }
        if ($workspace->isExpired()) {
            throw new CloudApiException('Sending is paused because there is no active plan. Open Subscription to continue.', status: 402);
        }
        if (! $workspace->hasTrialMessageLimit()) {
            return false;
        }
        // One atomic update, so parallel campaign workers cannot pass the limit.
        $counted = Workspace::whereKey($workspaceId)->whereColumn('trial_messages_used', '<', 'trial_message_limit')->increment('trial_messages_used');
        if (! $counted) {
            throw new CloudApiException("Free trial limit of {$workspace->trial_message_limit} messages is used up. Start your paid plan to send more.", status: 402);
        }

        return true;
    }

    public static function release(int $workspaceId): void
    {
        Workspace::whereKey($workspaceId)->where('trial_messages_used', '>', 0)->decrement('trial_messages_used');
    }
}
