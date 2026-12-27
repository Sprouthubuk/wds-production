<?php

namespace Tests\Feature;

use App\Mail\WinnerNotified;
use App\Models\Competition;
use App\Models\Draw;
use App\Models\User;
use App\Models\Winner;
use App\Services\CheckoutService;
use App\Services\DrawService;
use App\Services\Payments\PaymentResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\VerityFakes;
use Tests\TestCase;

/**
 * Nobody hears of a draw win before the reveal. Verity draws about a minute after the drand round and
 * DrawService::sync mirrors the winner straight away; the winner and the public only find out when the
 * win is announced (winners.announced_at, set once by DrawService::announce): at publish, by "Send winner
 * email now", by "Reveal redraw winner", or by the auto-reveal fallback.
 */
class DrawRevealHoldTest extends TestCase
{
    use RefreshDatabase, VerityFakes;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-30 12:00:00');
        $this->fakeVerity();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buy(Competition $c, int $qty, string $email, string $name): void
    {
        $ref = $this->postJson('/api/checkout', [
            'customer' => ['email' => $email, 'name' => $name, 'phone' => '0', 'dateOfBirth' => '1990-05-05'],
            'items' => [['competitionId' => $c->id, 'qty' => $qty]], 'ageConfirmed' => true, 'termsAccepted' => true,
        ])->assertOk()->json('reference');
        app(CheckoutService::class)->handlePaymentResult(new PaymentResult($ref, 'paid'));
    }

    /** Three entrants, closed at CLOSES_AT and drawn by Verity on ROUND at 20:01:05. Not published. */
    private function drawn(): Draw
    {
        Carbon::setTestNow('2026-10-30 12:00:00');
        $c = $this->publishedCompetition(['closes_at' => self::CLOSES_AT, 'draw_at' => '2026-10-30 20:30:00']);
        $this->buy($c, 3, 'alex@example.com', 'Alex Smith');
        $this->buy($c, 2, 'sam@example.com', 'Sam Jones');
        $this->buy($c, 2, 'jo@example.com', 'Jo Brown');
        Carbon::setTestNow('2026-10-30 20:00:05');
        $this->artisan('verity:process-due')->assertSuccessful();
        Carbon::setTestNow('2026-10-30 20:01:05');
        $this->artisan('verity:process-due')->assertSuccessful();
        $draw = Draw::where('competition_id', $c->id)->firstOrFail();
        $this->assertSame('drawn', $draw->status);

        return $draw;
    }

    private function current(Draw $draw): Winner
    {
        $draw->refresh();

        return Winner::with('ticket')->where('draw_id', $draw->id)->where('ticket_id', $draw->winning_ticket_id)->firstOrFail();
    }

    /** The entrant's own account view of this competition. */
    private function entryOf(Winner $w): array
    {
        $user = User::where('email', $w->ticket->email)->first() ?? User::factory()->create(['email' => $w->ticket->email]);

        return collect($this->actingAs($user)->getJson('/api/me/entries')->assertOk()->json('data'))->firstWhere('slug', $w->competition->slug);
    }

    private function publicDraw(Draw $draw): array
    {
        return collect($this->getJson('/api/draws')->assertOk()->json('data'))->firstWhere('id', $draw->id) ?? [];
    }

    private function publicWinnerNames(): array
    {
        return array_column($this->getJson('/api/winners')->assertOk()->json('data'), 'name');
    }

    private function adminWinner(Draw $draw, int $winnerId): array
    {
        $row = collect($this->actingAs($this->admin)->getJson('/api/admin/draws')->assertOk()->json())->firstWhere('draw.id', $draw->id);

        return collect($row['draw']['winners'])->firstWhere('id', $winnerId);
    }

    private function forfeitAndRedraw(Winner $w): Winner
    {
        Carbon::setTestNow(self::FORFEIT_AT);
        $this->actingAs($this->admin)->postJson("/api/admin/winners/{$w->id}/forfeit", ['reason' => 'no_response', 'redraw' => true, 'confirm' => true])->assertOk();
        Carbon::setTestNow('2026-11-06 21:59:00');
        $this->artisan('verity:process-due')->assertSuccessful();

        return Winner::with('ticket')->where('draw_id', $w->draw_id)->where('redraw_number', 1)->firstOrFail();
    }

    public function test_a_drawn_but_unpublished_winner_is_told_nothing_and_shown_nowhere(): void
    {
        $draw = $this->drawn();
        $w = $this->current($draw);
        $w->update(['show_on_site' => true]);   // even if it were ticked (the update route refuses it: see below)

        $entry = $this->entryOf($w);
        $this->assertFalse($entry['won']);
        $this->assertSame('closed', $entry['status'], 'The account says "Closed · draw …", not "Drawn", until the reveal');
        $this->assertNull($w->fresh()->announced_at);
        $this->assertSame([], $this->publicDraw($draw), 'An unpublished draw is not on the Live draws list');
        $this->assertNotContains($w->display_name, $this->publicWinnerNames());
        Mail::assertNotQueued(WinnerNotified::class);
    }

    public function test_publish_announces_the_winner_once(): void
    {
        $draw = $this->drawn();
        $w = $this->current($draw);
        Carbon::setTestNow('2026-10-30 20:45:00');
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/publish")->assertOk();

        $this->assertSame('2026-10-30 20:45:00', $w->fresh()->announced_at?->format('Y-m-d H:i:s'));
        $entry = $this->entryOf($w);
        $this->assertTrue($entry['won']);
        $this->assertSame('drawn', $entry['status']);
        $listed = $this->publicDraw($draw);
        $this->assertSame($w->ticket->display(50), $listed['winningTicket']);
        $this->assertSame($w->display_name, $listed['winner']);
        Mail::assertQueued(WinnerNotified::class, 1);
        Mail::assertQueued(WinnerNotified::class, fn (WinnerNotified $m) => $m->hasTo($w->ticket->email));

        // Publish again, announce again: nothing more is sent and the time doesn't move.
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/publish")->assertStatus(422);
        Carbon::setTestNow('2026-10-30 21:00:00');
        $this->assertFalse(app(DrawService::class)->announce($w->fresh()));
        $this->actingAs($this->admin)->postJson("/api/admin/winners/{$w->id}/announce")->assertStatus(422);
        $this->assertSame('2026-10-30 20:45:00', $w->fresh()->announced_at?->format('Y-m-d H:i:s'));
        Mail::assertQueued(WinnerNotified::class, 1);

        // Now it can be shown on the site, and it is.
        $this->actingAs($this->admin)->putJson("/api/admin/winners/{$w->id}", ['showOnSite' => true])->assertOk();
        $this->assertContains($w->display_name, $this->publicWinnerNames());
    }

    public function test_send_winner_email_now_emails_once_but_reveals_nothing_publicly(): void
    {
        $draw = $this->drawn();
        $w = $this->current($draw);
        $this->assertTrue($this->adminWinner($draw, $w->id)['canSendNow']);

        $this->actingAs($this->admin)->postJson("/api/admin/winners/{$w->id}/announce")->assertOk();
        Mail::assertQueued(WinnerNotified::class, 1);
        $this->assertNotNull($w->fresh()->announced_at);
        $this->assertFalse($this->adminWinner($draw, $w->id)['canSendNow']);
        $this->assertTrue($this->entryOf($w)['won'], 'The winner has been told, so their account says so');

        // The public result still waits for the publish.
        $this->assertSame('drawn', $draw->fresh()->status);
        $this->assertSame([], $this->publicDraw($draw));
        $this->getJson("/api/draws/{$draw->id}/certificate")->assertNotFound();
        $this->actingAs($this->admin)->putJson("/api/admin/winners/{$w->id}", ['showOnSite' => true])->assertOk();
        $this->assertNotContains($w->display_name, $this->publicWinnerNames(), 'The winners list waits for the published result too');
        // Another entrant still sees a closed competition, not "Drawn".
        $other = \App\Models\Ticket::where('competition_id', $draw->competition_id)->where('email', '!=', $w->ticket->email)->firstOrFail();
        $this->assertSame('closed', collect($this->actingAs(User::factory()->create(['email' => $other->email]))->getJson('/api/me/entries')->json('data'))[0]['status']);

        // Publishing later doesn't send a second email.
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/publish")->assertOk();
        Mail::assertQueued(WinnerNotified::class, 1);
        $this->assertSame($w->display_name, $this->publicDraw($draw)['winner']);
        $this->assertContains($w->display_name, $this->publicWinnerNames());
    }

    public function test_a_redraw_after_publishing_stays_hidden_until_it_is_revealed(): void
    {
        $draw = $this->drawn();
        $original = $this->current($draw);
        app(DrawService::class)->publish($draw);
        Mail::assertQueued(WinnerNotified::class, 1);

        $new = $this->forfeitAndRedraw($original);
        $this->assertSame($new->ticket_id, $draw->fresh()->winning_ticket_id);
        $this->assertNull($new->announced_at);

        // Hidden: the public list waits ("Redraw pending"), the account says nothing, no email.
        $listed = $this->publicDraw($draw);
        $this->assertNull($listed['winningTicket']);
        $this->assertNull($listed['winner']);
        $this->assertSame('Redraw pending', $listed['note']);
        $this->assertFalse($this->entryOf($new)['won']);
        $this->actingAs($this->admin)->putJson("/api/admin/winners/{$new->id}", ['showOnSite' => true])->assertStatus(422);
        $this->assertNotContains($new->display_name, $this->publicWinnerNames());
        $cert = $this->getJson("/api/draws/{$draw->id}/certificate")->assertOk()->json('certificate.winners');
        $this->assertNull($cert[1]['name'], 'The certificate summary has no name for an unrevealed redraw winner');
        Mail::assertQueued(WinnerNotified::class, 1);
        $this->assertTrue($this->adminWinner($draw, $new->id)['canRevealRedraw']);

        // Revealed: shown and emailed, once.
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/reveal-redraw")->assertOk();
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/reveal-redraw")->assertStatus(422);
        Mail::assertQueued(WinnerNotified::class, 2);
        Mail::assertQueued(WinnerNotified::class, fn (WinnerNotified $m) => $m->hasTo($new->ticket->email));
        $listed = $this->publicDraw($draw);
        $this->assertSame($new->ticket->display(50), $listed['winningTicket']);
        $this->assertSame($new->display_name, $listed['winner']);
        $this->assertNull($listed['note']);
        $this->assertTrue($this->entryOf($new)['won']);
        if ($original->ticket->email !== $new->ticket->email) {
            $this->assertFalse($this->entryOf($original->fresh())['won'], 'A forfeited winner is not shown as a winner');
        }
        $this->assertSame($new->display_name, $this->getJson("/api/draws/{$draw->id}/certificate")->json('certificate.winners.1.name'));
    }

    /**
     * The competition page's result panel (GET /api/competitions/{slug}: result). Nothing until the result is
     * published; then the draw, its verify page and, once announced, the winner as "First I." and the ticket.
     */
    public function test_the_competition_shows_its_result_only_once_published_and_announced(): void
    {
        $draw = $this->drawn();
        $c = $draw->competition;
        $w = $this->current($draw);
        $result = fn () => $this->getJson("/api/competitions/{$c->slug}")->assertOk()->json('data.result');
        $listed = fn () => collect($this->getJson('/api/competitions')->assertOk()->json('data'))->firstWhere('slug', $c->slug)['result'];

        $this->assertSame('drawn', $this->getJson("/api/competitions/{$c->slug}")->json('data.status'));
        $this->assertNull($result(), 'Drawn but not published: no result at all');
        $this->actingAs($this->admin)->postJson("/api/admin/winners/{$w->id}/announce")->assertOk();
        $this->assertNull($result(), 'The winner has been emailed, but the public result still waits for the publish');

        Carbon::setTestNow('2026-10-30 20:45:00');
        $this->actingAs($this->admin)->postJson("/api/admin/draws/{$draw->id}/publish")->assertOk();
        $r = $result();
        $this->assertSame($draw->id, $r['drawId']);
        $this->assertSame($w->display_name, $r['winner']);
        $this->assertMatchesRegularExpression('/^\S+ \S\.$/', $r['winner'], 'First name and initial only');
        $this->assertSame($w->ticket->display(50), $r['ticket']);
        $this->assertStringEndsWith("/verify/{$draw->id}", $r['verifyUrl']);
        $this->assertNotNull($r['drawnAt']);
        $this->assertNull($r['note']);
        $this->assertSame($r, $listed(), 'The competitions list carries the same result (cards and the home page)');
        // Still in someone's basket: the basket's check says closed, and the website shows the line as unavailable.
        $quote = $this->postJson('/api/basket/quote', ['items' => [['competitionId' => $c->id, 'qty' => 1]]])->assertOk()->json('data.0');
        $this->assertFalse($quote['open']);
        $this->assertSame('closed', $quote['state']);

        // A redraw waiting to be revealed: the draw is still published, but no winner is shown.
        $this->forfeitAndRedraw($w->fresh());
        $r = $result();
        $this->assertNull($r['winner']);
        $this->assertNull($r['ticket']);
        $this->assertSame('Redraw pending', $r['note']);

        // A live competition has no result.
        $live = $this->publishedCompetition(['slug' => 'still-live']);
        $this->assertNull($this->getJson('/api/competitions/still-live')->json('data.result'));
        $this->assertSame('live', $live->fresh()->status);
    }

    public function test_auto_reveal_publishes_a_drand_draw_after_the_set_hours_only(): void
    {
        $draw = $this->drawn();   // drawn at 20:01:05
        $w = $this->current($draw);

        Carbon::setTestNow('2026-10-30 22:59:00');
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        $this->assertSame('drawn', $draw->fresh()->status);
        Mail::assertNotQueued(WinnerNotified::class);

        config(['raffle.draws.auto_reveal_after_hours' => 0]);
        Carbon::setTestNow('2026-10-31 09:00:00');
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        config(['raffle.draws.auto_reveal_after_hours' => null]);
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        $this->assertSame('drawn', $draw->fresh()->status, 'Off when the setting is 0 or empty');

        config(['raffle.draws.auto_reveal_after_hours' => 3]);
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        $this->assertSame('published', $draw->fresh()->status);
        $this->assertNotNull($w->fresh()->announced_at);
        Mail::assertQueued(WinnerNotified::class, 1);
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        Mail::assertQueued(WinnerNotified::class, 1);

        // A redraw on the published draw: revealed once it has waited the same time.
        $new = $this->forfeitAndRedraw($w->fresh());
        Carbon::setTestNow('2026-11-07 00:58:00');
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        $this->assertNull($new->fresh()->announced_at);
        Carbon::setTestNow('2026-11-07 01:00:00');
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        $this->assertNotNull($new->fresh()->announced_at);
        Mail::assertQueued(WinnerNotified::class, 2);
    }

    public function test_auto_reveal_never_touches_an_external_or_physical_draw(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        $c = $this->publishedCompetition(['draw_method' => Competition::DRAW_PHYSICAL, 'total_tickets' => 150, 'max_per_person' => null,
            'closes_at' => '2026-10-30 20:00:00', 'draw_at' => '2026-10-30 20:30:00', 'postal_closes_at' => '2026-10-28 20:00:00']);
        $this->buy($c, 3, 'a@example.com', 'Ann Able');
        $this->buy($c, 2, 'b@example.com', 'Bo Best');
        Carbon::setTestNow('2026-10-30 19:30:00');
        $this->actingAs($this->admin)->postJson("/api/admin/competitions/{$c->id}/close-entries")->assertOk();
        $this->actingAs($this->admin)->postJson("/api/admin/competitions/{$c->id}/external-result", ['ticket' => 4, 'livestreamUrl' => 'https://www.youtube.com/live/abc'])->assertOk();
        $draw = Draw::where('competition_id', $c->id)->firstOrFail();
        $this->assertSame(['external', 'drawn'], [$draw->method, $draw->status]);

        Carbon::setTestNow('2026-11-02 12:00:00');
        $this->artisan('draws:auto-reveal')->assertSuccessful();
        $this->assertSame('drawn', $draw->fresh()->status);
        $this->assertNull($this->current($draw)->announced_at);
        Mail::assertNotQueued(WinnerNotified::class);
    }

    public function test_show_on_site_is_refused_until_the_winner_is_announced(): void
    {
        $draw = $this->drawn();
        $w = $this->current($draw);
        $this->actingAs($this->admin)->putJson("/api/admin/winners/{$w->id}", ['showOnSite' => true])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'announced'));
        $this->assertFalse((bool) $w->fresh()->show_on_site);
        $this->actingAs($this->admin)->putJson("/api/admin/winners/{$w->id}", ['showOnSite' => false, 'handover' => 'contacted'])->assertOk();

        // A past winner added by hand (no draw) is not held back.
        $past = Winner::create(['display_name' => 'Mark R.', 'prize' => 'Alpina D3']);
        $this->actingAs($this->admin)->putJson("/api/admin/winners/{$past->id}", ['showOnSite' => true])->assertOk();
        $this->assertContains('Mark R.', $this->publicWinnerNames());
    }

    public function test_the_migration_backfill_keeps_an_already_published_result_visible(): void
    {
        $draw = $this->drawn();
        $w = $this->current($draw);
        // As production is before this change: published, with no announced_at on any winner.
        $draw->update(['status' => 'published', 'published_at' => '2026-10-30 20:40:00']);
        $w->update(['show_on_site' => true]);
        $unpublished = $this->drawn();   // a second competition, drawn but not published: left alone
        DB::table('winners')->update(['announced_at' => null]);

        $migration = require database_path('migrations/2026_12_19_000001_add_announced_at_to_winners.php');
        $migration->backfill();

        $this->assertSame('2026-10-30 20:40:00', $w->fresh()->announced_at?->format('Y-m-d H:i:s'));
        $this->assertNull($this->current($unpublished)->announced_at);
        $this->assertSame(1, Winner::whereNotNull('announced_at')->count());
        $this->assertSame($w->display_name, $this->publicDraw($draw)['winner']);
        $this->assertContains($w->display_name, $this->publicWinnerNames());
        $this->assertTrue($this->entryOf($w)['won']);
        Mail::assertNotQueued(WinnerNotified::class);
    }
}
