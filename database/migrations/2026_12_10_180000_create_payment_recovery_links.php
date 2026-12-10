<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_recovery_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('care_booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('family_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token');
            $table->string('purpose', 20);
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('fingerprint', 64);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->foreignId('sms_message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['care_booking_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_recovery_links');
    }
};
