<?php

namespace App\Services\ContactCenter;

use App\Models\SmsMessage;
use App\Services\Messaging\TwilioSmsClient;
use Illuminate\Database\Eloquent\Builder as MessageQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ThreadHistory
{
    private const LINE = "CASE WHEN direction = 'incoming' THEN to_phone ELSE from_phone END";

    private const CONTACT = "CASE WHEN direction = 'incoming' THEN from_phone ELSE to_phone END";

    private const OCCURRED = 'COALESCE(received_at, sent_at, created_at)';

    /**
     * @param  list<string>  $matchingPhones  Canonical contact numbers matching a name.
     * @return LengthAwarePaginator<int, SmsMessage>
     */
    public function inbox(string $search = '', array $matchingPhones = [], bool $needsReply = false, int $page = 1, int $perPage = 25): LengthAwarePaginator
    {
        $threads = $this->latest($this->index(), trim($search), $matchingPhones);
        if ($needsReply) {
            $threads->where('needs_reply', 1);
        }

        return $this->paginate($threads, $page, $perPage, 'threads');
    }

    /** The anchor can be any message in this thread, even after new messages arrive. */
    public function thread(int $anchorId): SmsMessage
    {
        $anchor = $this->index()->findOrFail($anchorId);
        $index = $this->index($this->forPair($anchor->line_phone, $anchor->contact_phone));
        $latest = $this->latest($index)->firstOrFail();

        return $this->hydrate(collect([$latest]))->firstOrFail();
    }

    /** @return LengthAwarePaginator<int, SmsMessage> Newest first. */
    public function messages(int $anchorId, int $page = 1, int $perPage = 50): LengthAwarePaginator
    {
        $anchor = $this->index()->findOrFail($anchorId);
        $messages = $this->forPair($anchor->line_phone, $anchor->contact_phone)
            ->select('id')->selectRaw(self::OCCURRED.' AS occurred_at');

        return $this->paginate($messages->toBase(), $page, $perPage, 'messages');
    }

    public function hasContact(string $contactPhone): bool
    {
        $phone = TwilioSmsClient::validPhone($contactPhone);

        return $phone !== null && SmsMessage::query()
            ->whereRaw(self::canonicalPhoneSql(self::CONTACT).' = ?', [$phone])->exists();
    }

    /** @return MessageQuery<SmsMessage> */
    public function forPair(string $linePhone, string $contactPhone): MessageQuery
    {
        return SmsMessage::query()
            ->whereRaw(self::canonicalPhoneSql(self::CONTACT).' = ?', [$contactPhone])
            ->whereRaw(self::canonicalPhoneSql(self::LINE).' = ?', [$linePhone]);
    }

    /** Match the connector's US default, preserving explicit international prefixes. */
    public static function canonicalPhoneSql(string $column): string
    {
        if (! in_array($column, ['phone', self::LINE, self::CONTACT], true)) {
            throw new InvalidArgumentException('Unsupported phone column.');
        }

        $phone = $column;
        foreach ([' ', '-', '(', ')', '.', '/', "\t", "\u{00A0}"] as $separator) {
            $phone = "REPLACE($phone, '$separator', '')";
        }

        $prefix = "CASE WHEN LENGTH($phone) = 10 THEN '+1' ELSE '+' END";
        $international = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? "CONCAT($prefix, $phone)"
            : "($prefix || $phone)";

        // Most stored endpoints are already +1 and ten digits. Skip the chain
        // of replacements for those rows on every inbox refresh.
        return "CASE WHEN LENGTH($column) = 12 AND SUBSTR($column, 1, 2) = '+1' THEN $column
            WHEN SUBSTR($phone, 1, 1) = '+' THEN $phone ELSE $international END";
    }

    private function index(?MessageQuery $query = null): MessageQuery
    {
        return ($query ?? SmsMessage::query())->select('id', 'direction')
            ->selectRaw(self::OCCURRED.' AS occurred_at')
            ->selectRaw(self::canonicalPhoneSql(self::LINE).' AS line_phone')
            ->selectRaw(self::canonicalPhoneSql(self::CONTACT).' AS contact_phone');
    }

    private function latest(MessageQuery $index, string $search = '', array $matchingPhones = []): Builder
    {
        // Rank narrow rows only. A matching older text must not replace the latest
        // preview or obscure a subsequent incoming message that still needs a reply.
        $pair = 'PARTITION BY line_phone, contact_phone';
        if ($search !== '') {
            $literal = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $index->selectRaw("CASE WHEN LOWER(body) LIKE LOWER(?) ESCAPE '!' THEN 1 ELSE 0 END AS body_match", ['%'.$literal.'%']);
        }

        $ranked = DB::query()->fromSub($index, 'texts')
            ->select('id', 'line_phone', 'contact_phone', 'occurred_at')
            ->selectRaw("ROW_NUMBER() OVER ($pair ORDER BY occurred_at DESC, id DESC) AS position_in_thread")
            ->selectRaw("MAX(CASE WHEN direction = 'incoming' THEN id END) OVER ($pair) AS last_incoming_id");

        if ($search !== '') {
            $ranked->selectRaw("MAX(body_match) OVER ($pair) AS has_match");
        }

        $latest = DB::query()->fromSub($ranked, 'recent')
            ->leftJoin('contact_center_threads as state', function (JoinClause $join) {
                $join->on('recent.line_phone', '=', 'state.line_phone')
                    ->on('recent.contact_phone', '=', 'state.contact_phone');
            })
            ->where('recent.position_in_thread', 1)
            ->select('recent.id', 'recent.line_phone', 'recent.contact_phone', 'recent.occurred_at', 'recent.last_incoming_id')
            ->selectRaw('CASE WHEN state.marked_needs_reply OR recent.last_incoming_id > COALESCE(state.resolved_through_id, 0)
                THEN 1 ELSE 0 END AS needs_reply');

        if ($search !== '') {
            $latest->where(function (Builder $query) use ($search, $matchingPhones) {
                $query->where('recent.has_match', 1)->orWhereIn('recent.contact_phone', $matchingPhones);
                $digits = preg_replace('/\D/', '', $search);
                if ($digits !== '' && preg_match('~^[0-9+()./\s-]+$~u', $search)) {
                    $query->orWhere('recent.contact_phone', 'like', '%'.$digits.'%')
                        ->orWhere('recent.line_phone', 'like', '%'.$digits.'%');
                }
            });
        }

        return DB::query()->fromSub($latest, 'threads')->select('threads.*');
    }

    private function paginate(Builder $query, int $page, int $perPage, string $name): LengthAwarePaginator
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        // One scan for both the total and the page, including for a filtered inbox.
        $rows = (clone $query)->selectRaw('COUNT(*) OVER () AS total_rows')
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->forPage($page, $perPage)->get();
        $total = $rows->first()->total_rows ?? ($page === 1 ? 0 : $query->count());

        return new LengthAwarePaginator($this->hydrate($rows), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => $name,
        ]);
    }

    /** Load bodies, attachments and senders only for the visible messages. */
    private function hydrate(Collection $rows): Collection
    {
        $messages = SmsMessage::query()->with('sentBy:id,name')
            ->whereKey($rows->pluck('id'))->get([
                'id', 'direction', 'status', 'from_phone', 'to_phone', 'body', 'sent_by_user_id',
                'lead_id', 'caregiver_user_id', 'num_media', 'media', 'twilio_sid', 'request_key',
                'error_code', 'error_message', 'received_at', 'sent_at', 'created_at',
            ])->keyBy('id');

        return $rows->map(function ($row) use ($messages) {
            unset($row->total_rows);
            $message = $messages->get($row->id);

            return $message?->setRawAttributes([...$message->getAttributes(), ...(array) $row], true);
        })->filter()->values();
    }
}
