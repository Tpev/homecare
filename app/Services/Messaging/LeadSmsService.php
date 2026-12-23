<?php

namespace App\Services\Messaging;

use App\Exceptions\Messaging\TwilioSmsRejectedException;
use App\Jobs\SendIncomingSmsAlert;
use App\Models\Lead;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\ContactCenter\ThreadHistory;
use App\Services\Screening\CaregiverWorkEligibility;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class LeadSmsService
{
    public function __construct(private CrmSmsHistory $history) {}

    public function send(Lead|User $recipient, User $actor, string $body, string $requestKey, array $uploads = [], ?string $expectedPhone = null): SmsMessage
    {
        return $this->sendToRecipient($recipient, $actor, $body, $requestKey, uploads: $uploads, expectedPhone: $expectedPhone);
    }

    public function sendFromInbox(User $actor, string $to, string $from, string $body, string $requestKey, array $uploads = []): SmsMessage
    {
        $actor = $actor->fresh();
        abort_unless($actor?->isAdministrator(), 403);
        $to = TwilioSmsClient::normalizePhone($to);
        // The inbox cannot bypass an existing lead's do-not-contact restriction.
        if (Lead::where('sms_phone', $to)->whereNotNull('do_not_contact_at')->exists()) {
            throw ValidationException::withMessages(['send' => 'This contact is marked do not contact.']);
        }

        return $this->sendRecorded(null, null, $actor, trim($body), $to, TwilioSmsClient::normalizePhone($from), $requestKey, $uploads);
    }

    public function canReplyTo(SmsMessage $anchor): bool
    {
        return $this->replyPhones($anchor) !== null;
    }

    public function sendFromContactCenter(User $actor, SmsMessage $anchor, string $body, string $requestKey, array $attachments = []): SmsMessage
    {
        $actor = $actor->fresh();
        abort_unless($actor?->canUseContactCenter() && StaffAccess::allowsUser($actor), 403);

        // A reply always uses the persisted endpoints, even if a CRM phone or contact label changes.
        $stored = SmsMessage::findOrFail($anchor->getKey());
        $phones = $this->replyPhones($stored);
        if (! $phones || $phones !== $this->replyPhones($anchor)) {
            throw ValidationException::withMessages(['send' => 'This conversation is unavailable for replies on the configured SMS line.']);
        }
        [$from, $to] = $phones;
        if (Lead::whereNotNull('do_not_contact_at')->where(function ($query) use ($stored, $to) {
            $query->where('sms_phone', $to)
                ->orWhere(fn ($legacy) => $legacy->whereNull('sms_phone')->whereRaw(ThreadHistory::canonicalPhoneSql('phone').' = ?', [$to]));
            if ($stored->lead_id) {
                $query->orWhere('id', $stored->lead_id);
            }
        })->exists()) {
            throw ValidationException::withMessages(['send' => 'This contact is marked do not contact.']);
        }

        // A STOP may predate a CRM match, so check the phone pair independently of the contact.
        $preference = app(ThreadHistory::class)->forPair($from, $to)
            ->where('direction', SmsMessage::DIRECTION_INCOMING)
            ->whereIn(DB::raw('UPPER(TRIM(body))'), ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'START', 'UNSTOP'])
            ->orderByRaw('COALESCE(received_at, created_at) DESC')->orderByDesc('id')->value('body');
        if ($preference !== null && ! in_array(strtoupper(trim($preference)), ['START', 'UNSTOP'], true)) {
            throw ValidationException::withMessages(['send' => 'This number has opted out of text messages.']);
        }

        return $this->sendRecorded(null, null, $actor, trim($body), $to, $from, $requestKey, $attachments, caregiverOnly: false);
    }

    /** @return array{string, string}|null LoLo line followed by the external number. */
    private function replyPhones(SmsMessage $anchor): ?array
    {
        if (! in_array($anchor->direction, [SmsMessage::DIRECTION_INCOMING, SmsMessage::DIRECTION_OUTGOING], true)) {
            return null;
        }
        // The general phone normalizer strips letters. Never turn a channel address into a different SMS thread.
        foreach ([$anchor->from_phone, $anchor->to_phone] as $phone) {
            if (! preg_match('~^\+?[0-9 ()/\.\-\t\x{00A0}]+$~uD', trim((string) $phone))) {
                return null;
            }
        }
        $incoming = $anchor->direction === SmsMessage::DIRECTION_INCOMING;
        $from = TwilioSmsClient::validPhone($incoming ? $anchor->to_phone : $anchor->from_phone);
        $to = TwilioSmsClient::validPhone($incoming ? $anchor->from_phone : $anchor->to_phone);

        return $from && $to && $from !== $to && $from === TwilioSmsClient::validPhone(config('services.twilio.sms_from'))
            ? [$from, $to] : null;
    }

    public function sendPaymentRecovery(User $actor, \App\Models\PaymentRecoveryLink $link, string $body, string $requestKey): SmsMessage
    {
        \App\Services\CustomerCare\CustomerCareAccess::authorize($actor);
        $recovery = app(\App\Services\Payments\PaymentRecoveryService::class);
        if ($recovery->state($link->fresh()) !== 'ready' || ! str_contains($body, $recovery->url($link))) {
            throw ValidationException::withMessages(['smsBody' => 'Keep the active payment recovery link in the message.']);
        }
        $family = $link->booking->family;
        $to = TwilioSmsClient::normalizePhone((string) $family->phone);
        if (Lead::where('sms_phone', $to)->whereNotNull('do_not_contact_at')->exists()) {
            throw ValidationException::withMessages(['smsBody' => 'This contact is marked do not contact. You can copy the link instead.']);
        }
        $lead = Lead::where('family_account_id', $link->family_account_id)->where('sms_phone', $to)->first();
        $message = $this->sendRecorded($lead, $lead ? 'lead_id' : null, $actor, trim($body), $to,
            TwilioSmsClient::normalizePhone((string) config('services.twilio.sms_from')), $requestKey, [], linkByPhone: false);
        $link->update(['sms_message_id' => $message->id]);

        return $message;
    }

    /** Narrow staff-only entry point; general caregiver CRM permission is unchanged. */
    public function sendForCareRoster(User $recipient, User $actor, \App\Models\CareRequest $request, string $body, string $requestKey): SmsMessage
    {
        \App\Services\CustomerCare\CareRosterAccess::authorize($actor, $request);
        $state = app(\App\Services\CustomerCare\CareRosterEvidence::class)->state($request->fresh(), $recipient->fresh());
        if (! $state['sms_allowed'] || $state['blocked_reason'] || $state['action'] !== 'follow_up') {
            throw ValidationException::withMessages(['roster' => 'SMS stopped: review consent, current availability and the invitation response.']);
        }

        return $this->sendToRecipient($recipient, $actor, $body, $requestKey, true);
    }

    /** CS outreach has its own authorization; shift conflicts remain informational. */
    public function sendForCareRequestInvitation(User $actor, int $requestId, int $caregiverId, string $body, string $requestKey, string $previewFingerprint): SmsMessage
    {
        $service = app(\App\Services\CustomerCare\CareRequestSmsInvitation::class);
        $preview = $service->preview($actor, $requestId, $caregiverId);
        if (! hash_equals($preview['fingerprint'], $previewFingerprint)) {
            throw ValidationException::withMessages(['smsBody' => 'The request, caregiver phone or pay has changed. Refresh the preview and review it before sending.']);
        }
        $message = $this->sendRecorded(User::findOrFail($caregiverId), 'caregiver_user_id', $actor->fresh(), trim($body),
            $preview['phone'], TwilioSmsClient::normalizePhone((string) config('services.twilio.sms_from')), $requestKey, []);

        if (! DB::table('customer_care_actions')->where('care_request_id', $requestId)->where('action', 'caregiver_sms_invitation')
            ->where('metadata->sms_message_id', $message->id)->exists()) {
            app(\App\Services\CustomerCare\ManagedCareService::class)->audit($actor, $service->request($actor, $requestId), 'caregiver_sms_invitation',
                metadata: ['caregiver_user_id' => $caregiverId, 'sms_message_id' => $message->id]);
        }

        return $message;
    }

    private function sendToRecipient(Lead|User $recipient, User $actor, string $body, string $requestKey, bool $rosterAuthorized = false, array $uploads = [], ?string $expectedPhone = null): SmsMessage
    {
        $actor = $actor->fresh();
        if ($recipient instanceof User) {
            abort_unless($actor?->canAccessCaregiverCrm() || ($rosterAuthorized && \App\Services\CustomerCare\CareRosterAccess::allows($actor)), 403);
            $recipient = app(CaregiverWorkEligibility::class)->caregivers()->findOrFail($recipient->id);
            $ownerKey = 'caregiver_user_id';
        } else {
            abort_unless($actor?->canAccessCrm(), 403);
            $recipient->refresh();
            $ownerKey = 'lead_id';
        }
        $body = trim($body);
        $to = TwilioSmsClient::normalizePhone($recipient->phone);
        $from = TwilioSmsClient::normalizePhone((string) config('services.twilio.sms_from'));

        if ($expectedPhone !== null && $to !== $expectedPhone) {
            throw ValidationException::withMessages(['send' => 'The recipient phone changed since the message was approved.']);
        }

        if ($recipient instanceof Lead && $recipient->do_not_contact_at) {
            throw ValidationException::withMessages(['send' => 'This lead is marked do not contact.']);
        }

        return $this->sendRecorded($recipient, $ownerKey, $actor, $body, $to, $from, $requestKey, $uploads);
    }

    private function sendRecorded(Lead|User|null $recipient, ?string $ownerKey, User $actor, string $body, string $to, string $from, string $requestKey, array $uploads, bool $linkByPhone = true, bool $caregiverOnly = true): SmsMessage
    {
        $mediaService = app(SmsMediaService::class);
        $descriptions = $mediaService->describeUploads($uploads);
        $fingerprint = $mediaService->fingerprint($descriptions);

        Validator::make(['smsBody' => $body, 'phone' => $to, 'requestKey' => $requestKey], [
            'smsBody' => [$uploads ? 'nullable' : 'required', 'string', 'max:1600'],
            'phone' => ['required', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'requestKey' => ['required', 'uuid'],
        ], ['phone.*' => 'Save a valid phone number on this lead before sending a text.'])->validate();

        if (! preg_match('/^\+[1-9][0-9]{7,14}$/', $from)) {
            throw ValidationException::withMessages(['send' => 'The SMS sending number is not configured.']);
        }

        // Preserve the original attempt even after a reload creates a new request key.
        // The payload lock covers concurrent CRM users and duplicate lead records.
        $payloadKey = hash('sha256', $from."\0".$to."\0".$body."\0".json_encode($fingerprint));
        $storedMedia = [];
        try {
            $message = Cache::lock('crm-sms:send:'.$payloadKey, 30)->block(5, function () use ($recipient, $ownerKey, $actor, $body, $to, $from, $requestKey, $mediaService, $descriptions, $fingerprint, $uploads, $linkByPhone, $caregiverOnly, &$storedMedia) {
                return DB::transaction(function () use ($recipient, $ownerKey, $actor, $body, $to, $from, $requestKey, $mediaService, $descriptions, $fingerprint, $uploads, $linkByPhone, $caregiverOnly, &$storedMedia): SmsMessage {
                    $existing = SmsMessage::query()->where('request_key', $requestKey)->first();
                    if ($existing) {
                        abort_unless((! $ownerKey || $existing->{$ownerKey} === $recipient->id) && $existing->sent_by_user_id === $actor->id, 403);
                        if ($existing->body !== $body || $existing->to_phone !== $to || $existing->from_phone !== $from || $mediaService->fingerprint($existing->media ?? []) !== $fingerprint) {
                            throw ValidationException::withMessages(['send' => 'This attempt is already recorded. Start a new message to change its text, attachments or recipient.']);
                        }

                        return $existing;
                    }
                    $pending = SmsMessage::query()->where('direction', SmsMessage::DIRECTION_OUTGOING)
                        ->where('from_phone', $from)->where('to_phone', $to)->whereNull('twilio_sid')
                        ->whereNotNull('request_key')->whereIn('status', [SmsMessage::STATUS_SENDING, SmsMessage::STATUS_CONFIRMATION_PENDING])
                        ->get()->first(fn (SmsMessage $candidate) => $candidate->body === $body && $mediaService->fingerprint($candidate->media ?? []) === $fingerprint);
                    if ($pending) {
                        if (($ownerKey && $pending->{$ownerKey} !== $recipient->id) || $pending->sent_by_user_id !== $actor->id) {
                            throw ValidationException::withMessages(['send' => 'This message is awaiting confirmation. Check its delivery status before sending it again.']);
                        }

                        return $pending;
                    }
                    $storedMedia = $mediaService->storeUploads($uploads, $descriptions);
                    $message = SmsMessage::query()->firstOrCreate(['request_key' => $requestKey], [
                        ...($ownerKey ? [$ownerKey => $recipient->id] : []),
                        'sent_by_user_id' => $actor->id,
                        'direction' => SmsMessage::DIRECTION_OUTGOING,
                        'status' => SmsMessage::STATUS_SENDING,
                        'from_phone' => $from,
                        'to_phone' => $to,
                        'body' => $body,
                        'media' => $storedMedia,
                        'num_media' => count($storedMedia),
                    ]);
                    abort_unless((! $ownerKey || $message->{$ownerKey} === $recipient->id) && $message->sent_by_user_id === $actor->id, 403);
                    if ($message->body !== $body || $message->to_phone !== $to || $message->from_phone !== $from || $mediaService->fingerprint($message->media ?? []) !== $fingerprint) {
                        throw ValidationException::withMessages(['send' => 'This attempt is already recorded. Start a new message to change its text, attachments or recipient.']);
                    }
                    $mediaService->deliveryBody($message); // Validate room for links before committing/sending.
                    if (! $message->wasRecentlyCreated) {
                        $mediaService->deleteStored($storedMedia);
                    }
                    if ($ownerKey) {
                        $this->history->recordActivity($message);
                    } elseif ($linkByPhone) {
                        $this->history->linkByPhone($message, caregiverOnly: $caregiverOnly);
                    }

                    return $message;
                });
            });
        } catch (Throwable $exception) {
            $mediaService->deleteStored($storedMedia);
            throw $exception;
        }

        // A retried Livewire request must never send the same message twice.
        if (! $message->wasRecentlyCreated) {
            return $message;
        }

        $callback = trim((string) config('services.twilio.status_callback_url')) ?: route('webhooks.twilio.sms.status');
        $callback .= (str_contains($callback, '?') ? '&' : '?').'crm_message='.$message->id;

        try {
            $payload = app(TwilioSmsClient::class)->sendMessage($to, $mediaService->deliveryBody($message), $from, $callback, $mediaService->deliveryUrls($message));
        } catch (Throwable $exception) {
            DB::transaction(function () use ($message, $exception): void {
                $locked = SmsMessage::query()->lockForUpdate()->findOrFail($message->id);
                // A callback may already have confirmed acceptance while the API response timed out.
                if (! $locked->twilio_sid) {
                    $locked->update([
                        'status' => $exception instanceof TwilioSmsRejectedException ? SmsMessage::STATUS_FAILED : SmsMessage::STATUS_CONFIRMATION_PENDING,
                        'error_message' => $exception instanceof TwilioSmsRejectedException ? $exception->getMessage()
                            : 'Awaiting provider confirmation. Do not resend this message until its status is confirmed.',
                    ]);
                }
            });

            return $message->refresh();
        }

        DB::transaction(function () use ($message, $payload, $recipient, $caregiverOnly): void {
            $locked = SmsMessage::query()->lockForUpdate()->findOrFail($message->id);
            $raw = $locked->raw_payload ?? [];
            $locked->fill([
                'twilio_sid' => $payload['sid'] ?? $locked->twilio_sid,
                'twilio_account_sid' => $payload['account_sid'] ?? config('services.twilio.account_sid'),
                'sent_at' => $locked->sent_at ?: now(),
                'raw_payload' => array_merge($payload, $raw),
            ]);
            if (! isset($raw['status_callback'])) {
                $locked->status = $payload['status'] ?? SmsMessage::STATUS_QUEUED;
                $locked->twilio_status = $locked->status;
                $locked->error_code = $payload['error_code'] ?? null;
                $locked->error_message = $payload['error_message'] ?? null;
            }
            $locked->save();
            $lead = $recipient instanceof Lead ? $recipient : (! $caregiverOnly && $locked->lead_id ? $locked->lead : null);
            $lead?->update(['last_contacted_at' => now()]);
        });

        return $message->refresh();
    }

    public function receive(SmsMessage $message, bool $notify = true): void
    {
        $this->history->linkByPhone($message);

        if ($notify && ! $message->fresh()->inbound_notified_at) {
            SendIncomingSmsAlert::dispatch($message->id)->afterCommit();
        }
    }

    public function updateDelivery(SmsMessage $message, array $payload): void
    {
        DB::transaction(function () use ($message, $payload): void {
            $message = SmsMessage::query()->lockForUpdate()->findOrFail($message->id);
            $status = (string) ($payload['MessageStatus'] ?? $payload['SmsStatus'] ?? '');
            $rank = ['accepted' => 0, 'scheduled' => 0, 'queued' => 1, 'sending' => 2, 'sent' => 3,
                'delivered' => 4, 'undelivered' => 4, 'failed' => 4, 'canceled' => 4, 'read' => 5];
            // Callbacks can arrive out of order. Preserve the most advanced delivery state.
            if (! isset($rank[$status]) || ($message->twilio_status !== null
                && $rank[$status] < ($rank[$message->status] ?? -1))
                || (isset($message->raw_payload['status_callback']) && $rank[$status] === ($rank[$message->status] ?? -1))) {
                return;
            }

            $message->update([
                'twilio_sid' => $message->twilio_sid ?: $payload['MessageSid'],
                'status' => $status,
                'twilio_status' => $status,
                'sent_at' => $message->sent_at ?: now(),
                'error_code' => filled($payload['ErrorCode'] ?? null) ? (string) $payload['ErrorCode'] : null,
                'error_message' => filled($payload['ErrorMessage'] ?? null) ? (string) $payload['ErrorMessage'] : null,
                'raw_payload' => array_merge($message->raw_payload ?? [], ['status_callback' => $payload]),
            ]);
            if ($message->lead_id && $message->direction === SmsMessage::DIRECTION_OUTGOING) {
                // A delayed confirmation records the original contact, never a newer one.
                $contactedAt = $message->created_at;
                Lead::query()->whereKey($message->lead_id)
                    ->where(fn ($query) => $query->whereNull('last_contacted_at')->orWhere('last_contacted_at', '<', $contactedAt))
                    ->update(['last_contacted_at' => $contactedAt]);
            }
        });
    }
}
