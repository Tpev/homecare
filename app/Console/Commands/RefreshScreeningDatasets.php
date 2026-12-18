<?php

namespace App\Console\Commands;

use App\Services\Screening\ScreeningDatasetHealth;
use Illuminate\Console\Command;

class RefreshScreeningDatasets extends Command
{
    protected $signature = 'screening:refresh-datasets {--check : Report source readiness without downloading or changing anything}';

    protected $description = 'Download and import every required public screening source';

    public function handle(): int
    {
        if ($this->option('check')) {
            return $this->checkSources();
        }

        $failed = false;
        foreach (config('screening.required_sources', ['nc_dac', 'nc_sbi']) as $source) {
            $failed = $this->call('screening:import', ['source' => $source]) !== self::SUCCESS || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkSources(): int
    {
        $report = ScreeningDatasetHealth::report();
        $this->line('Automatic refresh '.(config('screening.auto_refresh_enabled') ? 'enabled' : 'disabled').'.');
        if (! $report) {
            $this->error('No required screening sources are configured.');

            return self::FAILURE;
        }

        $rows = [];
        $blocked = false;
        foreach ($report as $source => $data) {
            $blocked = $blocked || $data['blocker'] !== null;
            $rows[] = [$source, $data['blocker'] ?? 'Ready', $data['downloaded_at']?->toIso8601String() ?? '—', $data['last_status'] ?? '—'];
        }
        $this->table(['Source', 'Search status', 'Active download time', 'Latest attempt'], $rows);

        return $blocked ? self::FAILURE : self::SUCCESS;
    }
}
