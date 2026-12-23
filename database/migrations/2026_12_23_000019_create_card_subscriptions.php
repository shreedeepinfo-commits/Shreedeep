<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('requires_card')->default(false); // signed up under the card trial rules
            $table->unsignedInteger('trial_message_limit')->nullable(); // null = no limit
            $table->unsignedInteger('trial_messages_used')->default(0);
        });

        Schema::create('card_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway', 10); // razorpay, test
            $table->string('gateway_id')->nullable()->unique();
            $table->string('plan', 20);
            $table->decimal('amount', 10, 2); // per month, before GST
            $table->decimal('tax', 10, 2);
            $table->decimal('total', 10, 2);
            $table->string('status', 12)->default('created'); // created, trial, active, pending, halted, cancelled
            $table->boolean('is_trial')->default(false);
            $table->unsignedSmallInteger('min_months')->default(0); // commitment shown to the customer when they signed up
            $table->timestamp('starts_at'); // first debit
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable(); // stop after the minimum months
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('last_event_at')->default(0); // gateway time of the newest status event
            $table->string('card', 40)->nullable(); // "Visa 1111"
            $table->string('manage_url')->nullable(); // Razorpay page to change the card
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('card_subscription_id')->nullable()->constrained()->nullOnDelete();
        });

        // Razorpay needs one plan object per price; made on first use.
        Schema::create('gateway_plans', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique(); // key id + plan + amount in paise
            $table->string('gateway_plan_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_plans');
        Schema::table('payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('card_subscription_id'));
        Schema::dropIfExists('card_subscriptions');
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn(['requires_card', 'trial_message_limit', 'trial_messages_used']));
    }
};
