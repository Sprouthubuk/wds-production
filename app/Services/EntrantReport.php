<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Entrants (read only). A person is one normalised email (LOWER(TRIM(email))) across online,
 * postal and event tickets. Only active tickets count: not withdrawn, and not in a fully refunded order.
 *
 * Everything is grouped in SQL: one grouped query over tickets joined to competitions gives one row per
 * person and competition; a second grouping over that gives one row per person with the flags the
 * summary and the filters use. PHP only sees one page of people (or the CSV's rows), never every ticket.
 */
class EntrantReport
{
    public const PER_PAGE = 50;

    /** The summary cards: the SQL condition on a person row for each. */
    public const SEGMENTS = [
        'freeOnly' => 'p.free_comps > 0 AND p.paid_comps = 0',
        'freeAndPaidOnline' => 'p.free_comps > 0 AND p.paid_bought > 0',
        'freeAndPaidPostalOnly' => 'p.free_comps > 0 AND p.paid_comps > 0 AND p.paid_bought = 0',
        'multiplePaid' => 'p.paid_comps > 1',
        'paidPostalOnly' => 'p.paid_comps > 0 AND p.paid_bought = 0',
        'paidOnlineAndPostal' => 'p.paid_bought > 0 AND p.paid_postal > 0',
        'paidNeverFree' => 'p.paid_comps > 0 AND p.free_comps = 0',
    ];

    public const SORTS = ['name' => 'ln.name', 'tickets' => 'p.tickets', 'spent' => 'spent', 'last' => 'p.last_at'];

    private const KEY = 'LOWER(TRIM(t.email))';

    /**
     * @param  array{from?:?Carbon, to?:?Carbon}  $range  limits the tickets (and paid orders) counted
     */
    private function base(array $range, ?string $search = null): Builder
    {
        $q = DB::table('tickets as t')
            ->join('competitions as c', 'c.id', '=', 't.competition_id')
            ->leftJoin('order_lines as ol', 'ol.id', '=', 't.order_line_id')
            ->leftJoin('orders as o', 'o.id', '=', 'ol.order_id')
            ->whereNull('t.withdrawn_at')
            ->where(fn ($w) => $w->whereNull('o.id')->orWhere('o.status', '!=', 'refunded'))
            ->groupByRaw(self::KEY.', t.competition_id, c.ticket_price_pence')
            ->selectRaw(self::KEY.' as pkey, t.competition_id as cid, CASE WHEN c.ticket_price_pence = 0 THEN 1 ELSE 0 END as is_free,'
                ." SUM(CASE WHEN t.channel = 'online' THEN 1 ELSE 0 END) as online,"
                ." SUM(CASE WHEN t.channel = 'postal' THEN 1 ELSE 0 END) as postal,"
                ." SUM(CASE WHEN t.channel = 'event' THEN 1 ELSE 0 END) as event,"
                .' COUNT(*) as n, MIN(t.created_at) as first_at, MAX(t.created_at) as last_at, MAX(t.id) as last_id');
        if ($search !== null) {
            // Any name they've used, not just the latest.
            $q->selectRaw('MAX(CASE WHEN LOWER(t.name) LIKE ? THEN 1 ELSE 0 END) as name_hit', ['%'.$search.'%']);
        }
        if (! empty($range['from'])) {
            $q->where('t.created_at', '>=', $range['from']);
        }
        if (! empty($range['to'])) {
            $q->where('t.created_at', '<=', $range['to']);
        }

        return $q;
    }

    /** One row per person, with the flags (free/paid competitions, routes) and the competition filters. */
    private function people(array $range, array $f = []): Builder
    {
        $search = isset($f['q']) && $f['q'] !== '' ? mb_strtolower($f['q']) : null;
        $q = DB::query()->fromSub($this->base($range, $search), 'b')->groupBy('b.pkey')
            ->selectRaw('b.pkey, SUM(b.n) as tickets, SUM(b.online) as online, SUM(b.postal) as postal, SUM(b.event) as event,'
                .' MIN(b.first_at) as first_at, MAX(b.last_at) as last_at, MAX(b.last_id) as last_id,'
                .' SUM(b.is_free) as free_comps, SUM(1 - b.is_free) as paid_comps,'
                .' SUM(CASE WHEN b.is_free = 0 THEN b.online + b.event ELSE 0 END) as paid_bought,'
                .' SUM(CASE WHEN b.is_free = 0 THEN b.postal ELSE 0 END) as paid_postal');
        if ($search !== null) {
            $q->selectRaw('MAX(b.name_hit) as name_hit');
        }
        $ids = array_values(array_unique(array_map('intval', $f['competitions'] ?? [])));
        if ($ids) {
            $q->selectRaw('SUM(CASE WHEN b.cid IN ('.implode(',', array_fill(0, count($ids), '?')).') THEN 1 ELSE 0 END) as in_sel', $ids);
        }
        if (! empty($f['has'])) {
            $q->selectRaw('SUM(CASE WHEN b.cid = ? THEN 1 ELSE 0 END) as has_x', [(int) $f['has']]);
        }
        if (! empty($f['not'])) {
            $q->selectRaw('SUM(CASE WHEN b.cid = ? THEN 1 ELSE 0 END) as has_y', [(int) $f['not']]);
        }

        return $q;
    }

    /** Net spend per person: paid orders (and refunded ones, at what's left after refunds). */
    private function spent(array $range): Builder
    {
        $q = DB::table('orders')->whereNotNull('paid_at')->whereIn('status', ['paid', 'refunded'])
            ->groupByRaw('LOWER(TRIM(email))')
            ->selectRaw('LOWER(TRIM(email)) as pkey, SUM(CAST(total_pence AS SIGNED)) - SUM(CAST(refunded_pence AS SIGNED)) as spent');
        if (! empty($range['from'])) {
            $q->where('paid_at', '>=', $range['from']);
        }
        if (! empty($range['to'])) {
            $q->where('paid_at', '<=', $range['to']);
        }

        return $q;
    }

    /** The filtered, sorted list of people (a query: paginate it, or get it all for the CSV). */
    public function query(array $f): Builder
    {
        $range = $this->range($f);
        $q = DB::query()->fromSub($this->people($range, $f), 'p')
            ->leftJoinSub($this->spent($range), 's', 's.pkey', '=', 'p.pkey')
            ->leftJoin('tickets as ln', 'ln.id', '=', 'p.last_id')
            ->select('p.pkey', 'p.tickets', 'p.first_at', 'p.last_at', 'ln.name')
            ->selectRaw('COALESCE(s.spent, 0) as spent');

        if (! empty($f['segment']) && isset(self::SEGMENTS[$f['segment']])) {
            $q->whereRaw(self::SEGMENTS[$f['segment']]);
        }
        $ids = array_values(array_unique(array_map('intval', $f['competitions'] ?? [])));
        if ($ids) {
            ($f['match'] ?? 'any') === 'all' ? $q->where('p.in_sel', '=', count($ids)) : $q->where('p.in_sel', '>', 0);
        }
        if (! empty($f['has'])) {
            $q->where('p.has_x', '>', 0);
        }
        if (! empty($f['not'])) {
            $q->where('p.has_y', '=', 0);
        }
        if ($routes = array_intersect($f['route'] ?? [], ['online', 'postal', 'event', 'free'])) {
            $q->where(function ($w) use ($routes) {
                foreach ($routes as $r) {
                    $w->orWhere($r === 'free' ? 'p.free_comps' : "p.{$r}", '>', 0);
                }
            });
        }
        if (isset($f['q']) && $f['q'] !== '') {
            $like = '%'.mb_strtolower($f['q']).'%';
            $q->where(fn ($w) => $w->where('p.pkey', 'like', $like)->orWhere('p.name_hit', '=', 1));
        }

        $sort = self::SORTS[$f['sort'] ?? ''] ?? 'p.last_at';
        $dir = ($f['dir'] ?? ($sort === 'ln.name' ? 'asc' : 'desc')) === 'asc' ? 'asc' : 'desc';

        return $q->orderBy($sort, $dir)->orderBy('p.pkey');
    }

    /** The summary cards (all competitions, all time, no filters). */
    public function summary(): array
    {
        $cols = collect(self::SEGMENTS)->map(fn ($sql, $key) => "SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END) as {$key}")->implode(', ');
        $row = (array) DB::query()->fromSub($this->people([]), 'p')->selectRaw("COUNT(*) as entrants, {$cols}")->first();

        return array_map('intval', ['entrants' => $row['entrants'] ?? 0] + array_map(fn ($k) => $row[$k] ?? 0, array_combine(array_keys(self::SEGMENTS), array_keys(self::SEGMENTS))));
    }

    /** Every competition with active entries: entrants and tickets per route (all time). */
    public function competitions(): Collection
    {
        $per = DB::query()->fromSub($this->base([]), 'b')->groupBy('b.cid')
            ->selectRaw('b.cid, COUNT(*) as entrants, SUM(b.online) as online, SUM(b.postal) as postal, SUM(b.event) as event');

        return DB::table('competitions as c')->joinSub($per, 'x', 'x.cid', '=', 'c.id')
            ->orderByDesc('c.draw_at')->orderByDesc('c.id')
            ->get(['c.id', 'c.title', 'c.slug', 'c.status', 'c.ticket_price_pence', 'x.entrants', 'x.online', 'x.postal', 'x.event'])
            ->map(fn ($c) => [
                'id' => (int) $c->id, 'title' => $c->title, 'slug' => $c->slug, 'status' => $c->status, 'free' => (int) $c->ticket_price_pence === 0,
                'entrants' => (int) $c->entrants, 'online' => (int) $c->online, 'postal' => (int) $c->postal, 'event' => (int) $c->event,
            ]);
    }

    /**
     * The rest of each row for these people: tickets per competition, account, phone and marketing consent.
     *
     * @param  Collection<int, \stdClass>  $rows  from query()
     * @return list<array<string, mixed>>
     */
    public function hydrate(Collection $rows, array $f): array
    {
        $keys = $rows->pluck('pkey')->all();
        if (! $keys) {
            return [];
        }
        $in = implode(',', array_fill(0, count($keys), '?'));

        $breakdown = [];
        $this->base($this->range($f))->whereRaw(self::KEY." IN ({$in})", $keys)->get()
            ->each(function ($b) use (&$breakdown) {
                $breakdown[$b->pkey][(int) $b->cid] = ['online' => (int) $b->online, 'postal' => (int) $b->postal, 'event' => (int) $b->event];
            });

        $users = DB::table('users')->whereRaw("LOWER(TRIM(email)) IN ({$in})", $keys)
            ->get(['id', 'email', 'phone', 'marketing_opt_in', 'self_excluded_until', 'suspended_at', 'closed_at'])
            ->keyBy(fn ($u) => mb_strtolower(trim($u->email)));
        $orders = DB::table('orders')->whereRaw("LOWER(TRIM(email)) IN ({$in})", $keys)->whereIn('status', ['paid', 'refunded'])
            ->orderBy('id')->get(['email', 'phone', 'user_id', 'marketing_opt_in']);
        $phones = $orders->whereNotNull('phone')->filter(fn ($o) => trim((string) $o->phone) !== '')->keyBy(fn ($o) => mb_strtolower(trim($o->email)));
        $guestOptIn = $orders->whereNull('user_id')->keyBy(fn ($o) => mb_strtolower(trim($o->email)));   // latest guest order wins
        $newsletter = DB::table('newsletter_subscribers')->whereRaw("LOWER(TRIM(email)) IN ({$in})", $keys)->whereNull('unsubscribed_at')
            ->pluck('email')->map(fn ($e) => mb_strtolower(trim($e)))->flip();

        return $rows->map(function ($r) use ($breakdown, $users, $phones, $guestOptIn, $newsletter) {
            $u = $users[$r->pkey] ?? null;

            return [
                'name' => $r->name,
                'email' => $r->pkey,
                'phone' => $u?->phone ?: ($phones[$r->pkey]->phone ?? null),
                'hasAccount' => $u !== null,
                'userId' => $u ? (int) $u->id : null,
                'marketing' => self::consents($r->pkey, $u, $guestOptIn, $newsletter),
                'tickets' => (int) $r->tickets,
                'spent' => \App\Http\Resources\Money::pounds((int) $r->spent),
                'firstAt' => Carbon::parse($r->first_at, 'UTC')->toIso8601String(),
                'lastAt' => Carbon::parse($r->last_at, 'UTC')->toIso8601String(),
                'competitions' => $breakdown[$r->pkey] ?? [],
            ];
        })->values()->all();
    }

    /**
     * Marketing consent, by the same rules as the Reports customers export: an account's own setting decides
     * (and never while self-excluded, suspended or closed); otherwise the latest guest order's tick or an
     * active newsletter sign-up.
     */
    private static function consents(string $email, ?object $user, Collection $guestOptIn, Collection $newsletter): bool
    {
        if ($user) {
            $blocked = ($user->self_excluded_until && Carbon::parse($user->self_excluded_until)->isFuture()) || $user->suspended_at || $user->closed_at;

            return (bool) $user->marketing_opt_in && ! $blocked;
        }

        return (bool) ($guestOptIn[$email]->marketing_opt_in ?? false) || isset($newsletter[$email]);
    }

    /** @return array{from?:?Carbon, to?:?Carbon} all time unless a date is given (whole UK days) */
    private function range(array $f): array
    {
        if (empty($f['from']) && empty($f['to'])) {
            return [];
        }
        [$from, $to] = ReportService::range($f['from'] ?? null, $f['to'] ?? null);

        return ['from' => empty($f['from']) ? null : $from, 'to' => empty($f['to']) ? null : $to];
    }
}
