<?php

namespace App\Jobs\Fundraising;

use App\Mail\Fundraising\FundraisingNotice;
use App\Models\User;
use App\Services\Fundraising\FundraisingMailer;
use App\Support\StaffAccess;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SendFundraisingNotice implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly string $kind,
        public readonly string $roundId,
        public readonly string $investorId,
    ) {}

    public function handle(): void
    {
        if (config('fundraising.enabled') !== true) {
            return;
        }

        // Recheck the record at delivery time. An approval may have been revoked while queued.
        $investor = DB::table('fundraising_investors as i')
            ->join('fundraising_rounds as r', 'i.round_id', '=', 'r.id')
            ->where('i.round_id', $this->roundId)->where('i.id', $this->investorId)
            ->where('r.status', '!=', 'draft')->first(['i.email', 'i.status', 'i.amount']);
        if (! $investor) {
            return;
        }

        if ($this->kind === FundraisingNotice::APPROVED) {
            if ($investor->status !== 'approved') {
                return;
            }

            // This is a sign-in page, with no identity, token or session data in the link.
            $path = route('investors.room', ['roundId' => $this->roundId, 'returning' => 1], false);
            $recipient = $investor->email;
        } else {
            $tab = match ($this->kind) {
                FundraisingNotice::REQUEST => $investor->status === 'pending' ? 'requests' : null,
                FundraisingNotice::RESERVATION => $investor->status === 'approved' && $investor->amount > 0 ? 'reservations' : null,
            };
            if (! $tab) {
                return;
            }

            $path = route('fundraising.manage', [], false).'#founder/'.$this->roundId.'/'.$tab;
            $recipient = $this->founderAddress();
        }

        // Never derive an emailed destination from the triggering request's Host header.
        $base = rtrim((string) config('app.url'), '/');
        if (! filter_var($base, FILTER_VALIDATE_URL) || (! str_starts_with($base, 'https://')
            && ! (app()->environment('local', 'testing') && str_starts_with($base, 'http://')))) {
            throw new RuntimeException('Configure the fundraising application URL before sending mail.');
        }

        FundraisingMailer::send($recipient, new FundraisingNotice($this->kind, $base.$path));
    }

    private function founderAddress(): string
    {
        $id = (string) config('fundraising.notification_founder_id');
        if ($id === '' || ! in_array($id, config('fundraising.founder_ids', []), true)) {
            throw new RuntimeException('Select one authorized fundraising administrator for alerts.');
        }

        if (! StaffAccess::allowed(User::query())->whereKey($id)->where('role', 'admin')->exists()) {
            throw new RuntimeException('The fundraising alert recipient must be an active administrator.');
        }

        $address = config('fundraising.notification_email');
        if (! is_string($address) || ! filter_var($address, FILTER_VALIDATE_EMAIL) || StaffAccess::blocksEmail($address)) {
            throw new RuntimeException('The private fundraising alert address is invalid or blocked.');
        }

        return $address;
    }
}
