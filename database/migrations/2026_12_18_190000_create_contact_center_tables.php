<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_center_threads', function (Blueprint $table) {
            $table->id();
            $table->string('line_phone', 64);
            $table->string('contact_phone', 64);
            $table->unique(['line_phone', 'contact_phone']);
            $table->unsignedBigInteger('resolved_through_id')->nullable();
            $table->boolean('marked_needs_reply')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('contact_center_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 64)->unique();
            $table->string('name', 120)->nullable();
            $table->string('type', 24);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_center_contacts');
        Schema::dropIfExists('contact_center_threads');
    }
};
