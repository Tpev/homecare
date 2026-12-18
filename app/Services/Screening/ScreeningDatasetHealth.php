<?php

namespace App\Services\Screening;

use App\Models\ScreeningDatasetImport;
use Illuminate\Support\Collection;

class ScreeningDatasetHealth
{
    /** The matcher and the diagnostics must agree about the active, ready imports. */
    public static function blocker(Collection $active): ?string
    {
        if ($active->isEmpty()) {
            return 'No active import';
        }
        if ($active->count() !== 1) {
            return 'Multiple active imports';
        }

        $import = $active->first();
        if (! $import->validated_at || ! $import->downloaded_at || $import->record_count < 1 || $import->downloaded_at->isFuture()) {
            return 'Invalid import';
        }

        return null;
    }

    public static function failureMessage(string $source): string
    {
        return "The {$source} dataset is missing or invalid. Screening requires one active, validated import.";
    }

    /** Recognize existing cases without putting arbitrary exception text in the alert. */
    public static function failedSource(?string $reason): ?string
    {
        foreach (config('screening.required_sources', ['nc_dac', 'nc_sbi']) as $source) {
            // Older cases keep their original error until an administrator reruns the search.
            if ($reason === self::failureMessage($source)
                || $reason === "The {$source} dataset is missing, invalid, or stale. Import a fresh validated snapshot before screening.") {
                return $source;
            }
        }

        return null;
    }

    /** Only read import metadata, never records, names or raw import errors. */
    public static function report(): array
    {
        $sources = config('screening.required_sources', ['nc_dac', 'nc_sbi']);
        $latest = ScreeningDatasetImport::selectRaw('MAX(id)')->whereIn('source', $sources)->groupBy('source');
        $imports = ScreeningDatasetImport::whereIn('source', $sources)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $latest))
            ->latest('id')->get(['id', 'source', 'status', 'is_active', 'record_count', 'validated_at', 'downloaded_at']);

        $report = [];
        foreach ($sources as $source) {
            $attempts = $imports->where('source', $source);
            $active = $attempts->where('is_active', true)->where('status', 'ready');
            $report[$source] = [
                'label' => strtoupper(str_replace('_', ' ', $source)),
                'blocker' => self::blocker($active),
                'downloaded_at' => $active->count() === 1 ? $active->first()->downloaded_at : null,
                'last_status' => $attempts->first()?->status,
            ];
        }

        return $report;
    }
}
