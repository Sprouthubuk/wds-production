<?php

namespace Tests\Feature;

use App\Http\Resources\SettingsPayload;
use App\Mail\PostalEntryLogged;
use App\Models\Competition;
use App\Models\Setting;
use App\Models\User;
use App\Services\PostalEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\VerityFakes;
use Tests\TestCase;

class PostalCloseTest extends TestCase
{
    use RefreshDatabase, VerityFakes;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->fakeVerity();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function competition(array $overrides = []): Competition
    {
        return $this->publishedCompetition(array_merge([
            'slug' => 'test', 'title' => 'Test car', 'category' => 'cars',
            'ticket_price_pence' => 1495, 'bundles' => [], 'total_tickets' => 100, 'max_per_person' => 10,
            'closes_at' => '2026-12-24 18:00:00', 'draw_at' => '2026-12-24 20:00:00', 'postal_entry_enabled' => true,
        ], $overrides));
    }

    private function postalEntry(Competition $c, string $receivedOn, string $email = 'alex@example.com')
    {
        return app(PostalEntryService::class)->log($c, [
            'name' => 'Alex Smith', 'address' => '1 High St', 'date_of_birth' => '1990-05-05',
            'email' => $email, 'received_on' => $receivedOn,
        ], User::factory()->create(['role' => 'staff']));
    }

    public function test_postal_close_defaults_to_the_close_the_same_deadline_as_online_entries(): void
    {
        $c = $this->competition();

        $this->assertNull($c->postal_closes_at);
        $this->assertTrue($c->postalClosesWithCompetition());
        $this->assertSame('2026-12-24 18:00:00', $c->postalClosesAt()->toDateTimeString());
        $this->assertSame(
            'Postal entries must be received before the closing date and time shown on the competition page. This is the same deadline as online entries. It closes Thursday 24 December 2026, 6:00pm (UK time).',
            $c->postalDeadlineSentence(),
        );
    }

    public function test_an_explicit_postal_close_wins(): void
    {
        $c = $this->competition(['postal_closes_at' => '2026-12-20 09:00:00']);

        $this->assertFalse($c->postalClosesWithCompetition());
        $this->assertSame('2026-12-20 09:00:00', $c->postalClosesAt()->toDateTimeString());
        $this->assertSame('Postal entries must be received by Sunday 20 December 2026, 9:00am (UK time).', $c->postalDeadlineSentence());
    }

    public function test_received_one_minute_before_close_is_accepted(): void
    {
        Mail::fake();
        $c = $this->competition(); // closes 2026-12-24 18:00 UTC

        $entry = $this->postalEntry($c, '2026-12-24 17:59:00');

        $this->assertSame('allocated', $entry->status);
        $this->assertNull($entry->rejection_reason);
        $this->assertNotNull($entry->ticket);
        Mail::assertQueued(PostalEntryLogged::class, fn ($m) => $m->entry->is($entry));
    }

    public function test_received_48_hours_before_close_is_accepted_the_old_rule_is_gone(): void
    {
        $this->assertSame('allocated', $this->postalEntry($this->competition(), '2026-12-22 18:01:00')->status);
        $this->assertSame('allocated', $this->postalEntry($this->competition(['slug' => 'two']), '2026-12-24 12:00:00', 'b@example.com')->status);
    }

    public function test_received_after_the_close_is_rejected(): void
    {
        Mail::fake();
        $c = $this->competition();

        $late = $this->postalEntry($c, '2026-12-24 18:01:00');

        $this->assertSame('rejected', $late->status);
        $this->assertSame('Received after the competition closed', $late->rejection_reason);
        $this->assertNull($late->ticket);
        $this->assertSame('2026-12-24 18:01:00', $late->received_at->toDateTimeString());
        Mail::assertQueued(PostalEntryLogged::class, fn ($m) => $m->entry->is($late) && $m->hasTo('alex@example.com'));
    }

    public function test_after_an_admin_postal_close_the_reason_says_so(): void
    {
        $c = $this->competition(['postal_closes_at' => '2026-12-20 09:00:00']);

        $late = $this->postalEntry($c, '2026-12-20 09:01:00');

        $this->assertSame('rejected', $late->status);
        $this->assertSame('Received after the postal closing date', $late->rejection_reason);
    }

    public function test_the_postal_emails_show_the_ticket_or_reason_and_the_deadline(): void
    {
        $c = $this->competition();
        $in = $this->postalEntry($c, '2026-12-22 09:00:00', 'a@example.com');
        $out = $this->postalEntry($c, '2026-12-24 18:30:00', 'b@example.com');

        $html = (new PostalEntryLogged($in))->render();
        $this->assertStringContainsString('#'.$in->ticket->display(100), $html);
        $this->assertStringContainsString('This is the same deadline as online entries. It closes Thursday 24 December 2026, 6:00pm (UK time).', $html);
        $this->assertStringNotContainsString('48 hours', $html);
        $this->assertStringContainsString('company no. 13330886', $html);

        $rejected = new PostalEntryLogged($out);
        $this->assertStringContainsString('Received after the competition closed', $rejected->render());
        $content = $rejected->content();
        $text = view($content->text, $content->with)->render();
        $this->assertStringContainsString('Reason: Received after the competition closed.', $text);
        $this->assertStringNotContainsString('<', $text);
    }

    public function test_staff_log_the_time_an_envelope_arrived(): void
    {
        $c = $this->competition();
        $staff = User::factory()->create(['role' => 'staff']);
        $entry = ['competitionId' => $c->id, 'name' => 'Sam Lee', 'address' => '2 High St', 'dateOfBirth' => '1990-01-01', 'email' => 'sam@example.com'];

        // The last post before the close, logged before the close (the draw engine takes no entries after it).
        Carbon::setTestNow('2026-12-24 17:59:30');
        $this->actingAs($staff)->postJson('/api/admin/postal', $entry + ['receivedOn' => '2026-12-24T17:59:00Z'])
            ->assertCreated()->assertJsonPath('status', 'allocated');
        Carbon::setTestNow('2026-12-24 18:30:00');
        $this->actingAs($staff)->postJson('/api/admin/postal', ['email' => 'kim@example.com'] + $entry + ['receivedOn' => '2026-12-24T18:01:00Z'])
            ->assertCreated()->assertJsonPath('status', 'rejected')
            ->assertJsonPath('message', 'Entry rejected: Received after the competition closed.');
        $this->actingAs($staff)->postJson('/api/admin/postal', ['email' => 'jo@example.com'] + $entry + ['receivedOn' => '2026-12-25T12:00:00Z'])
            ->assertStatus(422); // in the future
    }

    public function test_the_free_entry_address_defaults_to_knoll_house(): void
    {
        $this->assertSame(
            'WDS Originals Ltd, WDS Competitions – Free Entry, Knoll House, Knoll Road, Camberley, Surrey, GU15 3SY, United Kingdom',
            implode(', ', SettingsPayload::get()['postalEntryAddress']),
        );
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('data.postalEntryAddress.2', 'Knoll House');
    }

    public function test_the_seeder_replaces_a_placeholder_address_but_keeps_a_real_one(): void
    {
        Setting::put('site', ['postalEntryAddress' => ['WDS Competitions — Free Entry', '[POSTAL ADDRESS LINE 1]']]);
        $this->seed();
        $this->assertSame(SettingsPayload::DEFAULTS['postalEntryAddress'], Setting::get('site')['postalEntryAddress']);

        Setting::put('site', ['postalEntryAddress' => ['PO Box 1', 'Town']]);
        $this->seed();
        $this->assertSame(['PO Box 1', 'Town'], Setting::get('site')['postalEntryAddress']);
    }

    public function test_the_migration_updates_only_a_saved_copy_of_the_old_default_address(): void
    {
        $migrate = fn () => (require database_path('migrations/2026_11_24_000001_update_postal_entry_address.php'))->up();
        $old = ['WDS Competitions – Free Entry', 'Knoll House', 'Knoll Road', 'Camberley', 'Surrey', 'GU15 3SY', 'United Kingdom'];

        Setting::put('site', ['postalEntryAddress' => $old, 'tradingName' => 'WDS Competitions']);
        $migrate();
        $this->assertSame(SettingsPayload::DEFAULTS['postalEntryAddress'], Setting::get('site')['postalEntryAddress']);
        $this->assertSame('WDS Originals Ltd', SettingsPayload::get()['postalEntryAddress'][0]);
        $this->assertSame('WDS Competitions', Setting::get('site')['tradingName'], 'other settings kept');

        Setting::put('site', ['postalEntryAddress' => ['PO Box 1', 'Town']]);
        $migrate();
        $this->assertSame(['PO Box 1', 'Town'], Setting::get('site')['postalEntryAddress'], 'an admin-set address is left alone');

        Setting::put('site', ['tradingName' => 'WDS Competitions']);
        $migrate();
        $this->assertArrayNotHasKey('postalEntryAddress', Setting::get('site'), 'nothing written when never saved');
        $this->assertSame(8, count(SettingsPayload::get()['postalEntryAddress']), 'the new default applies (8 lines, the most Settings allows)');
    }

    public function test_the_api_shows_the_postal_close(): void
    {
        $c = $this->competition();

        $this->getJson("/api/competitions/{$c->slug}")
            ->assertOk()
            ->assertJsonPath('data.postalClosesAt', Carbon::parse('2026-12-24 18:00:00')->toIso8601String())
            ->assertJsonPath('data.postalClosesAtCustom', null);
    }

    public function test_admin_can_set_a_postal_close_no_later_than_the_close(): void
    {
        $c = $this->competition();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->putJson("/api/admin/competitions/{$c->id}", ['closesAt' => '2026-12-24 18:00:00', 'postalClosesAt' => '2026-12-25 09:00:00'])
            ->assertStatus(422);
        $this->actingAs($admin)->putJson("/api/admin/competitions/{$c->id}", ['closesAt' => '2026-12-24 18:00:00', 'postalClosesAt' => '2026-12-19 09:00:00'])
            ->assertOk()
            ->assertJsonPath('data.postalClosesAt', Carbon::parse('2026-12-19 09:00:00')->toIso8601String());
    }
}
