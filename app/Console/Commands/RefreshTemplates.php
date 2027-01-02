<?php

namespace App\Console\Commands;

use App\Models\MessageTemplate;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\TemplateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshTemplates extends Command
{
    protected $signature = 'templates:refresh {--pending : Only accounts with a template still in review}';

    protected $description = 'Copy template status and category from Meta, in case a webhook was missed or Meta changed the category';

    public function handle(TemplateService $service): void
    {
        $accountIds = MessageTemplate::withoutGlobalScopes()
            ->when($this->option('pending'), fn ($q) => $q->inReview())->distinct()->pluck('whatsapp_account_id');

        foreach (WhatsappAccount::withoutGlobalScopes()->whereIn('id', $accountIds)->get() as $account) {
            try {
                $service->refreshStatuses($account);
            } catch (Throwable $e) {
                // One customer's expired token must not stop the others.
                Log::warning('Template refresh failed', ['whatsapp_account_id' => $account->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
