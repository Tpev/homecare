<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DeleteCaregiverAccountFiles implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** @param array<string, array<int, string>> $pathsByDisk */
    public function __construct(public array $pathsByDisk) {}

    public function handle(): void
    {
        foreach ($this->pathsByDisk as $disk => $paths) {
            if (! Storage::disk($disk)->delete($paths)) {
                throw new RuntimeException('Caregiver account file cleanup failed on disk '.$disk.'.');
            }
        }
    }
}
