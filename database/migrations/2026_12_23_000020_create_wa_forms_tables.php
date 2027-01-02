<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Meta "WhatsApp Flows": forms a customer fills inside WhatsApp. Not the chatbot flows in the flows table.
        Schema::create('wa_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained()->nullOnDelete(); // number it is published with
            $table->string('waba_id')->nullable()->index(); // the form can be sent from every number of this WhatsApp Business account
            $table->string('meta_flow_id')->nullable()->unique();
            $table->string('name', 60);
            $table->string('category', 30)->default('LEAD_GENERATION');
            $table->string('status', 20)->default('draft'); // draft, published, throttled, blocked, deprecated
            $table->text('intro')->nullable();
            $table->json('questions'); // [{type, label, required, options}], locked once published
            $table->string('submit_label', 35);
            $table->text('message'); // chat text above the button that opens the form
            $table->string('button', 30);
            $table->text('thank_you')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_form_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wa_form_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('phone', 32);
            $table->json('answers'); // {q1: "text", q2: ["A", "B"]}
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_form_responses');
        Schema::dropIfExists('wa_forms');
    }
};
