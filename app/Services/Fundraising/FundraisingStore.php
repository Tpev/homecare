<?php

namespace App\Services\Fundraising;

use App\Jobs\Fundraising\SendFundraisingNotice;
use App\Mail\Fundraising\FundraisingNotice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class FundraisingStore
{
    // Amounts travel to the browser as JSON numbers, including the round total.
    private const MAX_DOLLARS = 9007199254740991;

    private const DOLLARS = ['bail', 'required', 'numeric', 'regex:/^[0-9]+$/D', 'min:1', 'max:'.self::MAX_DOLLARS];

    public function roundStatus(string $roundId): string
    {
        return DB::table('fundraising_rounds')->where('id', $roundId)->value('status') ?? abort(404);
    }

    public function investorStatus(string $roundId, string $investorId): ?string
    {
        return $this->investors($roundId)->where('id', $investorId)->value('status');
    }

    // Only call after verifying control of this email address for this round.
    public function identify(string $roundId, string $email, ?string $name): ?string
    {
        $email = Str::lower(trim($email));
        validator(compact('email', 'name'), [
            'email' => ['required', 'email:rfc', 'max:254'],
            'name' => ['nullable', 'string', 'max:120'],
        ])->validate();

        return DB::transaction(function () use ($roundId, $email, $name) {
            $round = $this->lockRound($roundId);
            $existing = $this->investors($roundId)->where('email', $email)->first();
            if ($existing) {
                // Some database collations consider distinct accented addresses equal.
                return $existing->email === $email ? $existing->id : null;
            }
            if ($round->status !== 'open' || blank($name)) {
                return null;
            }

            $id = (string) Str::uuid7();
            DB::table('fundraising_investors')->insert([
                'id' => $id,
                'round_id' => $roundId,
                'name' => Str::squish($name),
                'email' => $email,
            ] + $this->timestamps());
            $this->notifyAfterCommit(FundraisingNotice::REQUEST, $roundId, $id);

            return $id;
        }, 3);
    }

    public function investorState(string $roundId, string $investorId): array
    {
        return DB::transaction(function () use ($roundId, $investorId) {
            $round = DB::table('fundraising_rounds')->where('id', $roundId)->sharedLock()->first();
            abort_unless($round, 404);
            $this->requireApproval($round, $investorId);

            return $this->state(collect([$round]), $investorId);
        });
    }

    public function founderState(): array
    {
        $rounds = DB::table('fundraising_rounds')->orderByDesc('created_at')->orderByDesc('id')->get();

        return $this->state($rounds, null);
    }

    private function state(Collection $rounds, ?string $investorId): array
    {
        $roundIds = $rounds->pluck('id');
        $totals = DB::table('fundraising_investors')->whereIn('round_id', $roundIds)
            ->where('status', 'approved')->where('amount', '>', 0)
            ->selectRaw('round_id, SUM(amount) AS reserved, COUNT(*) AS reservations')
            ->groupBy('round_id')->get()->keyBy('round_id');

        $people = DB::table('fundraising_investors')->whereIn('round_id', $roundIds)
            ->when($investorId !== null, fn (Builder $query) => $query->where('id', $investorId))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        $questions = DB::table('fundraising_questions')->whereIn('investor_id', $people->pluck('id'))
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('investor_id');

        $contacts = $people->groupBy('round_id');
        $result = [];
        foreach ($rounds as $round) {
            $investors = [];
            foreach ($contacts[$round->id] ?? [] as $person) {
                $thread = [];
                foreach ($questions[$person->id] ?? [] as $question) {
                    $thread[] = ['id' => $question->id, 'text' => $question->text, 'answer' => $question->answer ?? ''];
                }
                $investors[] = [
                    'id' => $person->id,
                    'name' => $person->name,
                    'email' => $person->email,
                    'status' => $person->status,
                    'amount' => (int) $person->amount,
                    'note' => $person->note ?? '',
                    'questions' => $thread,
                ];
            }
            $result[] = [
                'id' => $round->id,
                'name' => $round->name,
                'status' => $round->status,
                'instrument' => $round->instrument,
                'target' => (int) $round->target,
                'valuation' => (int) $round->valuation,
                'discount' => $round->discount === null ? null : (float) $round->discount,
                'minimum' => (int) $round->minimum,
                'reservedTotal' => (int) ($totals[$round->id]->reserved ?? 0),
                'reservationCount' => (int) ($totals[$round->id]->reservations ?? 0),
                'people' => $investors,
            ];
        }

        return ['rounds' => $result];
    }

    public function investorAction(string $roundId, string $investorId, array $action): void
    {
        DB::transaction(function () use ($roundId, $investorId, $action) {
            $round = $this->lockRound($roundId);
            $this->requireApproval($round, $investorId);
            validator($action, ['type' => ['required', 'string', 'in:reserve,withdraw,ask']])->validate();
            $investor = $this->investors($roundId)->where('id', $investorId);

            if ($action['type'] === 'withdraw') {
                $investor->update(['amount' => 0, 'note' => null, 'updated_at' => now()]);

                return;
            }
            if ($round->status !== 'open') {
                throw ValidationException::withMessages(['round' => 'This round is not open.']);
            }
            if ($action['type'] === 'ask') {
                validator($action, ['text' => ['required', 'string', 'max:2000']])->validate();
                DB::table('fundraising_questions')->insert([
                    'id' => (string) Str::uuid7(),
                    'investor_id' => $investorId,
                    'text' => trim($action['text']),
                ] + $this->timestamps());

                return;
            }

            validator($action, [
                'amount' => self::DOLLARS,
                'note' => ['nullable', 'string', 'max:1000'],
            ])->validate();
            $amount = (int) $action['amount'];
            if ($amount < $round->minimum) {
                throw ValidationException::withMessages(['amount' => 'The minimum reservation is $'.number_format($round->minimum).'.']);
            }
            $otherReservations = $this->investors($roundId)->where('status', 'approved')
                ->where('id', '!=', $investorId)->sum('amount');
            if ($amount > self::MAX_DOLLARS - $otherReservations) {
                throw ValidationException::withMessages(['amount' => 'The combined reservations are too large to display accurately.']);
            }

            $previous = (int) $investor->value('amount');
            $investor->update(['amount' => $amount, 'note' => trim($action['note'] ?? ''), 'updated_at' => now()]);
            if ($amount !== $previous) {
                $this->notifyAfterCommit(FundraisingNotice::RESERVATION, $roundId, $investorId);
            }
        }, 3);
    }

    public function founderAction(array $action): void
    {
        validator($action, [
            'type' => ['required', 'string', 'in:create,edit,status,access,answer'],
            'roundId' => ['required_unless:type,create', 'string', 'max:36'],
            'personId' => ['required_if:type,access,answer', 'uuid'],
            'questionId' => ['required_if:type,answer', 'uuid'],
        ])->validate();

        DB::transaction(function () use ($action) {
            if ($action['type'] === 'create') {
                DB::table('fundraising_rounds')->insert([
                    'id' => (string) Str::uuid7(),
                    'status' => 'draft',
                ] + $this->terms($action) + $this->timestamps());

                return;
            }

            $round = $this->lockRound($action['roundId']);
            $record = DB::table('fundraising_rounds')->where('id', $round->id);
            if ($action['type'] === 'edit') {
                $terms = $this->terms($action, $round);
                if ($this->investors($round->id)->where('amount', '>', 0)->where('amount', '<', $terms['minimum'])->exists()) {
                    throw ValidationException::withMessages(['minimum' => 'The new minimum exceeds an existing reservation.']);
                }
                $record->update($terms + ['updated_at' => now()]);

                return;
            }
            if ($action['type'] === 'status') {
                validator($action, ['status' => ['required', 'string', 'in:open,closed']])->validate();
                if ($round->status === 'draft' && $action['status'] === 'closed') {
                    throw ValidationException::withMessages(['status' => 'Open a draft before closing it.']);
                }
                $record->update(['status' => $action['status'], 'updated_at' => now()]);

                return;
            }

            $investor = $this->investors($round->id)->where('id', $action['personId']);
            $status = $investor->value('status');
            abort_if($status === null, 404);
            if ($action['type'] === 'access') {
                validator($action, ['status' => ['required', 'string', 'in:approved,declined']])->validate();
                $updates = ['status' => $action['status'], 'updated_at' => now()];
                if ($action['status'] === 'declined') {
                    $updates += ['amount' => 0, 'note' => null];
                }
                $investor->update($updates);
                if ($status !== 'approved' && $action['status'] === 'approved') {
                    $this->notifyAfterCommit(FundraisingNotice::APPROVED, $round->id, $action['personId']);
                }

                return;
            }

            abort_unless($status === 'approved', 403);
            validator($action, ['answer' => ['required', 'string', 'max:2000']])->validate();
            $question = DB::table('fundraising_questions')->where('investor_id', $action['personId'])->where('id', $action['questionId']);
            abort_unless($question->exists(), 404);
            $question->update(['answer' => trim($action['answer']), 'updated_at' => now()]);
        }, 3);
    }

    private function notifyAfterCommit(string $kind, string $roundId, string $investorId): void
    {
        DB::afterCommit(static function () use ($kind, $roundId, $investorId) {
            if (config('fundraising.enabled') !== true) {
                return;
            }

            try {
                Bus::dispatch(new SendFundraisingNotice($kind, $roundId, $investorId));
            } catch (Throwable) {
                // A failed enqueue or synchronous delivery must not imply the committed action failed.
                Log::error('Fundraising notification failed. Check queue, mail and recipient configuration.', ['kind' => $kind]);
            }
        });
    }

    private function terms(array $action, ?object $round = null): array
    {
        $action['instrument'] ??= $round->instrument ?? 'valuation';
        $action['discount'] ??= $round->discount ?? null;
        $terms = validator($action, [
            'name' => ['required', 'string', 'max:120'],
            'target' => self::DOLLARS,
            'valuation' => self::DOLLARS,
            'minimum' => [...self::DOLLARS, 'lte:target'],
            'instrument' => ['required', 'string', 'in:valuation,post-money-safe'],
            'discount' => ['exclude_unless:instrument,post-money-safe', 'required', 'numeric', 'regex:/^[0-9]{1,2}(\.[0-9]{1,2})?$/D'],
        ])->validate();
        $terms['name'] = Str::squish($terms['name']);
        $terms['discount'] ??= null;

        return $terms;
    }

    // Every mutation of an existing round locks its parent row first. This
    // serializes approvals, term changes, aggregate checks and closing a round.
    private function lockRound(string $roundId): object
    {
        return DB::table('fundraising_rounds')->where('id', $roundId)->lockForUpdate()->first() ?? abort(404);
    }

    private function investors(string $roundId): Builder
    {
        return DB::table('fundraising_investors')->where('round_id', $roundId);
    }

    private function requireApproval(object $round, string $investorId): void
    {
        abort_unless($round->status !== 'draft' && $this->investorStatus($round->id, $investorId) === 'approved', 403);
    }

    private function timestamps(): array
    {
        $time = now()->format('Y-m-d H:i:s.u');

        return ['created_at' => $time, 'updated_at' => $time];
    }
}
