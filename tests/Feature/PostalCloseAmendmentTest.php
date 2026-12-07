<?php

namespace Tests\Feature;

use App\Exceptions\EntryException;
use App\Models\Competition;
use App\Models\CompetitionEvent;
use App\Models\Draw;
use App\Models\PostalEntry;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\Draws\VerityDrawEngine;
use App\Services\Payments\PaymentResult;
use App\Services\PostalCloseAmendments;
use App\Services\PostalEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Sprouthub\Verity\Console\ProcessDueCommand;
use Sprouthub\Verity\Mail\PlainNotice;
use Sprouthub\Verity\Models\AuditEvent;
use Sprouthub\Verity\Services\AuditLog;
use Sprouthub\Verity\Verifier\RecordVerifier;
use Tests\Concerns\VerityFakes;
use Tests\TestCase;

/**
 * competitions:amend-postal-close: a published competition's postal deadline moves later, to its close (the same
 * deadline as online entries), only while entries are open or not yet open, and only with a public record (audit
 * chain, witness email, anchor, Admin's history, /verify). Plus the migration that keeps a published competition's
 * old default deadline until it is amended this way.
 */
class PostalCloseAmendmentTest extends TestCase
{
    use RefreshDatabase, VerityFakes;

    private const REASON = 'Free postal entry now has the same deadline as online entry.';

    private User $admin;

    private string $anchorLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeVerity();
        Queue::fake();
        Mail::fake();
        Carbon::setTestNow('2026-12-07 12:00:00');
        $this->anchorLog = tempnam(sys_get_temp_dir(), 'anchor');
        config([
            'raffle.payments.driver' => 'fake',
            'verity.anchor_recipients' => ['witness@example.test'],
            'verity.anchor_log' => $this->anchorLog,
            'verity.anchor_log_check' => true,
            'verity.drand.clock_check_at_close' => true,
            'verity.seed_key' => 'base64:'.base64_encode(random_bytes(32)),
            'verity.owner_pepper' => 'test-pepper',
        ]);
        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'owner@example.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        @unlink($this->anchorLog);
        parent::tearDown();
    }

    /** Live, closing Thu 24 Dec 19:00, postal entries stopping Tue 22 Dec 19:00 (as published under the old rule). */
    private function live(array $overrides = []): Competition
    {
        return $this->publishedCompetition(array_merge([
            'slug' => 'bmw', 'title' => 'BMW', 'closes_at' => '2026-12-24 19:00:00', 'draw_at' => '2026-12-24 19:30:00',
            'postal_closes_at' => '2026-12-22 19:00:00', 'draw_method' => Competition::DRAW_PHYSICAL, 'skill_question' => self::skillQ(),
        ], $overrides));
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function amend(Competition|string $c, bool $apply = true, array $options = []): array
    {
        $code = Artisan::call('competitions:amend-postal-close', $options + ['slug' => is_string($c) ? $c : $c->slug,
            '--reason' => self::REASON, '--by' => $this->admin->email, '--apply' => $apply]);

        return [$code, Artisan::output()];
    }

    private function assertRefused(Competition $c, string $why, array $options = []): void
    {
        $was = $c->fresh()->postal_closes_at?->toDateTimeString();
        foreach ([false, true] as $apply) {
            [$code, $out] = $this->amend($c, $apply, $options);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString($why, $out);
            $this->assertStringContainsString('Nothing written.', $out);
        }
        $this->assertSame($was, $c->fresh()->postal_closes_at?->toDateTimeString());
        $this->assertSame(0, AuditEvent::where('type', VerityDrawEngine::AMENDED)->count());
        $this->assertSame(0, CompetitionEvent::where('action', 'terms_amended')->count());
        Mail::assertNotSent(PlainNotice::class);
    }

    private function buy(Competition $c, int $qty, string $email): void
    {
        $ref = $this->postJson('/api/checkout', [
            'customer' => ['email' => $email, 'name' => 'Ann A', 'phone' => '0', 'dateOfBirth' => '1990-01-01'],
            'items' => [['competitionId' => $c->id, 'qty' => $qty]], 'ageConfirmed' => true, 'termsAccepted' => true,
            'skillAnswers' => [$c->id => self::skillQ()['correct']],
        ])->assertOk()->json('reference');
        app(CheckoutService::class)->handlePaymentResult(new PaymentResult($ref, 'paid'));
    }

    private function logPostal(Competition $c, string $email, string $received): PostalEntry
    {
        return app(PostalEntryService::class)->log($c->fresh(), ['name' => 'Pat P', 'address' => '1 High St', 'date_of_birth' => '1990-01-01',
            'email' => $email, 'received_on' => $received], $this->admin);
    }

    // ----- the record -----

    public function test_a_dry_run_shows_the_change_and_writes_nothing(): void
    {
        $c = $this->live();
        [$code, $out] = $this->amend($c, false);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Dry run', $out);
        $this->assertStringContainsString('Postal deadline: Tuesday 22 December 2026, 7:00pm (UK time) → Thursday 24 December 2026, 7:00pm (UK time) (the close)', $out);
        $this->assertStringContainsString('Allowed. Nothing written.', $out);
        $this->assertSame('2026-12-22 19:00:00', $c->fresh()->postal_closes_at->toDateTimeString());
        $this->assertSame(0, AuditEvent::where('type', VerityDrawEngine::AMENDED)->count());
        Mail::assertNotSent(PlainNotice::class);
    }

    public function test_a_live_competition_with_entries_is_moved_to_the_close_on_the_record(): void
    {
        $c = $this->live();
        $this->buy($c, 3, 'ann@example.com');
        $this->logPostal($c, 'pat@example.com', '2026-12-05 09:00:00');
        $engine = DB::table('verity_competitions')->where('ref', $c->verity_ref)->first();
        $before = $c->fresh()->getAttributes();

        [$code, $out] = $this->amend($c);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Done: postal entries now close with the competition, Thursday 24 December 2026, 7:00pm (UK time)', $out);

        // Only the postal deadline changed (now empty: the close, which follows any extension); Verity's row is untouched.
        $after = $c->fresh()->getAttributes();
        $this->assertNull($after['postal_closes_at']);
        unset($before['postal_closes_at'], $after['postal_closes_at'], $before['updated_at'], $after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertEquals($engine, DB::table('verity_competitions')->where('ref', $c->verity_ref)->first());
        $this->assertSame('2026-12-24 19:00:00', $c->fresh()->postalClosesAt()->toDateTimeString());

        $event = AuditEvent::where('type', 'competition.amended')->sole();
        $payload = (array) $event->payload;
        ksort($payload);
        $this->assertSame([
            'before_opening' => false, 'by' => 'admin:'.$this->admin->id, 'closes_at' => '2026-12-24T19:00:00Z', 'competition' => $c->verity_ref,
            'entries' => 4, 'field' => 'postal_closes_at', 'from' => '2026-12-22T19:00:00Z', 'reason' => self::REASON, 'to' => '2026-12-24T19:00:00Z',
        ], $payload);
        $this->assertTrue(AuditLog::verifyChain()['valid']);

        // The witnesses get the amendment, then the anchor of the chain that has it.
        $sent = Mail::sent(PlainNotice::class);
        $this->assertCount(2, $sent);
        $this->assertTrue($sent->every(fn ($m) => $m->hasTo('witness@example.test')));
        $this->assertStringContainsString('Postal deadline moved later, to the close: Thursday 24 December 2026, 7:00pm UK time (was Tuesday 22 December 2026, 7:00pm)', $sent[0]->body);
        $this->assertStringContainsString("seq {$event->seq}, hash {$event->hash}", $sent[0]->body);
        $this->assertStringNotContainsString($this->admin->email, $sent[0]->body);
        $this->assertStringContainsString("seq={$event->seq} head={$event->hash}", $sent[1]->body);
        $this->assertStringContainsString("seq={$event->seq} head={$event->hash}", (string) file_get_contents($this->anchorLog));

        // Admin's history and the draws trail.
        $history = $this->actingAs($this->admin)->getJson("/api/admin/competitions/{$c->id}/history")->assertOk()->json('data.0');
        $this->assertSame(['terms_amended', $this->admin->email], [$history['action'], $history['by']]);
        $this->assertStringStartsWith('Postal deadline moved later, to the close: Thursday 24 December 2026, 7:00pm UK time (was Tuesday 22 December 2026, 7:00pm)', $history['summary']);
        $this->assertStringContainsString(self::REASON, $history['summary']);
        $trail = collect($this->actingAs($this->admin)->getJson('/api/admin/draws')->json())->firstWhere('competitionId', $c->id)['trail'] ?? [];
        $this->assertContains('competition.amended', array_column($trail, 'type'));

        // The public API, and an envelope received after the old deadline is now in.
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/competitions/{$c->slug}")->assertJsonPath('data.postalClosesAt', '2026-12-24T19:00:00+00:00')->assertJsonPath('data.postalClosesAtCustom', null);
        Carbon::setTestNow('2026-12-24 18:58:00');
        $this->assertSame('allocated', $this->logPostal($c, 'kim@example.com', '2026-12-24 18:57:00')->status);
    }

    public function test_the_chain_invariants_and_the_public_record_still_verify_and_show_it(): void
    {
        $c = $this->live();
        cache()->put(ProcessDueCommand::HEARTBEAT, now()->getTimestamp());
        $this->artisan('verity:anchor')->assertSuccessful();
        $this->buy($c, 2, 'ann@example.com');
        $this->assertSame(0, $this->amend($c)[0]);

        $code = Artisan::call('verity:check', ['--strict' => true]);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('FAIL', $out);
        $this->artisan('verity:invariants')->assertSuccessful();

        config(['verity.drand.clock_check_at_close' => false]);
        Carbon::setTestNow('2026-12-24 19:00:30');
        $this->actingAs($this->admin)->postJson("/api/admin/competitions/{$c->id}/close-entries")->assertOk();
        $this->actingAs($this->admin)->postJson("/api/admin/competitions/{$c->id}/external-result", ['ticket' => 1, 'livestreamUrl' => 'https://www.youtube.com/live/abc'])->assertOk();
        $draw = Draw::where('competition_id', $c->id)->firstOrFail();
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/publish")->assertOk();

        $event = AuditEvent::where('type', 'competition.amended')->sole();
        $res = $this->getJson("/api/draws/{$draw->id}/certificate")->assertOk()
            ->assertJsonPath('certificate.amendments.0.field', 'postal_closes_at')
            ->assertJsonPath('certificate.amendments.0.summary', 'Postal deadline moved later, to the close: Thursday 24 December 2026, 7:00pm UK time (was Tuesday 22 December 2026, 7:00pm)')
            ->assertJsonPath('certificate.amendments.0.reason', self::REASON)
            ->assertJsonPath('certificate.amendments.0.seq', (int) $event->seq)
            ->assertJsonPath('certificate.amendments.0.hash', $event->hash);
        $this->assertStringNotContainsString($this->admin->email, (string) $res->getContent());
        $rows = RecordVerifier::verify($res->json('data'));
        $this->assertFalse(RecordVerifier::failed($rows), json_encode(array_values(array_filter($rows, fn ($r) => $r[0] === 'FAIL'))));
    }

    public function test_a_coming_soon_competition_can_be_amended_too(): void
    {
        $c = app(VerityDrawEngine::class)->publish(Competition::create([
            'slug' => 'soon', 'title' => 'Soon', 'category' => 'parts', 'status' => 'draft', 'images' => [['src' => '/x.jpg', 'alt' => 'X']],
            'ticket_price_pence' => 500, 'bundles' => [], 'total_tickets' => 100, 'opens_at' => '2026-12-10 09:00:00',
            'closes_at' => '2026-12-24 19:00:00', 'postal_closes_at' => '2026-12-22 19:00:00', 'draw_at' => '2026-12-24 19:30:00',
            'draw_method' => Competition::DRAW_PHYSICAL, 'postal_entry_enabled' => true, 'skill_question' => self::skillQ(),
        ]));
        $this->assertSame('coming_soon', $c->status);
        $this->assertSame(0, $this->amend($c)[0]);
        $this->assertNull($c->fresh()->postal_closes_at);
        $this->assertTrue(AuditEvent::where('type', 'competition.amended')->sole()->payload['before_opening']);
    }

    // ----- refusals -----

    public function test_it_only_moves_the_deadline_later_to_the_close_and_only_once(): void
    {
        // Already the close: by default, or set to the close.
        $this->assertRefused($this->live(['slug' => 'default', 'postal_closes_at' => null]), 'Postal entries already close when the competition closes');
        $this->assertRefused($this->live(['slug' => 'same', 'postal_closes_at' => '2026-12-24 19:00:00']), 'Postal entries already close when the competition closes');

        // Once moved, again is refused.
        $c = $this->live();
        $this->assertSame(0, $this->amend($c)[0]);
        Mail::fake();
        DB::table('competition_events')->delete();
        $events = AuditEvent::where('type', 'competition.amended')->count();
        [$code, $out] = $this->amend($c);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('already close when the competition closes', $out);
        $this->assertSame($events, AuditEvent::where('type', 'competition.amended')->count());

        // The command takes no date: it can't move the deadline anywhere but the close.
        $definition = Artisan::all()['competitions:amend-postal-close']->getDefinition();
        $this->assertSame(['slug'], array_values(array_diff(array_keys($definition->getArguments()), ['command'])));
        $standard = ['help', 'silent', 'quiet', 'verbose', 'version', 'ansi', 'no-interaction', 'env'];
        $this->assertSame(['reason', 'by', 'apply'], array_values(array_diff(array_keys($definition->getOptions()), $standard)));
    }

    public function test_it_refuses_after_the_close_and_once_entries_have_closed(): void
    {
        $c = $this->live();
        Carbon::setTestNow('2026-12-24 19:00:01');
        $this->assertRefused($c, 'Its closing time has passed.');

        $closed = $this->live(['slug' => 'closed', 'closes_at' => '2026-12-28 19:00:00', 'draw_at' => '2026-12-28 19:30:00']);
        $closed->update(['status' => 'closed']);
        $this->assertRefused($closed, "It's closed: only a published competition that is coming soon or live can be amended.");
    }

    public function test_it_refuses_drafts_free_competitions_and_no_postal_route(): void
    {
        $draft = Competition::create(['slug' => 'draft', 'title' => 'Draft', 'category' => 'cars', 'status' => 'draft', 'ticket_price_pence' => 100, 'bundles' => [],
            'total_tickets' => 10, 'closes_at' => '2026-12-24 19:00:00', 'postal_closes_at' => '2026-12-22 19:00:00', 'postal_entry_enabled' => true]);
        $this->assertRefused($draft, "It's draft and not published");

        $this->assertRefused($this->live(['slug' => 'free', 'ticket_price_pence' => 0, 'bundles' => [], 'max_per_person' => 1, 'skill_question' => null]), 'It has no free postal route.');
        $this->assertRefused($this->live(['slug' => 'no-postal', 'postal_entry_enabled' => false]), 'It has no free postal route.');

        [$code, $out] = $this->amend('nope');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No competition has the slug nope.', $out);
    }

    public function test_it_needs_a_reason_an_active_admin_and_witnesses(): void
    {
        $c = $this->live();
        $this->assertRefused($c, 'Give a reason of 10 to 300 characters', ['--reason' => 'short']);
        $this->assertRefused($c, '--by= an active admin', ['--by' => 'nobody@example.test']);
        $staff = User::factory()->create(['role' => 'staff', 'email' => 'staff@example.test']);
        $this->assertRefused($c, '--by= an active admin', ['--by' => $staff->email]);

        config(['verity.anchor_recipients' => []]);
        $this->assertRefused($c, 'VERITY_ANCHOR_EMAILS is not set');
    }

    public function test_a_change_between_the_check_and_the_write_is_caught_and_nothing_is_written(): void
    {
        $c = $this->live();
        $c->update(['postal_closes_at' => null]); // moved some other way after the command loaded it
        $events = AuditEvent::count();
        try {
            app(PostalCloseAmendments::class)->apply($c->setRawAttributes(array_merge($c->getAttributes(), ['postal_closes_at' => '2026-12-22 19:00:00'])), self::REASON, $this->admin);
            $this->fail('refused inside the transaction');
        } catch (EntryException $e) {
            $this->assertStringContainsString('already close when the competition closes', $e->getMessage());
        }
        $this->assertSame($events, AuditEvent::count());
    }

    // ----- the migration -----

    public function test_the_migration_keeps_the_published_deadline_until_it_is_amended(): void
    {
        $published = $this->live(['slug' => 'pub', 'postal_closes_at' => null]);
        $own = $this->live(['slug' => 'own', 'postal_closes_at' => '2026-12-20 09:00:00']);
        $free = $this->live(['slug' => 'free', 'ticket_price_pence' => 0, 'bundles' => [], 'max_per_person' => 1, 'skill_question' => null, 'postal_closes_at' => null]);
        $draft = Competition::create(['slug' => 'draft', 'title' => 'Draft', 'category' => 'cars', 'status' => 'draft', 'ticket_price_pence' => 100, 'bundles' => [],
            'total_tickets' => 10, 'closes_at' => '2026-12-24 19:00:00', 'postal_entry_enabled' => true]);

        (require database_path('migrations/2026_12_07_000001_keep_published_postal_deadlines.php'))->up();

        $this->assertSame('2026-12-22 19:00:00', $published->fresh()->postal_closes_at->toDateTimeString(), 'as published: 48 hours before the close');
        $this->assertSame('2026-12-20 09:00:00', $own->fresh()->postal_closes_at->toDateTimeString());
        $this->assertNull($free->fresh()->postal_closes_at);
        $this->assertNull($draft->fresh()->postal_closes_at, 'a draft takes the new default, the close');
        $this->assertSame('2026-12-24 19:00:00', $draft->fresh()->postalClosesAt()->toDateTimeString());

        // Then the command moves it, on the record.
        $this->assertSame(0, $this->amend($published)[0]);
        $this->assertSame('2026-12-24 19:00:00', $published->fresh()->postalClosesAt()->toDateTimeString());
    }
}
