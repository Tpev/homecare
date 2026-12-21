<?php

namespace App\Console\Commands;

use App\Models\MemoryPlayer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneMemoryIdentities extends Command
{
    protected $signature = 'memories:prune';

    protected $description = 'Clear expired Play for Memories codes, sessions and abandoned guest profiles';

    public function handle(): int
    {
        DB::table('memory_sessions')->where('code_expires_at', '<=', now())->update([
            'code_hash' => null, 'code_expires_at' => null, 'inbox_hash' => null, 'attempts' => 0,
        ]);
        DB::table('memory_sessions')->where('expires_at', '<=', now())->delete();
        MemoryPlayer::whereNull('registered_at')->where('created_at', '<', now()->subDay())
            ->whereNotIn('id', DB::table('memory_sessions')->select('player_id'))->delete();

        return self::SUCCESS;
    }
}
