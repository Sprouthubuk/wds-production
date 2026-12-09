<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Draw;
use App\Models\Order;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\Payments\PaymentResult;
use App\Services\PostalEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Sprouthub\Verity\Models\Competition as VerityCompetition;
use Sprouthub\Verity\Models\Entry;
use Tests\Concerns\VerityFakes;
use Tests\TestCase;

/**
 * The skill question is switched off (config raffle.skill_question = false, Meta RMG, Dec 2026): the free postal route
 * is the free entry route. Switching it off only stops asking NEW entrants:
 *  - nothing stored changes: the competition keeps its saved question, order lines keep the answers given, and every
 *    ticket keeps its number (no migration, no data change);
 *  - a paid online entry made without an answer is accepted and goes into the same draw pool as the earlier ones;
 *  - the draw never filtered on the answer, so old and new entries are drawn from together.
 */
class SkillQuestionOffTest extends TestCase
{
    use RefreshDatabase, VerityFakes;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-30 12:00:00');
        $this->fakeVerity();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buy(Competition $c, int $qty, string $email, ?array $answers = null): Order
    {
        $ref = $this->postJson('/api/checkout', [
            'customer' => ['email' => $email, 'name' => 'Alex Smith', 'phone' => '07700900123', 'dateOfBirth' => '1990-05-05'],
            'items' => [['competitionId' => $c->id, 'qty' => $qty]],
            'ageConfirmed' => true, 'termsAccepted' => true,
        ] + ($answers === null ? [] : ['skillAnswers' => $answers]))->assertOk()->json('reference');
        app(CheckoutService::class)->handlePaymentResult(new PaymentResult($ref, 'paid'));

        return Order::where('reference', $ref)->firstOrFail();
    }

    /** Everything stored about the entries, as rows: compared before and after the switch. */
    private function snapshot(Competition $c): array
    {
        return [
            'competition' => DB::table('competitions')->where('id', $c->id)->first(['skill_question', 'tickets_allocated', 'updated_at']),
            'lines' => DB::table('order_lines')->where('competition_id', $c->id)->orderBy('id')->get(['id', 'qty', 'skill_answer', 'updated_at'])->all(),
            'tickets' => DB::table('tickets')->where('competition_id', $c->id)->orderBy('number')->get(['id', 'number', 'channel', 'verity_entry_id', 'updated_at'])->all(),
            'verity' => Entry::query()->orderBy('number')->get(['id', 'number'])->toArray(),
        ];
    }

    public function test_it_is_off_by_default(): void
    {
        $this->assertFalse(config('raffle.skill_question'));
        $this->assertFalse(Competition::skillQuestionAsked());
    }

    public function test_switching_it_off_leaves_existing_entries_as_they_are_and_new_entries_join_the_same_draw(): void
    {
        // Entries made while the question was asked: 3 online (answered correctly) and 1 free postal entry.
        config(['raffle.skill_question' => true]);
        $c = $this->publishedCompetition(['closes_at' => self::CLOSES_AT, 'draw_at' => '2026-10-30 20:30:00', 'skill_question' => self::skillQ(), 'bundles' => []]);
        $this->postJson('/api/checkout', [
            'customer' => ['email' => 'alex@example.com', 'name' => 'Alex Smith', 'phone' => '0', 'dateOfBirth' => '1990-05-05'],
            'items' => [['competitionId' => $c->id, 'qty' => 1]], 'ageConfirmed' => true, 'termsAccepted' => true,
        ])->assertStatus(422)->assertJsonPath('code', 'skill_wrong'); // asked while it was on
        $old = $this->buy($c, 3, 'alex@example.com', [$c->id => 1]);
        app(PostalEntryService::class)->log($c, ['name' => 'Pat Post', 'address' => '1 High St', 'date_of_birth' => '1990-05-05',
            'email' => 'pat@example.com', 'received_on' => now()->toDateTimeString()], User::factory()->create(['role' => 'staff']));
        $this->assertSame('Bayerische Motoren Werke', $old->lines()->sole()->skill_answer);
        $before = $this->snapshot($c);
        $this->assertSame(4, $c->fresh()->tickets()->count());

        // Switched off: the same rows, untouched.
        config(['raffle.skill_question' => false]);
        $this->assertEquals($before, $this->snapshot($c), 'no stored question, answer, ticket or Verity entry changed');
        $this->assertEquals(self::skillQ(), $c->fresh()->skill_question, 'the saved question is kept (MySQL may reorder JSON keys)');
        $this->assertNull($c->fresh()->skillQuestion(), 'but nobody is asked it');

        // Nothing sends it to the site any more.
        $this->getJson("/api/competitions/{$c->slug}")->assertOk()->assertJsonPath('data.skillQuestion', null);
        $this->postJson('/api/basket/quote', ['items' => [['competitionId' => $c->id, 'qty' => 1]]])->assertOk()->assertJsonPath('data.0.skillQuestion', null);

        // A new paid online entry with no answer is accepted (and an answer sent by an old basket is ignored).
        $new = $this->buy($c, 2, 'sam@example.com');
        $this->buy($c, 1, 'jo@example.com', [$c->id => 0]);
        $this->assertNull($new->lines()->sole()->skill_answer);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $c->fresh()->tickets()->orderBy('number')->pluck('number')->all());

        // The old rows are still exactly as they were.
        $after = $this->snapshot($c);
        $this->assertEquals($before['lines'], array_slice($after['lines'], 0, 1));
        $this->assertEquals($before['tickets'], array_slice($after['tickets'], 0, 4));
        $this->assertEquals($before['verity'], array_slice($after['verity'], 0, 4));

        // The close seals all 7 (old and new) into the draw pool, and the winner is drawn from them.
        Carbon::setTestNow('2026-10-30 20:00:05');
        $this->artisan('verity:process-due')->assertSuccessful();
        $draw = Draw::where('competition_id', $c->id)->firstOrFail();
        $this->assertSame(7, $draw->entries_count);
        $vc = VerityCompetition::where('ref', $c->verity_ref)->firstOrFail();
        $this->assertSame(7, Entry::where('competition_id', $vc->id)->count());
        foreach ($c->tickets()->get() as $t) {
            $this->assertSame((int) $vc->id, (int) Entry::findOrFail($t->verity_entry_id)->competition_id, "ticket {$t->number} is in the sealed pool");
        }
        Carbon::setTestNow('2026-10-30 20:01:05');
        $this->artisan('verity:process-due')->assertSuccessful();
        $this->assertContains($draw->fresh()->winning_number, range(1, 7));
    }

    public function test_a_paid_competition_publishes_without_a_question(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $draft = Competition::create([
            'slug' => 'no-question', 'title' => 'No question', 'category' => 'cars', 'status' => 'draft', 'ticket_price_pence' => 500,
            'total_tickets' => 100, 'closes_at' => now()->addWeek(), 'draw_at' => now()->addWeek()->addHour(),
            'postal_entry_enabled' => true, 'images' => [['src' => '/images/prize.jpg', 'alt' => 'The prize']],
        ]);
        $this->actingAs($admin)->getJson("/api/admin/competitions/{$draft->id}")->assertOk()->assertJsonPath('data.skillQuestionAsked', false);
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$draft->id}/publish", ['openNow' => true])->assertOk();
        $this->assertTrue($draft->fresh()->isPublished());
    }
}
