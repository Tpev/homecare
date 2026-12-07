<?php

namespace App\Livewire\Admin;

use App\Models\SmsMessage;
use App\Services\Messaging\LeadSmsService;
use App\Services\Messaging\TwilioSmsClient;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class SmsInbox extends Component
{
    use \App\Livewire\Concerns\WithSmsAttachments;
    use WithPagination;

    #[Locked]
    public string $requestKey;

    #[Locked]
    public ?int $pendingMessageId = null;

    public string $q = '';

    public string $direction = 'all';

    public int $perPage = 25;

    public string $toPhone = '';

    public string $fromPhone = '';

    public string $messageBody = '';

    protected $queryString = [
        'q' => ['except' => ''],
        'direction' => ['except' => 'all'],
        'perPage' => ['except' => 25],
    ];

    public function mount(): void
    {
        $this->fromPhone = (string) config('services.twilio.sms_from');
        $this->requestKey = (string) Str::uuid();
    }

    public function updatingQ(): void
    {
        $this->resetPage();
    }

    public function updatingDirection(): void
    {
        $this->resetPage();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function replyTo(string $phone): void
    {
        $this->toPhone = TwilioSmsClient::normalizePhone($phone);
    }

    public function booted(): void
    {
        abort_unless(auth()->user()?->fresh()?->isAdministrator(), 403);
    }

    public function sendMessage(): void
    {
        $this->resetValidation();
        if ($this->pendingMessageId) {
            $this->refreshPendingMessage();

            return;
        }
        $this->validate([
            'toPhone' => ['required', 'string', 'max:40'],
            'fromPhone' => ['nullable', 'string', 'max:40'],
        ]);
        try {
            $message = app(LeadSmsService::class)->sendFromInbox(auth()->user(), $this->toPhone,
                $this->fromPhone ?: (string) config('services.twilio.sms_from'), $this->messageBody, $this->requestKey, $this->attachments);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $errors) {
                $this->addError(['smsBody' => 'messageBody', 'phone' => 'toPhone'][$field] ?? $field, $errors[0]);
            }

            return;
        }
        $this->showSendResult($message);
    }

    public function refreshPendingMessage(): void
    {
        if ($this->pendingMessageId) {
            $message = SmsMessage::where('sent_by_user_id', auth()->id())->findOrFail($this->pendingMessageId);
            $this->showSendResult($message);
        }
    }

    private function showSendResult(SmsMessage $message): void
    {
        if ($message->awaitingProviderConfirmation()) {
            $this->pendingMessageId = $message->id;
            $this->requestKey = $message->request_key;

            return;
        }
        $this->pendingMessageId = null;
        $this->requestKey = (string) Str::uuid();
        if (in_array($message->status, [SmsMessage::STATUS_FAILED, SmsMessage::STATUS_UNDELIVERED], true)) {
            $this->addError('send', 'The message could not be sent. '.$message->error_message);

            return;
        }
        $this->reset('messageBody', 'attachments', 'newAttachments');
        session()->flash('status', 'Message submitted to '.$message->to_phone.'. Check delivery status below.');
    }

    public function render(): View
    {
        $baseQuery = SmsMessage::query();

        $query = SmsMessage::query()
            ->with('sentBy:id,name,email')
            ->latest('created_at');

        if ($this->direction !== 'all') {
            $query->where('direction', $this->direction);
        }

        if (trim($this->q) !== '') {
            $term = trim($this->q);
            $query->where(function ($subQuery) use ($term) {
                $subQuery
                    ->where('from_phone', 'like', '%'.$term.'%')
                    ->orWhere('to_phone', 'like', '%'.$term.'%')
                    ->orWhere('body', 'like', '%'.$term.'%')
                    ->orWhere('twilio_sid', 'like', '%'.$term.'%');
            });
        }

        return view('livewire.admin.sms-inbox', [
            'messages' => $query->paginate($this->perPage),
            'summary' => [
                'incoming' => (clone $baseQuery)->where('direction', SmsMessage::DIRECTION_INCOMING)->count(),
                'outgoing' => (clone $baseQuery)->where('direction', SmsMessage::DIRECTION_OUTGOING)->count(),
                'failed' => (clone $baseQuery)->where('status', SmsMessage::STATUS_FAILED)->count(),
            ],
            'directionOptions' => [
                ['label' => 'All messages', 'value' => 'all'],
                ['label' => 'Received', 'value' => SmsMessage::DIRECTION_INCOMING],
                ['label' => 'Sent', 'value' => SmsMessage::DIRECTION_OUTGOING],
            ],
        ]);
    }
}
