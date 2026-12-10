<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_recovery_links', function (Blueprint $table) {
            $table->timestamp('default_card_consented_at')->nullable();
            $table->string('previous_default_payment_method_id')->nullable();
            $table->timestamp('default_card_saved_at')->nullable();
            $table->timestamp('default_card_superseded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_recovery_links', function (Blueprint $table) {
            $table->dropColumn(['default_card_consented_at', 'previous_default_payment_method_id',
                'default_card_saved_at', 'default_card_superseded_at']);
        });
    }
};
