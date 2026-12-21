<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memory_players', function (Blueprint $table) {
            $table->id();
            $table->string('email', 254)->nullable()->unique();
            $table->string('name', 24)->nullable();
            $table->string('name_key', 72)->nullable()->unique();
            $table->string('avatar', 16)->default('flowers');
            $table->boolean('listed')->default(false);
            $table->timestamp('registered_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('memory_sessions', function (Blueprint $table) {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('player_id')->constrained('memory_players')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->char('inbox_hash', 64)->nullable();
            $table->string('code_hash')->nullable();
            $table->timestamp('code_expires_at')->nullable()->index();
            $table->unsignedTinyInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_sessions');
        Schema::dropIfExists('memory_players');
    }
};
