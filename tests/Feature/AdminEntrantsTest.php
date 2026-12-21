<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin → Entrants: one row per person (normalised email), active tickets only, grouped in SQL.
 *
 * The data (a few hundred tickets):
 *  - free1   FREE online 1                                   → free only
 *  - free2   FREE online 1, BMW online 3 (paid £30)          → free + paid online
 *  - free3   FREE online 1, BMW postal 1                     → free + paid by post only
 *  - multi   BMW online 2 (+1 withdrawn), BC online 4 + postal 1 (BC order £40, £5 refunded)
 *  - post    BC postal 2 as "Post@Example.com" + 1 as " post@example.com"  → one person, postal only
 *  - refund  BMW online 5 in a refunded order                → not counted at all
 *  - bulk00…49  BMW online 5 each (paid £50); bulk00…24 also BC postal 2
 */
class AdminEntrantsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Competition $free;
    private Competition $bmw;
    private Competition $bc;
    /** @var array<int, int> */
    private array $next = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->free = $this->comp('Bedside engine table', 0);
        $this->bmw = $this->comp('BMW E46', 1000);
        $this->bc = $this->comp('BC Racing coilovers', 1000);
        $this->seedEntries();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function comp(string $title, int $price): Competition
    {
        return Competition::create([
            'slug' => Str::slug($title), 'title' => $title, 'category' => 'cars', 'status' => 'live', 'ticket_price_pence' => $price, 'bundles' => [],
            'total_tickets' => 2000, 'max_per_person' => null, 'closes_at' => '2026-12-24 19:00:00', 'draw_at' => '2026-12-24 19:30:00',
            'postal_entry_enabled' => $price > 0, 'event_sales_enabled' => false,
        ]);
    }

    /** Paid (or refunded) online order with $qty tickets; returns the tickets. */
    private function online(Competition $c, string $email, string $name, int $qty, string $status = 'paid', int $refunded = 0, ?string $phone = null): array
    {
        $total = $qty * (int) $c->ticket_price_pence;
        $order = Order::create([
            'reference' => 'WDS-'.Str::upper(Str::random(8)), 'access_key' => Str::random(40), 'email' => mb_strtolower(trim($email)), 'name' => $name, 'phone' => $phone,
            'channel' => 'online', 'status' => $status, 'subtotal_pence' => $total, 'total_pence' => $total, 'refunded_pence' => $refunded, 'paid_at' => now(),
        ]);
        $line = OrderLine::create(['order_id' => $order->id, 'competition_id' => $c->id, 'qty' => $qty, 'unit_price_pence' => $c->ticket_price_pence, 'line_total_pence' => $total]);

        return array_map(fn () => $this->ticket($c, 'online', $email, $name, ['order_line_id' => $line->id]), range(1, $qty));
    }

    private function postal(Competition $c, string $email, string $name, int $qty): void
    {
        for ($i = 0; $i < $qty; $i++) {
            $this->ticket($c, 'postal', $email, $name);
        }
    }

    private function ticket(Competition $c, string $channel, string $email, string $name, array $extra = []): Ticket
    {
        $this->next[$c->id] = ($this->next[$c->id] ?? 0) + 1;

        // Stored as given, so mixed casing and spaces are tested (the app normally lower-cases on the way in).
        return Ticket::create(['competition_id' => $c->id, 'number' => $this->next[$c->id], 'channel' => $channel, 'email' => $email, 'name' => $name] + $extra);
    }

    private function seedEntries(): void
    {
        $this->online($this->free, 'free1@example.com', 'Fay One', 1);
        $this->online($this->free, 'free2@example.com', 'Fred Two', 1);
        $this->online($this->bmw, 'free2@example.com', 'Fred Two', 3, phone: '07700 900002');
        $this->online($this->free, 'free3@example.com', 'Fran Three', 1);
        $this->postal($this->bmw, 'free3@example.com', 'Fran Three', 1);

        $this->online($this->bmw, 'multi@example.com', 'Max Multi', 2);
        $withdrawn = $this->online($this->bmw, 'multi@example.com', 'Max Multi', 1);
        $withdrawn[0]->update(['withdrawn_at' => now()]);
        $this->online($this->bc, 'multi@example.com', 'Max Multi', 4, refunded: 500);
        $this->postal($this->bc, 'multi@example.com', 'Max Multi', 1);

        Carbon::setTestNow('2026-12-11 09:00:00');
        $this->postal($this->bc, 'Post@Example.com', 'Pat Post', 2);
        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->postal($this->bc, ' post@example.com', 'Patricia Post', 1);   // most recent name
        Carbon::setTestNow('2026-12-10 12:00:00');

        $this->online($this->bmw, 'refund@example.com', 'Rae Refund', 5, status: 'refunded', refunded: 5000);

        for ($i = 0; $i < 50; $i++) {
            $email = sprintf('bulk%02d@example.com', $i);
            $this->online($this->bmw, $email, sprintf('Bulk Person %02d', $i), 5);
            if ($i < 25) {
                $this->postal($this->bc, $email, sprintf('Bulk Person %02d', $i), 2);
            }
        }
    }

    private function list(array $query = []): array
    {
        return $this->actingAs($this->admin)->getJson('/api/admin/entrants?'.http_build_query($query))->assertOk()->json();
    }

    /** Every row across all pages, keyed by email. */
    private function allRows(array $query = []): array
    {
        $rows = [];
        $page = 1;
        do {
            $res = $this->list($query + ['page' => $page]);
            foreach ($res['data'] as $r) {
                $rows[$r['email']] = $r;
            }
            $page++;
        } while ($page <= $res['meta']['lastPage']);

        return $rows;
    }

    public function test_there_are_a_few_hundred_tickets(): void
    {
        $this->assertGreaterThan(300, Ticket::count());
    }

    public function test_counts_per_person_and_per_competition_exclude_withdrawn_and_refunded_tickets(): void
    {
        $rows = $this->allRows();
        $this->assertCount(55, $rows, 'Refund-only person is not an entrant; Post@/post@ is one person');
        $this->assertArrayNotHasKey('refund@example.com', $rows);

        $multi = $rows['multi@example.com'];
        $this->assertSame(7, $multi['tickets']);
        $this->assertSame(['online' => 2, 'postal' => 0, 'event' => 0], $multi['competitions'][$this->bmw->id]);
        $this->assertSame(['online' => 4, 'postal' => 1, 'event' => 0], $multi['competitions'][$this->bc->id]);
        $this->assertArrayNotHasKey($this->free->id, $multi['competitions']);
        $this->assertSame(65.0, (float) $multi['spent'], '£20 + £10 (its ticket withdrawn, payment not refunded) + £40 - £5 refunded');

        $post = $rows['post@example.com'];
        $this->assertSame(3, $post['tickets']);
        $this->assertSame('Patricia Post', $post['name'], 'Most recent name used');
        $this->assertSame(['online' => 0, 'postal' => 3, 'event' => 0], $post['competitions'][$this->bc->id]);
        $this->assertSame('2026-12-11', substr($post['firstAt'], 0, 10));
        $this->assertSame('2026-12-12', substr($post['lastAt'], 0, 10));

        $this->assertSame(30.0, (float) $rows['free2@example.com']['spent']);
        $this->assertSame('07700 900002', $rows['free2@example.com']['phone']);
        $this->assertFalse($rows['free2@example.com']['hasAccount']);

        $comps = collect($this->list()['competitions'])->keyBy('id');
        $this->assertSame(['entrants' => 3, 'online' => 3, 'postal' => 0], array_intersect_key($comps[$this->free->id], ['entrants' => 1, 'online' => 1, 'postal' => 1]));
        $this->assertSame(['entrants' => 53, 'online' => 255, 'postal' => 1], array_intersect_key($comps[$this->bmw->id], ['entrants' => 1, 'online' => 1, 'postal' => 1]));
        $this->assertSame(['entrants' => 27, 'online' => 4, 'postal' => 54], array_intersect_key($comps[$this->bc->id], ['entrants' => 1, 'online' => 1, 'postal' => 1]));
    }

    public function test_the_summary_numbers(): void
    {
        $s = $this->list()['summary'];
        $this->assertSame([
            'entrants' => 55,
            'freeOnly' => 1,
            'freeAndPaidOnline' => 1,
            'freeAndPaidPostalOnly' => 1,
            'multiplePaid' => 26,
            'paidPostalOnly' => 2,
            'paidOnlineAndPostal' => 26,
            'paidNeverFree' => 52,
        ], $s);

        // Each card's segment filters the list to exactly those people.
        $this->assertSame(['free1@example.com'], array_keys($this->allRows(['segment' => 'freeOnly'])));
        $this->assertSame(['free2@example.com'], array_keys($this->allRows(['segment' => 'freeAndPaidOnline'])));
        $this->assertSame(['free3@example.com'], array_keys($this->allRows(['segment' => 'freeAndPaidPostalOnly'])));
        $this->assertEqualsCanonicalizing(['free3@example.com', 'post@example.com'], array_keys($this->allRows(['segment' => 'paidPostalOnly'])));
        foreach (['multiplePaid', 'paidOnlineAndPostal', 'paidNeverFree'] as $seg) {
            $this->assertCount($s[$seg], $this->allRows(['segment' => $seg]), $seg);
        }
        // The summary doesn't change with the list's filters.
        $this->assertSame($s, $this->list(['segment' => 'freeOnly', 'q' => 'nobody'])['summary']);
    }

    public function test_entered_x_but_not_y_and_the_other_filters(): void
    {
        // Entered BMW but not BC: free2, free3, bulk25…49.
        $rows = $this->allRows(['has' => $this->bmw->id, 'not' => $this->bc->id]);
        $this->assertCount(27, $rows);
        $this->assertArrayHasKey('free2@example.com', $rows);
        $this->assertArrayNotHasKey('multi@example.com', $rows);
        $this->assertArrayNotHasKey('bulk00@example.com', $rows);
        $this->assertArrayHasKey('bulk49@example.com', $rows);

        // Entered the paid BC but never the free one.
        $this->assertCount(27, $this->allRows(['has' => $this->bc->id, 'not' => $this->free->id]));

        // Competitions: any of / all of.
        $this->assertCount(55, $this->allRows(['competitions' => [$this->free->id, $this->bmw->id, $this->bc->id], 'match' => 'any']));
        $this->assertCount(26, $this->allRows(['competitions' => [$this->bmw->id, $this->bc->id], 'match' => 'all']));

        // Routes.
        $this->assertCount(3, $this->allRows(['route' => ['free']]));
        $this->assertCount(28, $this->allRows(['route' => ['postal']]));   // free3, multi, post, bulk00…24
        $this->assertCount(0, $this->allRows(['route' => ['event']]));

        // Search by name or email, any casing.
        $this->assertSame(['post@example.com'], array_keys($this->allRows(['q' => 'PATRICIA'])));
        $this->assertSame(['post@example.com'], array_keys($this->allRows(['q' => 'Post@EXAMPLE'])));

        // Date range (UK days): only tickets entered on 11–12 December.
        $rows = $this->allRows(['from' => '2026-12-11', 'to' => '2026-12-12']);
        $this->assertSame(['post@example.com'], array_keys($rows));
    }

    public function test_pagination_and_sorting(): void
    {
        $p1 = $this->list(['sort' => 'tickets', 'dir' => 'desc']);
        $this->assertCount(50, $p1['data']);
        $this->assertSame(['total' => 55, 'perPage' => 50, 'currentPage' => 1, 'lastPage' => 2], $p1['meta']);
        $this->assertSame([7, 'bulk00@example.com'], [$p1['data'][0]['tickets'], $p1['data'][0]['email']], 'Ties are broken by email');
        $this->assertCount(5, $this->list(['page' => 2])['data']);

        $this->assertSame('post@example.com', $this->list(['sort' => 'last', 'dir' => 'desc'])['data'][0]['email']);
        $this->assertSame('multi@example.com', $this->list(['sort' => 'spent', 'dir' => 'desc'])['data'][0]['email']);
        $this->assertSame('Bulk Person 00', $this->list(['sort' => 'name', 'dir' => 'asc'])['data'][0]['name']);
        $this->list(['sort' => 'email; drop table tickets'])['data'];   // unknown sort falls back safely
        $this->assertGreaterThan(0, Ticket::count());
    }

    public function test_account_and_marketing_consent_columns(): void
    {
        User::factory()->create(['email' => 'free1@example.com', 'marketing_opt_in' => true]);
        User::factory()->create(['email' => 'free2@example.com', 'marketing_opt_in' => false]);
        $rows = $this->allRows();
        $this->assertTrue($rows['free1@example.com']['hasAccount']);
        $this->assertTrue($rows['free1@example.com']['marketing']);
        $this->assertTrue($rows['free2@example.com']['hasAccount']);
        $this->assertFalse($rows['free2@example.com']['marketing']);
        $this->assertFalse($rows['free3@example.com']['marketing']);
        $this->assertNotNull($rows['free1@example.com']['userId']);
        // Nothing about cards, payments or ID files.
        $this->assertSame([], array_values(array_filter(array_keys($rows['free1@example.com']), fn ($k) => preg_match('/card|payment|verification|document|selfie/i', $k))));
    }

    public function test_the_csv_is_exactly_the_filtered_list_and_escapes_formulas(): void
    {
        $this->online($this->bmw, 'evil@example.com', '=HYPERLINK("http://x.test","click")', 1);
        Log::spy();
        $filters = ['has' => $this->bmw->id, 'not' => $this->bc->id, 'sort' => 'name', 'dir' => 'asc'];
        $list = array_values($this->allRows($filters));

        $res = $this->actingAs($this->admin)->get('/api/admin/entrants.csv?'.http_build_query($filters))->assertOk();
        $this->assertSame('attachment; filename=wds-entrants-2026-12-10.csv', $res->headers->get('Content-Disposition'));
        $csv = ltrim($res->streamedContent(), "\xEF\xBB\xBF");
        $lines = array_map(fn ($l) => str_getcsv($l, escape: ''), array_values(array_filter(explode("\n", $csv), fn ($l) => trim($l) !== '')));
        $head = array_shift($lines);

        $this->assertSame(['Name', 'Email', 'Phone', 'Account', 'Marketing consent', 'Total tickets', 'Total spent (GBP)', 'First entry (UK)', 'Last entry (UK)'], array_slice($head, 0, 9));
        foreach ([$this->free, $this->bmw, $this->bc] as $c) {
            $this->assertContains("{$c->title} online", $head);
            $this->assertContains("{$c->title} postal", $head);
        }
        $this->assertSame(count($list), count($lines));
        $this->assertSame(array_column($list, 'email'), array_column($lines, 1), 'Same people, same order, all pages');
        $bmwOnline = array_search("{$this->bmw->title} online", $head, true);
        foreach ($lines as $i => $line) {
            $this->assertSame((string) $list[$i]['tickets'], $line[5]);
            $this->assertSame(isset($list[$i]['competitions'][$this->bmw->id]) ? (string) $list[$i]['competitions'][$this->bmw->id]['online'] : '', $line[$bmwOnline]);
        }
        $evil = collect($lines)->firstWhere(1, 'evil@example.com');
        $this->assertSame('\'=HYPERLINK("http://x.test","click")', $evil[0]);

        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'Entrants CSV')
            && ($ctx['admin_id'] ?? null) === $this->admin->id && ($ctx['filters']['has'] ?? null) == $this->bmw->id && ($ctx['rows'] ?? null) === count($list))->once();
    }

    public function test_only_admins_can_see_it(): void
    {
        $this->getJson('/api/admin/entrants')->assertUnauthorized();
        $this->getJson('/api/admin/entrants.csv')->assertUnauthorized();
        $staff = User::factory()->create(['role' => 'staff']);
        $this->actingAs($staff)->getJson('/api/admin/entrants')->assertForbidden();
        $this->actingAs($staff)->getJson('/api/admin/entrants.csv')->assertForbidden();
        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($customer)->getJson('/api/admin/entrants')->assertForbidden();
    }

    public function test_it_groups_in_sql_without_loading_every_ticket(): void
    {
        DB::enableQueryLog();
        $this->list();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(12, count($queries), 'A fixed number of queries, not one per person or ticket');
        $this->assertNotEmpty(array_filter($queries, fn ($q) => stripos($q['query'], 'group by') !== false));
        $this->assertEmpty(array_filter($queries, fn ($q) => preg_match('/^select \* from "tickets"/i', $q['query'])), 'Never loads every ticket');
    }
}
