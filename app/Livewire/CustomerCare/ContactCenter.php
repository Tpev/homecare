<?php

namespace App\Livewire\CustomerCare;

use App\Livewire\Concerns\WithSmsAttachments;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\ContactCenter\ContactDirectory;
use App\Services\ContactCenter\ThreadHistory;
use App\Services\Messaging\LeadSmsService;
use App\Support\StaffAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Contact Center · Customer Success')]
class ContactCenter extends Component
{
    use WithSmsAttachments;

    public string $search = '';

    public bool $needsOnly = false;

    public string $smsBody = '';

    public string $contactName = '';

    public string $contactType = 'unknown';

    public string $matchKey = '';

    #[Locked]
    public ?int $anchorId = null;

    #[Locked]
    public ?int $seenIncomingId = null;

    #[Locked]
    public int $inboxPage = 1;

    #[Locked]
    public int $historyPage = 1;

    #[Locked]
    public bool $editing = false;

    #[Locked]
    public string $requestKey;

    #[Locked]
    public ?int $pendingMessageId = null;

    protected User $actor;

    public function boot(): void
    {
        $actor = auth()->user()?->fresh();
        abort_unless($actor?->canUseContactCenter() && StaffAccess::allowsUser($actor), 403);
        $this->actor = $actor;
    }

    public function mount(): void
    {
        $this->requestKey = (string) Str::uuid();
    }

    public function updatedSearch(): void
    {
        $this->search = Str::substr($this->search, 0, 120);
        $this->inboxPage = 1;
    }

    public function filter(bool $needsOnly): void
    {
        $this->needsOnly = $needsOnly;
        $this->inboxPage = 1;
    }

    public function pageInbox(int $page): void
    {
        $this->inboxPage = max(1, $page);
    }

    public function pageHistory(int $page): void
    {
        $this->historyPage = max(1, $page);
    }

    public function openThread(int $id): void
    {
        $this->anchorId = $id;
        $this->reset('seenIncomingId', 'historyPage', 'editing', 'contactName', 'contactType', 'matchKey',
            'smsBody', 'attachments', 'newAttachments', 'pendingMessageId');
        $this->requestKey = (string) Str::uuid();
        $this->resetValidation();
    }

    private function current(): SmsMessage
    {
        abort_unless($this->anchorId, 404);

        return app(ThreadHistory::class)->thread($this->anchorId);
    }

    public function setNeedsReply(bool $needsReply, ?int $displayedId = null): void
    {
        if ($this->editing || $this->historyPage !== 1) {
            return;
        }
        $thread = $this->current();
        // Only acknowledge the inbound messages in the operator's last rendered snapshot.
        // A text arriving between render and click must still reopen the conversation.
        $pair = ['line_phone' => $thread->line_phone, 'contact_phone' => $thread->contact_phone];
        $through = min($this->seenIncomingId ?? 0, $displayedId ?? $this->seenIncomingId ?? 0);
        DB::transaction(function () use ($pair, $needsReply, $through) {
            $table = DB::table('contact_center_threads')->where($pair);
            DB::table('contact_center_threads')->insertOrIgnore($pair + ['created_at' => now(), 'updated_at' => now()]);
            $state = (clone $table)->lockForUpdate()->firstOrFail();
            $table->update([
                'marked_needs_reply' => $needsReply,
                'resolved_through_id' => $needsReply ? $state->resolved_through_id
                    : max($state->resolved_through_id, $through),
                'updated_by' => $this->actor->id, 'updated_at' => now(),
            ]);
        });
    }

    public function editContact(ContactDirectory $directory): void
    {
        $phone = $this->current()->contact_phone;
        $contact = $directory->contacts([$phone], $this->actor)[$phone];
        $this->matchKey = $contact['key'];
        $this->contactName = $contact['name'] ?? '';
        $this->contactType = $contact['type'];
        $this->editing = true;
        $this->resetValidation(['contactName', 'contactType', 'matchKey']);
    }

    public function cancelEdit(): void
    {
        $this->editing = false;
    }

    public function saveContact(ContactDirectory $directory): void
    {
        abort_unless($this->editing, 409);
        $directory->save($this->current()->contact_phone, $this->actor, $this->matchKey,
            trim($this->contactName), $this->contactType);
        $this->editing = false;
    }

    public function resetContact(): void
    {
        abort_unless($this->editing, 409);
        DB::table('contact_center_contacts')->where('phone', $this->current()->contact_phone)->delete();
        $this->editing = false;
    }

    public function sendMessage(LeadSmsService $service): void
    {
        if ($this->pendingMessageId) {
            $this->refreshInbox();

            return;
        }
        $this->resetValidation();
        $sms = $service->sendFromContactCenter($this->actor, $this->current(), $this->smsBody,
            $this->requestKey, $this->attachments);
        $this->historyPage = 1;
        $this->showSendResult($sms);
    }

    public function refreshInbox(): void
    {
        if ($this->pendingMessageId) {
            $sms = SmsMessage::where('sent_by_user_id', $this->actor->id)->findOrFail($this->pendingMessageId);
            $this->showSendResult($sms);
        }
    }

    private function showSendResult(SmsMessage $sms): void
    {
        if ($sms->awaitingProviderConfirmation()) {
            $this->pendingMessageId = $sms->id;
            $this->requestKey = $sms->request_key;

            return;
        }
        $this->pendingMessageId = null;
        $this->requestKey = (string) Str::uuid();
        if (in_array($sms->status, [SmsMessage::STATUS_FAILED, SmsMessage::STATUS_UNDELIVERED], true)) {
            $this->addError('send', 'Message not delivered. Check the recipient and try again.');

            return;
        }
        $this->reset('smsBody', 'attachments', 'newAttachments');
        $this->dispatch('reply-sent');
    }

    public function render(ThreadHistory $history, ContactDirectory $directory, LeadSmsService $service): View
    {
        $term = trim($this->search);
        $phones = $term === '' ? [] : $directory->search($term, $this->actor);
        $threads = $history->inbox($term, $phones, $this->needsOnly, $this->inboxPage);
        if ($threads->isEmpty() && $this->inboxPage > 1) {
            $this->inboxPage = $threads->lastPage();
            $threads = $history->inbox($term, $phones, $this->needsOnly, $this->inboxPage);
        }

        // Keep the address of an open reply fixed even when polling reorders the list.
        $this->anchorId ??= $threads->first()?->id;
        $active = $this->anchorId ? ($threads->firstWhere('id', $this->anchorId) ?? $this->current()) : null;
        if (! $this->editing && $this->historyPage === 1) {
            $this->seenIncomingId = $active?->last_incoming_id;
        }
        $numbers = $threads->pluck('contact_phone');
        if ($active) {
            $numbers->push($active->contact_phone);
        }
        $contacts = $directory->contacts($numbers->unique()->values()->all(), $this->actor);
        $messages = $active ? $history->messages($this->anchorId, $this->historyPage) : null;

        return view('livewire.customer-care.contact-center', [
            'threads' => $threads, 'active' => $active, 'contacts' => $contacts,
            'contact' => $active ? $contacts[$active->contact_phone] : null,
            'messages' => $messages, 'canReply' => $active && $service->canReplyTo($active),
        ]);
    }
}
