<?php

namespace App\Services\WaForms;

use App\Models\WaForm;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\CloudApiException;
use Illuminate\Support\Str;

/** Creates, publishes and stops forms on Meta. Every method throws CloudApiException when Meta refuses. */
class FormPublisher
{
    public function publish(WaForm $form): void
    {
        $account = $form->whatsappAccount ?? throw new CloudApiException('Choose the WhatsApp number for this form first.');
        if (! $account->waba_id) {
            throw new CloudApiException('This number has no WhatsApp Business account id. Reconnect it in WhatsApp Settings.');
        }
        $api = $account->api();
        $json = json_encode(FormDefinition::toFlowJson($form), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($form->meta_flow_id && $form->waba_id === $account->waba_id) {
            // An earlier try may have been published although its answer never reached us.
            $status = $api->get($form->meta_flow_id, ['fields' => 'id,status'])['status'] ?? 'DRAFT';
            if ($status !== 'DRAFT') {
                $this->saveStatus($form, $status);

                return;
            }
            $result = $api->uploadFlowJson($form->meta_flow_id, $json);
        } else {
            $result = $api->post("{$account->waba_id}/flows", [
                // Names must be unique in the WhatsApp Business account.
                'name' => $form->name.' #'.$form->id.'-'.Str::lower(Str::random(5)),
                'categories' => [$form->category],
                'flow_json' => $json,
            ]);
            $form->update([
                'meta_flow_id' => $result['id'] ?? throw new CloudApiException('Meta did not return a form id. Try again.'),
                'waba_id' => $account->waba_id,
            ]);
        }

        if ($errors = $result['validation_errors'] ?? []) {
            throw new CloudApiException('Meta did not accept the form: '.collect($errors)->map(fn ($e) => $e['message'] ?? $e['error'] ?? 'unknown problem')->unique()->take(3)->join(' '));
        }

        $api->post("{$form->meta_flow_id}/publish");
        $this->saveStatus($form, 'PUBLISHED');
    }

    /** Customers can no longer open the form. Meta does not allow undoing this. */
    public function stop(WaForm $form): void
    {
        $this->accountFor($form)->api()->post("{$form->meta_flow_id}/deprecate");
        $this->saveStatus($form, 'DEPRECATED');
    }

    public function refresh(WaForm $form): void
    {
        $status = $this->accountFor($form)->api()->get($form->meta_flow_id, ['fields' => 'id,status'])['status'] ?? null;
        if ($status) {
            $this->saveStatus($form, $status);
        }
    }

    public function deleteDraft(WaForm $form): void
    {
        if ($form->meta_flow_id) {
            $this->accountFor($form)->api()->delete($form->meta_flow_id);
        }
    }

    public function saveStatus(WaForm $form, string $metaStatus): void
    {
        $status = strtolower($metaStatus);
        if (! in_array($status, ['draft', 'published', 'throttled', 'blocked', 'deprecated'], true)) {
            return;
        }
        $form->update([
            'status' => $status, 'last_error' => null,
            'published_at' => $status === 'draft' ? null : ($form->published_at ?? now()),
        ]);
    }

    /** Any number of the same WhatsApp Business account can manage the form. */
    private function accountFor(WaForm $form): WhatsappAccount
    {
        return WhatsappAccount::withoutGlobalScopes()->where('workspace_id', $form->workspace_id)->where('waba_id', $form->waba_id)->first()
            ?? throw new CloudApiException('The WhatsApp number of this form is no longer connected.');
    }
}
