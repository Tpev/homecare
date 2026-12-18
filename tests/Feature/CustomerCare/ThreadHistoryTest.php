<?php

namespace Tests\Feature\CustomerCare;

use App\Models\SmsMessage;
use App\Models\User;
use App\Services\ContactCenter\ThreadHistory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ThreadHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const LINE = '+16175550100';

    private const CONTACT = '+16175550142';

    private function text(string $body, string $contact = self::CONTACT, string $line = self::LINE, bool $incoming = true, array $extras = []): SmsMessage
    {
        return SmsMessage::create([
            'direction' => $incoming ? SmsMessage::DIRECTION_INCOMING : SmsMessage::DIRECTION_OUTGOING,
            'from_phone' => $incoming ? $contact : $line,
            'to_phone' => $incoming ? $line : $contact,
            'body' => $body,
            'status' => $incoming ? SmsMessage::STATUS_RECEIVED : SmsMessage::STATUS_SENT,
            ...$extras,
        ]);
    }

    public function test_both_numbers_define_the_thread_and_us_formatting_does_not_split_it(): void
    {
        $this->freezeTime();
        $history = app(ThreadHistory::class);
        $staff = User::factory()->create(['name' => 'Nina']);
        $first = $this->text('Hello', '(617) 555-0142', '1 (617) 555-0100');
        $this->text('Another line', self::CONTACT, '+16175550101');
        $this->text('Another contact', '+16175550141');
        $this->text('International number with explicit prefix', '+6175550142');
        $reply = $this->text('Hi', '1.617.555.0142', '6175550100', false, [
            'sent_by_user_id' => $staff->id,
            'raw_payload' => ['private' => 'provider payload'],
        ]);

        $threads = $history->inbox();
        $this->assertSame(4, $threads->total());
        $this->assertSame($reply->id, $threads->first()->id);
        $thread = $history->thread($first->id);
        $this->assertSame($reply->id, $thread->id);
        $this->assertSame(self::LINE, $thread->line_phone);
        $this->assertSame(self::CONTACT, $thread->contact_phone);
        $this->assertSame('Nina', $thread->sentBy->name);
        $this->assertArrayNotHasKey('raw_payload', $thread->getAttributes());
        $this->assertSame([$reply->id, $first->id], $history->messages($reply->id)->pluck('id')->all());
        $this->assertSame(2, $history->forPair(self::LINE, self::CONTACT)->count());
    }

    public function test_needs_reply_stays_open_until_explicitly_resolved_and_tracks_new_inbound_and_manual_flags(): void
    {
        $history = app(ThreadHistory::class);
        $inbound = $this->text('Question');
        $reply = $this->text('Answer', incoming: false);
        $other = $this->text('Outgoing only', '+16175550198', incoming: false);
        $this->assertSame(1, $history->thread($inbound->id)->needs_reply);
        $this->assertSame([$reply->id], $history->inbox(needsReply: true)->pluck('id')->all());
        $this->assertDatabaseCount('contact_center_threads', 0);

        DB::table('contact_center_threads')->insert([
            'contact_phone' => self::CONTACT,
            'line_phone' => self::LINE,
            'resolved_through_id' => $inbound->id,
        ]);
        $this->assertSame(0, $history->inbox(needsReply: true)->total());
        $this->assertSame(0, $history->thread($reply->id)->needs_reply);
        $followUp = $this->text('Another question');
        $this->assertSame($followUp->id, $history->thread($inbound->id)->last_incoming_id);
        $this->assertSame(1, $history->thread($inbound->id)->needs_reply);

        DB::table('contact_center_threads')->insert([
            'contact_phone' => $other->to_phone,
            'line_phone' => self::LINE,
            'marked_needs_reply' => true,
        ]);
        $this->assertSame(2, $history->inbox(needsReply: true)->total());
        $this->assertSame(1, $history->thread($other->id)->needs_reply);
    }

    public function test_search_finds_old_body_content_and_name_or_formatted_phone_matches_without_losing_thread_context(): void
    {
        $this->freezeTime();
        $history = app(ThreadHistory::class);
        $this->text('Yes, 100%_confirmed!');
        $this->text('1000 confirmed', '+16175550198');
        $latest = $this->text('New question');
        foreach (['100%_', 'CONFIRMED!', '617 555-0142', '+1 (617) 555 0142', '0142'] as $term) {
            $matches = $history->inbox($term);
            $this->assertSame([$latest->id], $matches->pluck('id')->all());
            $this->assertSame($latest->id, $matches->first()->last_incoming_id);
        }
        $this->assertSame([$latest->id], $history->inbox('Maya', [self::CONTACT])->pluck('id')->all());
        $this->assertSame(0, $history->inbox('Unmatched')->total());
    }

    public function test_paging_uses_original_timestamps_then_message_id_even_when_older_history_is_recovered_later(): void
    {
        $this->freezeTime();
        $history = app(ThreadHistory::class);
        $latest = $this->text('Reply', incoming: false, extras: ['sent_at' => now()->addMinute()]);
        $other = $this->text('Other', '+16175550198');
        $first = $this->text('Received earlier', extras: ['received_at' => now()->subDay()]);
        $second = $this->text('Received same second', extras: ['received_at' => now()->subDay()]);

        $this->assertSame([$latest->id], $history->inbox(perPage: 1)->pluck('id')->all());
        $this->assertSame([$other->id], $history->inbox(page: 2, perPage: 1)->pluck('id')->all());
        $this->assertSame(2, $history->inbox(page: 3, perPage: 1)->total());
        $thread = $history->thread($second->id);
        $this->assertSame($latest->id, $thread->id);
        $this->assertSame($second->id, $thread->last_incoming_id);
        $this->assertSame(now()->addMinute()->toDateTimeString(), $thread->occurred_at);
        $page = $history->messages($first->id, 1, 2);
        $this->assertSame(3, $page->total());
        $this->assertSame([$latest->id, $second->id], $page->pluck('id')->all());
        $this->assertSame([$first->id], $history->messages($first->id, 2, 2)->pluck('id')->all());
    }

    public function test_only_external_participants_match_contact_cards_and_unknown_anchors_fail_closed(): void
    {
        $history = app(ThreadHistory::class);
        $this->text('Inbound', '617-555-0142');
        $this->text('Outbound', '(617) 555 0198', incoming: false);
        $this->assertTrue($history->hasContact(self::CONTACT));
        $this->assertTrue($history->hasContact('+16175550198'));
        $this->assertFalse($history->hasContact(self::LINE));
        $this->assertFalse($history->hasContact('+16175550123'));
        $this->assertFalse($history->hasContact(''));

        $this->expectException(ModelNotFoundException::class);
        $history->thread(9999999);
    }
}
