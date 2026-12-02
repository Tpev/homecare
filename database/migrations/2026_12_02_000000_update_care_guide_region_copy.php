<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve the category URL and any independently edited descriptions.
        DB::table('content_categories')
            ->where('slug', 'triangle-care-guides')
            ->where('name', 'Triangle care guides')
            ->update(['name' => 'North Carolina care guides']);

        DB::table('content_categories')
            ->where('slug', 'triangle-care-guides')
            ->where('description', 'Reviewed LoLo Care guidance about triangle care guides.')
            ->update(['description' => 'Reviewed LoLo Care guidance about north carolina care guides.']);
    }

    public function down(): void
    {
        DB::table('content_categories')
            ->where('slug', 'triangle-care-guides')
            ->where('name', 'North Carolina care guides')
            ->update(['name' => 'Triangle care guides']);

        DB::table('content_categories')
            ->where('slug', 'triangle-care-guides')
            ->where('description', 'Reviewed LoLo Care guidance about north carolina care guides.')
            ->update(['description' => 'Reviewed LoLo Care guidance about triangle care guides.']);
    }
};
