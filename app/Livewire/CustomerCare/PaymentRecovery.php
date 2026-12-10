<?php

namespace App\Livewire\CustomerCare;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\PaymentRecoveryLink;
use App\Services\CustomerCare\CustomerCareAccess;
use App\Services\Messaging\LeadSmsService;
use App\Services\Payments\PaymentRecoveryService;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PaymentRecovery extends Component
{
    #[Locked]
    public int $careRequest;

    #[Locked]
    public ?int $linkId = null;

    #[Locked]
    public string $requestKey = '';

    #[Locked]
    public ?int $sentMessageId = null;

    public string $smsBody = '';

    public function mount(int $careRequest): void
    {
        $this->careRequest = $careRequest;
        $this->authorizeStaff();
    }

    public function hydrate(): void
    {
        $this->authorizeStaff();
    }

    private function authorizeStaff(): void
    {
        abort_unless(auth()->user(), 403);
        CustomerCareAccess::authorize(auth()->user());
    }

    private function bookings()
    {
        $request = CareRequest::findOrFail($this->careRequest);

        return CareBooking::where('family_account_id', $request->family_account_id)
            ->where(fn ($query) => $query->where('care_request_id', $request->id)
                ->orWhereIn('care_plan_id', CarePlan::forSourceRequest($request)->select('id')))
            ->with(['payment', 'familyAccount', 'family', 'application', 'caregiver.caregiverProfile']);
    }

    public function open(int $bookingId): void
    {
        $this->authorizeStaff();
        $this->resetValidation();
        $booking = $this->bookings()->findOrFail($bookingId);
        try {
            $link = app(PaymentRecoveryService::class)->generate(auth()->user(), $booking);
            $this->linkId = $link->id;
            $this->requestKey = (string) Str::uuid();
            $this->sentMessageId = $link->smsMessage?->awaitingProviderConfirmation() ? $link->sms_message_id : null;
            $this->smsBody = $this->sentMessageId ? $link->smsMessage->body : '';
            $this->resetMessage();
        } catch (PaymentException $e) {
            $this->addError('recovery', $e->userMessage);
        }
    }

    private function link(): ?PaymentRecoveryLink
    {
        if (! $this->linkId) {
            return null;
        }

        return PaymentRecoveryLink::whereIn('care_booking_id', $this->bookings()->select('care_bookings.id'))->findOrFail($this->linkId);
    }

    public function resetMessage(): void
    {
        $this->authorizeStaff();
        $link = $this->link();
        if (! $link || $this->sentMessageId) {
            return;
        }
        $name = Str::before($link->booking->family->name, ' ');
        $action = $link->purpose === 'authorization' ? 'confirm a temporary card hold' : 'complete your payment';
        $date = $link->booking->scheduled_start_at->timezone(config('marketplace.timezone', 'America/New_York'))->format('M j');
        $this->smsBody = "Hi {$name}, please {$action} for your LoLo care visit on {$date}: ".app(PaymentRecoveryService::class)->url($link).' No account login needed. Reply here if you need help.';
    }

    public function send(): void
    {
        $this->authorizeStaff();
        if ($this->sentMessageId) {
            return;
        }
        $this->validate(['smsBody' => 'required|string|max:1600']);
        $link = $this->link();
        abort_unless($link, 422);
        $message = app(LeadSmsService::class)->sendPaymentRecovery(auth()->user(), $link, $this->smsBody, $this->requestKey);
        $this->sentMessageId = $message->id;
    }

    public function revoke(): void
    {
        $this->authorizeStaff();
        if ($link = $this->link()) {
            app(PaymentRecoveryService::class)->revoke(auth()->user(), $link);
        }
        $this->close();
    }

    public function close(): void
    {
        $this->reset('linkId', 'smsBody', 'sentMessageId');
        $this->resetValidation();
    }

    public function render()
    {
        $this->authorizeStaff();
        $recovery = app(PaymentRecoveryService::class);
        $visits = $this->bookings()->whereHas('payment', fn ($query) => $query->whereIn('status', ['failed', 'authorization_required', 'reauth_required', 'cancelled'])
            ->orWhere('overage_pending_cents', '>', 0)->orWhere(fn ($q) => $q->where('status', 'authorized')->where('authorization_expires_at', '<', now())))
            ->orderBy('scheduled_start_at')->get()->map(function ($booking) use ($recovery) {
                try {
                    return ['booking' => $booking, 'offer' => $recovery->offer($booking), 'error' => null];
                } catch (PaymentException $e) {
                    return ['booking' => $booking, 'offer' => null, 'error' => $e->userMessage];
                }
            });
        $link = $this->link();

        return view('livewire.customer-care.payment-recovery', ['visits' => $visits, 'link' => $link,
            'url' => $link ? $recovery->url($link) : '', 'state' => $link ? $recovery->state($link) : null]);
    }
}
