<?php

namespace App\Console\Commands;

use App\Models\WhatsappAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshNumbers extends Command
{
    protected $signature = 'whatsapp:refresh-numbers';

    protected $description = 'Copy quality rating and messaging limit of every connected number from Meta';

    public function handle(): void
    {
        foreach (WhatsappAccount::withoutGlobalScopes()->where('status', 'connected')->get() as $account) {
            try {
                $account->copyDetails($account->api()->phoneNumber($account->phone_number_id));
            } catch (Throwable $e) {
                // One customer's expired token must not stop the others.
                Log::warning('Number refresh failed', ['whatsapp_account_id' => $account->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
