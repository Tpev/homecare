<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fundraising_rounds', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('name', 120);
            $table->string('status', 16)->default('draft');
            $table->string('instrument', 24);
            // Round terms and non-binding reservations are whole US dollars.
            $table->unsignedBigInteger('target');
            $table->unsignedBigInteger('valuation');
            $table->decimal('discount', 4, 2)->nullable();
            $table->unsignedBigInteger('minimum');
            $table->timestamps(6);
        });

        Schema::create('fundraising_investors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('round_id', 36);
            $table->foreign('round_id')->references('id')->on('fundraising_rounds')->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('name', 120);
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('amount')->default(0);
            $table->text('note')->nullable();
            $table->timestamps(6);
            $table->unique(['round_id', 'email']);
            $table->index(['round_id', 'status', 'amount']);
        });

        Schema::create('fundraising_questions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('investor_id')->constrained('fundraising_investors')->cascadeOnDelete();
            $table->text('text');
            $table->text('answer')->nullable();
            $table->timestamps(6);
            $table->index(['investor_id', 'created_at']);
        });

        DB::table('fundraising_rounds')->insert([
            'id' => 'first',
            'name' => 'Pre-seed round',
            'status' => 'draft',
            'instrument' => 'post-money-safe',
            'target' => 350000,
            'valuation' => 8000000,
            'discount' => 20,
            'minimum' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('fundraising_questions');
        Schema::dropIfExists('fundraising_investors');
        Schema::dropIfExists('fundraising_rounds');
    }
};
