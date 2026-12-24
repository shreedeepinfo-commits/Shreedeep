<?php

namespace App\Services\WaForms;

use App\Models\WaForm;
use App\Models\WaFormResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Question types, ready-made forms, and the translation to and from Meta's Flow JSON. */
class FormDefinition
{
    /** Newest version Meta recommends for publishing and sending. */
    public const JSON_VERSION = '7.3';

    /** type => label in the editor */
    public const TYPES = [
        'text' => 'Short answer',
        'textarea' => 'Long answer',
        'number' => 'Number',
        'phone' => 'Phone number',
        'email' => 'Email',
        'date' => 'Date',
        'choice' => 'Choose one',
        'checkbox' => 'Choose many',
    ];

    public const CHOICE_TYPES = ['choice', 'checkbox'];

    public const CATEGORIES = [
        'LEAD_GENERATION' => 'Lead form',
        'APPOINTMENT_BOOKING' => 'Appointment booking',
        'SURVEY' => 'Survey or feedback',
        'CONTACT_US' => 'Contact us',
        'CUSTOMER_SUPPORT' => 'Customer support',
        'SIGN_UP' => 'Sign up',
        'OTHER' => 'Other',
    ];

    public const MAX_QUESTIONS = 20;

    public const MAX_OPTIONS = 20;

    /** Longer lists of "choose one" options are shown as a dropdown. */
    private const RADIO_OPTIONS = 8;

    public static function starters(): array
    {
        $q = fn (string $type, string $label, bool $required = true, array $options = []) => compact('type', 'label', 'required', 'options');

        return [
            'lead' => ['Lead form', 'Collect name, city and what the customer needs.', [
                'name' => 'Enquiry form', 'category' => 'LEAD_GENERATION', 'intro' => 'Tell us what you need and our team will contact you.',
                'questions' => [
                    $q('text', 'Your name'), $q('phone', 'Phone number'), $q('text', 'City', false),
                    $q('choice', 'What are you looking for?', true, ['Price details', 'Product demo', 'Something else']),
                    $q('textarea', 'Anything else?', false),
                ],
                'submit_label' => 'Send', 'message' => 'Please fill this short form and our team will contact you.', 'button' => 'Fill the form',
                'thank_you' => 'Thank you {{name}}! We have received your details and will contact you soon.',
            ]],
            'booking' => ['Appointment request', 'Let customers ask for a date and time.', [
                'name' => 'Book an appointment', 'category' => 'APPOINTMENT_BOOKING', 'intro' => 'Choose a date and time that suits you.',
                'questions' => [
                    $q('text', 'Your name'), $q('date', 'Preferred date'),
                    $q('choice', 'Preferred time', true, ['Morning (10 AM to 1 PM)', 'Afternoon (1 PM to 4 PM)', 'Evening (4 PM to 7 PM)']),
                    $q('textarea', 'Reason for visit', false),
                ],
                'submit_label' => 'Request booking', 'message' => 'Tap below to choose your appointment date and time.', 'button' => 'Book now',
                'thank_you' => 'Thank you {{name}}! We have received your request and will confirm your appointment here.',
            ]],
            'feedback' => ['Feedback', 'Ask how the service was after a sale.', [
                'name' => 'Feedback form', 'category' => 'SURVEY', 'intro' => 'It takes less than a minute.',
                'questions' => [
                    $q('choice', 'How was our service?', true, ['Excellent', 'Good', 'Average', 'Poor']),
                    $q('checkbox', 'What did you like?', false, ['Quality', 'Price', 'Support', 'Fast delivery']),
                    $q('textarea', 'What can we improve?', false),
                ],
                'submit_label' => 'Send feedback', 'message' => 'How did we do? Please share your feedback.', 'button' => 'Give feedback',
                'thank_you' => 'Thank you for your feedback, {{name}}!',
            ]],
        ];
    }

    public static function blank(): array
    {
        return [
            'name' => '', 'category' => 'LEAD_GENERATION', 'intro' => '',
            'questions' => [['type' => 'text', 'label' => 'Your name', 'required' => true, 'options' => []]],
            'submit_label' => 'Send', 'message' => 'Please fill this short form.', 'button' => 'Open form',
            'thank_you' => 'Thank you! We have received your details.',
        ];
    }

    /**
     * Clean questions sent by the editor.
     *
     * @return array{0: array, 1: string[]} questions and errors for the user
     */
    public static function clean(mixed $questions): array
    {
        if (! is_array($questions) || ! $questions) {
            return [[], ['Add at least one question.']];
        }
        if (count($questions) > self::MAX_QUESTIONS) {
            return [[], ['A form can have up to '.self::MAX_QUESTIONS.' questions.']];
        }

        $clean = $errors = [];
        foreach (array_values($questions) as $i => $question) {
            $n = $i + 1;
            $question = is_array($question) ? $question : [];
            $type = $question['type'] ?? null;
            $label = self::text($question['label'] ?? '');
            if (! is_string($type) || ! isset(self::TYPES[$type])) {
                $errors[] = "Question {$n}: choose an answer type.";

                continue;
            }
            if ($label === '' || mb_strlen($label) > 80) {
                $errors[] = "Question {$n}: write the question in 1 to 80 characters.";
            }

            $options = [];
            if (in_array($type, self::CHOICE_TYPES, true)) {
                $options = collect(is_array($question['options'] ?? null) ? $question['options'] : [])
                    ->map(fn ($o) => self::text($o))->filter(fn ($o) => $o !== '')->values();
                if ($options->count() < 2 || $options->count() > self::MAX_OPTIONS) {
                    $errors[] = "Question {$n}: add 2 to ".self::MAX_OPTIONS.' options.';
                }
                if ($options->contains(fn ($o) => mb_strlen($o) > 30)) {
                    $errors[] = "Question {$n}: each option can have up to 30 characters.";
                }
                if ($options->unique(fn ($o) => mb_strtolower($o))->count() !== $options->count()) {
                    $errors[] = "Question {$n}: two options are the same.";
                }
                $options = $options->all();
            }
            $clean[] = ['type' => $type, 'label' => $label, 'required' => (bool) ($question['required'] ?? false), 'options' => $options];
        }

        return [$clean, $errors];
    }

    /** Meta Flow JSON: one screen that sends its answers back to the chat, so no server endpoint is needed. */
    public static function toFlowJson(WaForm $form): array
    {
        $children = [];
        if (trim((string) $form->intro) !== '') {
            $children[] = ['type' => 'TextBody', 'text' => self::literal($form->intro)];
        }
        $payload = [];
        foreach ($form->questions as $i => $question) {
            $key = WaFormResponse::key($i);
            array_push($children, ...self::components($key, $question));
            $payload[$key] = '${form.'.$key.'}';
        }
        $children[] = [
            'type' => 'Footer', 'label' => self::literal($form->submit_label),
            'on-click-action' => ['name' => 'complete', 'payload' => $payload],
        ];

        return ['version' => self::JSON_VERSION, 'screens' => [[
            'id' => 'FORM', 'title' => self::literal(Str::limit($form->name, 29, '…')), 'terminal' => true, 'success' => true,
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [['type' => 'Form', 'name' => 'form', 'children' => $children]]],
        ]]];
    }

    /** Read the customer's submitted values; option ids become the option text. */
    public static function readAnswers(WaForm $form, array $response): array
    {
        $answers = [];
        foreach ($form->questions as $i => $question) {
            $key = WaFormResponse::key($i);
            $value = $response[$key] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $option = fn ($id) => (preg_match('/^o(\d+)$/', (string) $id, $m) ? $question['options'][(int) $m[1]] ?? null : null) ?? mb_substr((string) $id, 0, 200);
            $answers[$key] = match ($question['type']) {
                'choice' => is_scalar($value) ? $option($value) : null,
                'checkbox' => array_values(array_map($option, array_filter((array) $value, 'is_scalar'))),
                'date' => is_scalar($value) ? self::date((string) $value) : null,
                default => is_scalar($value) ? mb_substr((string) $value, 0, 2000) : null,
            };
        }

        return array_filter($answers, fn ($a) => $a !== null);
    }

    private static function components(string $key, array $question): array
    {
        $type = $question['type'];
        $dropdown = $type === 'choice' && count($question['options']) > self::RADIO_OPTIONS;
        // Meta cuts component labels short, so a longer question goes above its field as text.
        [$limit, $short] = match (true) {
            $dropdown => [20, 'Choose one'],
            $type === 'choice' => [30, 'Choose one'],
            $type === 'checkbox' => [30, 'Choose one or more'],
            $type === 'date' => [40, 'Choose a date'],
            default => [20, 'Your answer'],
        };
        $label = self::literal($question['label']);
        $components = [];
        if (mb_strlen($label) > $limit) {
            $components[] = ['type' => 'TextBody', 'text' => $label];
            $label = $short;
        }

        $field = ['name' => $key, 'label' => $label, 'required' => $question['required']];
        $options = fn () => array_map(fn ($i, $o) => ['id' => 'o'.$i, 'title' => self::literal($o)], array_keys($question['options']), $question['options']);
        $components[] = match ($type) {
            'textarea' => ['type' => 'TextArea'] + $field + ['max-length' => 600],
            'date' => ['type' => 'DatePicker'] + $field,
            'choice' => ['type' => $dropdown ? 'Dropdown' : 'RadioButtonsGroup'] + $field + ['data-source' => $options()],
            'checkbox' => ['type' => 'CheckboxGroup'] + $field + ['data-source' => $options()],
            default => ['type' => 'TextInput', 'input-type' => $type] + $field,
        };

        return $components;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '') : '';
    }

    /** Flow JSON treats ${...} and `...` as expressions; typed text must stay plain text. */
    private static function literal(string $text): string
    {
        return strtr(trim($text), ['${' => '$ {', '`' => "'"]);
    }

    private static function date(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? Carbon::parse($value)->format('d M Y') : mb_substr($value, 0, 40);
    }
}
