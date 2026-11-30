<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('care_requests', function (Blueprint $table) {
            $table->foreignId('replacement_for_booking_id')->nullable()->unique()
                ->constrained('care_bookings')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('care_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replacement_for_booking_id');
        });
    }
};
