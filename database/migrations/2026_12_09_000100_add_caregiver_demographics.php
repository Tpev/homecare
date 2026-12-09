<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('caregiver_profiles', function (Blueprint $table): void {
            $table->string('gender', 24)->nullable();
            // Existing profiles keep their original onboarding requirements.
            $table->unsignedTinyInteger('demographics_schema_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('caregiver_profiles', function (Blueprint $table): void {
            $table->dropColumn(['gender', 'demographics_schema_version']);
        });
    }
};
