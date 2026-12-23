<?php

namespace App\Services\Messaging;

use App\Models\Lead;
use App\Models\SmsMessage;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class GiftCardSmsAudience
{
    public const FILE = 'lolo-gifts-2026.json';

    // Digest of the entire private Dec 23 export. No individual contacts in source control.
    public function __construct(
        private readonly string $checksum = '4488e96fcf1a42589b021f8ae2d4bced7230f82d59bc038d8cb57e075aef6b4e',
    ) {}

    /** @return array<int,string> Frozen lead IDs and fingerprints of their original numbers. */
    public function snapshot(): array
    {
        $json = trim((string) Storage::disk('local')->get(self::FILE));
        if ($json === '' || ! hash_equals($this->checksum, hash('sha256', $json))) {
            throw new RuntimeException('Missing or changed gift list. Install the original private list at storage/app/private/'.self::FILE);
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function requestKey(int $id): string
    {
        // Keep the original CLI keys, including failed and unconfirmed attempts.
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "https://carelolo.com/gifts/christmas-2026/lead/$id")->toString();
    }

    /** @param array<int,string> $snapshot
     * @return array<int,Lead>
     */
    public function remaining(array $snapshot): array
    {
        $blocked = $this->restrictions();
        $leads = Lead::where('lead_type', Lead::TYPE_FAMILY)->whereIn('id', array_keys($snapshot))->get()->keyBy('id');
        $keys = array_map($this->requestKey(...), array_keys($snapshot));
        $prior = array_flip(SmsMessage::whereIn('request_key', $keys)->pluck('request_key')->all());
        $line = TwilioSmsClient::validPhone(config('services.twilio.sms_from'));
        $ready = [];

        foreach ($snapshot as $id => $expected) {
            $lead = $leads->get($id);
            $number = TwilioSmsClient::validPhone($lead?->phone);
            if (! $number || $number === $line || ! hash_equals($expected, hash('sha256', $id.'|'.$number))
                || isset($blocked[$id]) || isset($blocked[$number]) || isset($prior[$this->requestKey($id)])
                || StaffAccess::blocksPhone($number)) {
                continue;
            }

            $ready[$id] = $lead;
            $blocked[$number] = true;
        }

        return $ready;
    }

    public function canTest(string $number): bool
    {
        return $number !== TwilioSmsClient::validPhone(config('services.twilio.sms_from'))
            && ! StaffAccess::blocksPhone($number)
            && ! Lead::matchingPhone($number)->exists()
            && ! isset($this->restrictions()[$number]);
    }

    /** Never clear an earlier STOP, even after START. Include unlinked and old-number replies.
     * @return array<int|string,true>
     */
    private function restrictions(): array
    {
        $blocked = [];
        $leads = Lead::whereNotNull('do_not_contact_at')->orWhereIn('closed_reason', ['Do not contact', 'Wrong number'])
            ->get(['id', 'phone', 'sms_phone']);
        foreach ($leads as $lead) {
            $blocked[$lead->id] = $blocked[TwilioSmsClient::validPhone($lead->phone)] = $blocked[$lead->sms_phone] = true;
        }

        $messages = SmsMessage::where('direction', SmsMessage::DIRECTION_INCOMING)->orWhere('error_code', '21610')
            ->select(['lead_id', 'from_phone', 'to_phone', 'direction', 'body', 'error_code', 'raw_payload->OptOutType as opt_out'])
            ->toBase()->cursor();
        foreach ($messages as $m) {
            if ((string) $m->error_code === '21610' || strtoupper($m->opt_out ?? '') === 'STOP'
                || preg_match('/\bstop\b|\bstopall\b|\bunsubscribe\b|\bopt[\s-]*out\b|^\W*(end|quit|cancel|revoke|baja|remove|halt|reject)\W*$|remove me|take me off|do not (?:call|contact|text)|don.t (?:call|contact|text)|no more (?:texts?|calls?)/iu', (string) $m->body)) {
                $phone = $m->direction === SmsMessage::DIRECTION_INCOMING ? $m->from_phone : $m->to_phone;
                $blocked[$m->lead_id] = $blocked[TwilioSmsClient::validPhone($phone)] = true;
            }
        }

        return $blocked;
    }
}
