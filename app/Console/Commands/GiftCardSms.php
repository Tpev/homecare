<?php

namespace App\Console\Commands;

use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Messaging\GiftCardSmsAudience;
use App\Services\Messaging\LeadSmsService;
use App\Services\Messaging\TwilioSmsClient;
use App\Support\StaffAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class GiftCardSms extends Command
{
    protected $signature = 'sms:gift-cards
        {--test : Send one confirmed test to your administrator phone}
        {--send : Confirm and start or resume the campaign in the foreground}';

    protected $description = 'Preview the Christmas 2026 gift card SMS and delivery counts. No sending by default.';

    private const MESSAGE = 'Still looking for a Christmas gift? Give a LoLo Care gift card! Starting at just $31 for 1 hour of companionship, errands, housekeeping and more. Buy 10 hours and get 1 extra hour FREE! Reply GIFT for details.';

    public function handle(GiftCardSmsAudience $audience, LeadSmsService $sms): int
    {
        if ($this->option('send') && $this->option('test')) {
            $this->error('Choose either --test or --send.');

            return self::INVALID;
        }

        $this->line(self::MESSAGE);
        $this->newLine();
        $this->warn('Operator only — the published gift starts at $155 for five hours. The bonus depends on family eligibility. Confirm the advertised offer can be honored.');
        $this->warn('Marketing permission is unverified in this export. Check documented permission and the required opt-out instructions before sending.');
        $test = $this->option('test');
        if (! $test) {
            try {
                $snapshot = $audience->snapshot();
            } catch (RuntimeException $error) {
                $this->error($error->getMessage());

                return self::FAILURE;
            }
            $this->status($audience, $snapshot);
            $selected = array_intersect_key($snapshot, $audience->remaining($snapshot));
            $this->info(count($snapshot).' contacts, '.count($selected).' remaining after live checks.');
            if (! $this->option('send') || ! $selected) {
                $this->line('Preview only. Nothing sent.');

                return self::SUCCESS;
            }
        }

        if (! $this->input->isInteractive()) {
            $this->error('An interactive terminal is required to send.');

            return self::FAILURE;
        }
        $from = TwilioSmsClient::validPhone(config('services.twilio.sms_from'));
        if (! $from || config('services.twilio.bypass') || ! config('services.twilio.account_sid') || ! config('services.twilio.auth_token')) {
            $this->error('Live Twilio is unavailable. Nothing sent.');

            return self::FAILURE;
        }
        $actor = User::where('email', trim((string) $this->ask('Your LoLo administrator email')))->first();
        if (! $actor?->isAdministrator() || ! StaffAccess::allowsUser($actor)) {
            $this->error('An active LoLo administrator is required.');

            return self::FAILURE;
        }

        if ($test) {
            $phone = TwilioSmsClient::validPhone($actor->phone);
            if (! $phone || ! $audience->canTest($phone)) {
                $this->error('Your administrator account needs a separate test phone on file.');

                return self::FAILURE;
            }
            if ($this->ask('Type TEST to send only to your phone ending '.substr($phone, -4)) !== 'TEST') {
                return self::FAILURE;
            }
            $message = $sms->sendFromInbox($actor, $phone, $from, self::MESSAGE, (string) Str::uuid());
            $this->line('Admin test only — '.$message->status);

            return $this->accepted($message) ? self::SUCCESS : self::FAILURE;
        }

        $this->line('First 22, then up to 40 every 20 minutes. Keep this terminal open. Ctrl+C stops future submissions.');
        $confirm = 'SEND '.count($selected);
        if ($this->ask("Type $confirm to send this exact message") !== $confirm) {
            $this->warn('Cancelled. Nothing sent.');

            return self::FAILURE;
        }

        // Shared with the older Tinker runner. The OS releases the lock on disconnect.
        $lock = fopen(storage_path('framework/lolo-gifts-2026.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Another gift campaign is already running.');

            return self::FAILURE;
        }

        try {
            $started = now()->timestamp;
            $waves = [array_slice($selected, 0, 22, true), ...array_chunk(array_slice($selected, 22, null, true), 40, true)];
            foreach ($waves as $index => $wave) {
                $wait = $started + 1200 * $index - now()->timestamp;
                if ($wait > 0) {
                    $this->line("Waiting $wait seconds.");
                    Sleep::for($wait)->seconds();
                }
                $this->info('Batch '.($index + 1).'/'.count($waves));
                foreach ($wave as $id => $expected) {
                    $lead = $audience->remaining([$id => $expected])[$id] ?? null;
                    if (! $lead) {
                        $this->line("Skipped L$id after live checks.");

                        continue;
                    }
                    if (! $actor->refresh()->isAdministrator() || ! StaffAccess::allowsUser($actor)) {
                        $this->error('Administrator access changed. Stopping.');

                        return self::FAILURE;
                    }
                    $message = $sms->send($lead, $actor, self::MESSAGE, $audience->requestKey($id),
                        expectedPhone: TwilioSmsClient::validPhone($lead->phone));
                    $this->line("L$id  $message->status");
                    if (! $this->accepted($message)) {
                        $this->error('Paused. Check the SMS inbox before resuming. Recorded attempts will not be retried.');

                        return self::FAILURE;
                    }
                }
                $this->status($audience, $snapshot);
            }

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Stopped. Review the SMS inbox before resuming. '.class_basename($error));

            return self::FAILURE;
        } finally {
            fclose($lock);
        }
    }

    private function accepted(SmsMessage $message): bool
    {
        return $message->twilio_sid && in_array($message->status, ['accepted', 'queued', 'sent', 'delivered', 'read'], true);
    }

    private function status(GiftCardSmsAudience $audience, array $snapshot): void
    {
        $sent = SmsMessage::whereIn('request_key', array_map($audience->requestKey(...), array_keys($snapshot)))
            ->get(['status', 'to_phone', 'created_at']);
        $since = $sent->pluck('created_at', 'to_phone');
        $gift = [];
        if ($sent->isNotEmpty()) {
            $replies = SmsMessage::where('direction', SmsMessage::DIRECTION_INCOMING)
                ->where('created_at', '>=', $sent->min('created_at'))->get(['body', 'from_phone', 'created_at']);
            foreach ($replies as $reply) {
                $phone = TwilioSmsClient::validPhone($reply->from_phone);
                if (isset($since[$phone]) && $reply->created_at >= $since[$phone] && preg_match('/^\s*gift\b/i', (string) $reply->body)) {
                    $gift[$phone] = true;
                }
            }
        }
        $this->line('Recorded attempts '.count($sent).' '.json_encode($sent->countBy('status')).' | GIFT replies '.count($gift));
    }
}
