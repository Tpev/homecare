<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memory_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('player_id')->constrained('memory_players')->cascadeOnDelete();
            $table->date('day')->index();
            $table->unsignedTinyInteger('game');
            $table->string('source', 16)->nullable();
            $table->unsignedInteger('starts')->default(0);
            $table->unsignedInteger('finishes')->default(0);
            $table->unsignedTinyInteger('score')->nullable();
            $table->unsignedInteger('streak')->default(0);
            $table->unsignedTinyInteger('bonus')->default(0);
            $table->unique(['player_id', 'day']);
        });

        Schema::create('memory_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('player_id')->constrained('memory_players')->cascadeOnDelete();
            $table->date('day')->index();
            $table->string('action', 16);
            $table->unique(['player_id', 'day', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_actions');
        Schema::dropIfExists('memory_days');
    }
};
