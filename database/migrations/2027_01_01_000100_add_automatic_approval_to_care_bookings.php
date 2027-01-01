<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('care_bookings', function (Blueprint $table): void {
            // Deliberately no default or backfill. Old releases also create ineligible rows.
            $table->dateTime('auto_approval_enrolled_at')->nullable();
            $table->dateTime('auto_approval_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('care_bookings', function (Blueprint $table): void {
            $table->dropColumn(['auto_approval_enrolled_at', 'auto_approval_attempted_at']);
        });
    }
};
