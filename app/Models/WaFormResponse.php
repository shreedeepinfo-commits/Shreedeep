<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaFormResponse extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['workspace_id', 'wa_form_id', 'contact_id', 'message_id', 'phone', 'answers'];

    protected function casts(): array
    {
        return ['answers' => 'array'];
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(WaForm::class, 'wa_form_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** One answer as text; several choices are joined with commas. */
    public function answer(int $index): string
    {
        $value = $this->answers[WaFormResponse::key($index)] ?? '';

        return is_array($value) ? implode(', ', $value) : (string) $value;
    }

    /** Field name of the question at this position, in Meta's form and in saved answers. */
    public static function key(int $index): string
    {
        return 'q'.($index + 1);
    }
}
