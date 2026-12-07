<?php

namespace App\Livewire\Concerns;

use App\Services\Messaging\SmsMediaService;
use Livewire\WithFileUploads;

trait WithSmsAttachments
{
    use WithFileUploads;

    public array $attachments = [];

    public array $newAttachments = [];

    public function updatedNewAttachments(): void
    {
        if ($this->pendingMessageId) {
            $this->reset('newAttachments');

            return;
        }
        $files = array_merge($this->attachments, $this->newAttachments);
        $this->reset('newAttachments');
        $this->resetValidation(['attachments', 'attachments.*', 'newAttachments', 'newAttachments.*']);
        app(SmsMediaService::class)->describeUploads($files);
        $this->attachments = $files;
    }

    public function removeAttachment(int $index): void
    {
        if ($this->pendingMessageId) {
            return;
        }
        unset($this->attachments[$index]);
        $this->attachments = array_values($this->attachments);
        $this->resetValidation();
    }

    public function attachmentPreviews(): array
    {
        try {
            return app(SmsMediaService::class)->describeUploads($this->attachments);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return [];
        }
    }
}
