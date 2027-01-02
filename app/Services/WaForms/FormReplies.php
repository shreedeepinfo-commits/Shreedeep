<?php

namespace App\Services\WaForms;

use App\Models\Contact;
use App\Models\Message;
use App\Models\WaForm;
use App\Models\WaFormResponse;
use App\Models\WhatsappAccount;
use App\Services\Automations\AutomationEngine;
use App\Services\WhatsApp\CloudApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Handles the message WhatsApp sends when a customer submits a form. */
class FormReplies
{
    public static function isReply(array $incoming): bool
    {
        return ($incoming['interactive']['type'] ?? null) === 'nfm_reply' && ($incoming['interactive']['nfm_reply']['name'] ?? 'flow') === 'flow';
    }

    /** Sent with the form; Meta returns it with the answers. */
    public static function token(WaForm $form): string
    {
        return 'form-'.$form->id.'-'.Str::random(16);
    }

    /** The form this reply belongs to: by the message it answers, else by the token. Runs without a workspace scope. */
    public function findForm(WhatsappAccount $account, array $incoming): ?WaForm
    {
        $sent = ($id = $incoming['context']['id'] ?? null)
            ? Message::withoutGlobalScopes()->where('workspace_id', $account->workspace_id)->where('wamid', $id)->first()
            : null;
        $formId = $sent?->payload['wa_form_id'] ?? null;
        if (! $formId && preg_match('/^form-(\d+)-/', (string) ($this->response($incoming)['flow_token'] ?? ''), $m)) {
            $formId = (int) $m[1];
        }

        return $formId ? WaForm::withoutGlobalScopes()->where('workspace_id', $account->workspace_id)->find($formId) : null;
    }

    /** What the team sees in the chat. */
    public function summary(?WaForm $form, array $incoming): string
    {
        if (! $form) {
            return '[form] Submitted';
        }
        $response = new WaFormResponse(['answers' => FormDefinition::readAnswers($form, $this->response($incoming))]);
        $lines = collect($form->questions)->map(fn ($q, $i) => ($a = $response->answer($i)) !== '' ? $q['label'].': '.$a : null)->filter();

        return '[form] '.$form->name.($lines->isEmpty() ? '' : "\n".$lines->join("\n"));
    }

    public function record(WaForm $form, Contact $contact, Message $message, array $incoming): void
    {
        WaFormResponse::withoutGlobalScopes()->create([
            'workspace_id' => $form->workspace_id, 'wa_form_id' => $form->id, 'contact_id' => $contact->id, 'message_id' => $message->id,
            'phone' => $contact->phone, 'answers' => FormDefinition::readAnswers($form, $this->response($incoming)),
        ]);
    }

    public function sendThankYou(WaForm $form, WhatsappAccount $account, Contact $contact): void
    {
        $text = trim(AutomationEngine::personalise((string) $form->thank_you, $contact));
        if ($text === '') {
            return;
        }

        $result = $error = null;
        try {
            $result = $account->api()->sendText($account->phone_number_id, $contact->phone, $text);
        } catch (CloudApiException|ConnectionException $e) {
            Log::warning('Form thank-you failed', ['form' => $form->id, 'contact' => $contact->id, 'error' => $e->getMessage()]);
            $error = $e->getMessage();
        }

        Message::withoutGlobalScopes()->create([
            'workspace_id' => $account->workspace_id, 'whatsapp_account_id' => $account->id, 'contact_id' => $contact->id,
            'direction' => 'out', 'wamid' => $result['messages'][0]['id'] ?? null, 'phone' => $contact->phone,
            'type' => 'text', 'body' => $text, 'status' => $result ? 'sent' : 'failed',
            'error_message' => $result ? null : mb_strimwidth('Thank-you message could not be sent: '.$error, 0, 250, '…'),
            'sent_at' => $result ? now() : null, 'failed_at' => $result ? null : now(),
        ]);
    }

    private function response(array $incoming): array
    {
        $json = $incoming['interactive']['nfm_reply']['response_json'] ?? null;
        $data = is_string($json) ? json_decode($json, true) : $json;

        return is_array($data) ? $data : [];
    }
}
