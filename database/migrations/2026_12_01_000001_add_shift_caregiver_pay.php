<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['care_requests', 'care_bookings', 'continuous_coverage_shifts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('caregiver_pay_override_cents')->nullable();
                $table->unsignedInteger('caregiver_pay_revision')->default(0);
                $table->uuid('caregiver_pay_key')->nullable()->index();
            });
        }
        foreach (['care_request_applications', 'care_request_invitations', 'continuous_coverage_shift_offers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('caregiver_accepted_rate_cents')->nullable();
                $table->string('caregiver_accepted_fee_policy')->nullable();
                $table->unsignedInteger('caregiver_pay_revision')->default(0);
            });
        }
        Schema::table('care_booking_payments', function (Blueprint $table) {
            $table->integer('platform_margin_cents')->nullable();
            $table->unsignedInteger('platform_contribution_cents')->default(0);
            $table->unsignedInteger('caregiver_pay_revision')->default(0);
        });
        Schema::create('caregiver_pay_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('caregiver_pay_key')->index();
            $table->string('target_type');
            $table->unsignedBigInteger('target_id');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('previous_rate_cents');
            $table->unsignedInteger('rate_cents');
            $table->unsignedInteger('override_cents')->nullable();
            $table->unsignedInteger('revision');
            $table->string('currency', 3)->default('usd');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['target_type', 'target_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caregiver_pay_changes');
        Schema::table('care_booking_payments', fn (Blueprint $table) => $table->dropColumn(['platform_margin_cents', 'platform_contribution_cents', 'caregiver_pay_revision']));
        foreach (['care_request_applications', 'care_request_invitations', 'continuous_coverage_shift_offers'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['caregiver_accepted_rate_cents', 'caregiver_accepted_fee_policy', 'caregiver_pay_revision']));
        }
        foreach (['care_requests', 'care_bookings', 'continuous_coverage_shifts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['caregiver_pay_key']);
                $table->dropColumn(['caregiver_pay_override_cents', 'caregiver_pay_revision', 'caregiver_pay_key']);
            });
        }
    }
};
