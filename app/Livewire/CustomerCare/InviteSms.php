<?php

namespace App\Livewire\CustomerCare;

use App\Models\SmsMessage;
use App\Services\CustomerCare\CareRequestSmsInvitation;
use App\Services\Messaging\LeadSmsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class InviteSms extends Component
{
    #[Locked]
    public int $careRequestId;

    #[Locked]
    public ?int $caregiverId = null;

    #[Locked]
    public bool $show = false;

    #[Locked]
    public array $preview = [];

    #[Locked]
    public string $requestKey = '';

    #[Locked]
    public ?int $messageId = null;

    #[Locked]
    public ?int $previousMessageId = null;

    public string $smsBody = '';

    public function mount(int $careRequestId): void
    {
        $this->careRequestId = $careRequestId;
        $this->authorizeRequest();
    }

    public function hydrate(): void
    {
        $this->authorizeRequest();
    }

    #[On('open-caregiver-sms-invite')]
    public function open(int $caregiverId): void
    {
        $this->authorizeRequest();
        $this->resetValidation();
        $this->reset('preview', 'smsBody', 'messageId', 'previousMessageId');
        $this->caregiverId = $caregiverId;
        $this->show = true;
        $this->requestKey = (string) Str::uuid();
        $action = DB::table('customer_care_actions')->where('care_request_id', $this->careRequestId)
            ->where('action', 'caregiver_sms_invitation')->where('metadata->caregiver_user_id', $caregiverId)->latest('id')->first();
        $this->previousMessageId = $action ? (json_decode($action->metadata, true)['sms_message_id'] ?? null) : null;
        $previous = $this->message($this->previousMessageId);
        if ($previous?->awaitingProviderConfirmation()) {
            $this->messageId = $previous->id;
            $this->smsBody = $previous->body;
            $this->preview = ['name' => $previous->caregiver?->name, 'phone' => $previous->to_phone];

            return;
        }
        $this->refreshPreview();
    }

    public function refreshPreview(): void
    {
        $this->authorizeRequest();
        if (! $this->caregiverId || $this->messageId) {
            return;
        }
        $this->resetValidation();
        try {
            $this->preview = app(CareRequestSmsInvitation::class)->preview(auth()->user(), $this->careRequestId, $this->caregiverId);
            $this->smsBody = $this->preview['body'];
        } catch (ValidationException $exception) {
            $this->addError('smsBody', $exception->validator->errors()->first());
        }
    }

    public function send(): void
    {
        $this->authorizeRequest();
        if ($this->messageId) {
            return;
        }
        $this->validate(['smsBody' => ['required', 'string', 'max:1600']]);
        abort_unless($this->caregiverId && isset($this->preview['fingerprint']), 422);
        $message = app(LeadSmsService::class)->sendForCareRequestInvitation(auth()->user(), $this->careRequestId,
            $this->caregiverId, $this->smsBody, $this->requestKey, $this->preview['fingerprint']);
        $this->messageId = $message->id;
        $this->smsBody = $message->body;
        $this->resetValidation();
    }

    public function close(): void
    {
        $this->show = false;
        $this->dispatch('caregiver-sms-invite-closed');
    }

    private function authorizeRequest(): void
    {
        abort_unless(auth()->user(), 403);
        app(CareRequestSmsInvitation::class)->request(auth()->user(), $this->careRequestId);
    }

    private function message(?int $id): ?SmsMessage
    {
        return $id ? SmsMessage::where('caregiver_user_id', $this->caregiverId)->find($id) : null;
    }

    public function render()
    {
        return view('livewire.customer-care.invite-sms', [
            'message' => $this->message($this->messageId),
            'previousMessage' => $this->message($this->previousMessageId),
        ]);
    }
}
