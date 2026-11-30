<?php

namespace App\Services\Ops;

use App\Mail\Ops\CallbackRequestOpsAlertMail;
use App\Mail\Ops\CaregiverReadyForReviewOpsAlertMail;
use App\Mail\Ops\FamilyRegisteredOpsAlertMail;
use App\Mail\Ops\NewCareRequestOpsAlertMail;
use App\Mail\Ops\SupportTicketCreatedOpsAlertMail;
use App\Mail\Ops\UserRegisteredOpsAlertMail;
use App\Mail\Ops\VoiceCallReportOpsAlertMail;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\Lead;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Throwable;

class OpsAlertService
{
    public function notifyUserRegistered(User $user): void
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new UserRegisteredOpsAlertMail($user));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifyFamilyRegistered(User $user): void
    {
        $recipients = $this->familyRecipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new FamilyRegisteredOpsAlertMail($user));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifyCareRequestCreated(CareRequest $careRequest): void
    {
        if ($careRequest->is_system_generated) {
            return;
        }

        $recipients = $this->recipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new NewCareRequestOpsAlertMail($careRequest));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifyCallbackRequestCreated(Lead $lead): void
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new CallbackRequestOpsAlertMail($lead));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifyCaregiverReadyForReview(User $user, CaregiverProfile $profile): void
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new CaregiverReadyForReviewOpsAlertMail($user, $profile));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifyVoiceCallReported(array $report): void
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new VoiceCallReportOpsAlertMail($report));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifySupportTicketCreated(SupportTicket $ticket): void
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new SupportTicketCreatedOpsAlertMail($ticket));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function recipients(): array
    {
        return $this->normalizeRecipients((array) config('marketplace.ops_alert_recipients', []));
    }

    public function familyRecipients(): array
    {
        return $this->normalizeRecipients(array_merge(
            (array) config('marketplace.ops_alert_recipients', []),
            (array) config('marketplace.family_ops_alert_recipients', [])
        ));
    }

    private function normalizeRecipients(array $configured): array
    {
        $replacements = collect((array) config('marketplace.ops_alert_recipient_replacements', []))
            ->mapWithKeys(static fn ($replacement, $legacy): array => [
                strtolower(trim((string) $legacy)) => trim((string) $replacement),
            ]);

        return collect($configured)
            ->map(static fn ($email) => trim((string) $email))
            ->map(static fn (string $email): string => (string) ($replacements->get(strtolower($email)) ?? $email))
            ->filter(static fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique(static fn (string $email): string => strtolower($email))
            ->values()
            ->all();
    }
}
