<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CompetitionResource;
use App\Http\Resources\Money;
use App\Models\Competition;
use App\Models\CompetitionEvent;
use App\Services\CompetitionLauncher;
use App\Mail\CompetitionPostponed;
use App\Services\Draws\VerityDrawEngine;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Competitions are edited in plain English from Admin → Competitions, so Jason can change copy,
 * photos, prices and dates himself without touching code. Publishing puts a competition on the
 * Verity draw engine and is one way: after that the draw terms are locked.
 */
class CompetitionController extends Controller
{
    public function index()
    {
        return CompetitionResource::collection(Competition::orderByDesc('draw_at')->get());
    }

    public function show(Competition $competition)
    {
        return new CompetitionResource($competition);
    }


    public function store(Request $request)
    {
        // New competitions start as drafts: they go live only through publish().
        $competition = Competition::create(['status' => 'draft'] + $this->validated($request));

        return (new CompetitionResource($competition))->response()->setStatusCode(201);
    }

    public function update(Request $request, Competition $competition)
    {
        $data = $this->validated($request, $competition);
        if ($competition->isPublished()) {
            // Published = locked in on Verity: the terms that are part of the draw can't change. The
            // closing time only moves later, with a public reason (extend()). Status follows Verity.
            // After publishing, the random number tool is changed through Verity (Draws page) until entries close.
            foreach (['draw_tool_name', 'draw_tool_url'] as $col) {
                if (array_key_exists($col, $data) && ! self::same($competition->{$col}, $data[$col])) {
                    abort(422, 'Change the random number tool on the Draws page (until entries close): it\'s recorded on the draw\'s audit trail.');
                }
                unset($data[$col]);
            }
            foreach (self::LOCKED_AFTER_PUBLISH as $col => $label) {
                if (array_key_exists($col, $data) && ! self::same($competition->{$col}, $data[$col])) {
                    abort(422, "{$label} can't change after publishing: the draw is locked in.".($col === 'closes_at' ? ' Use "Extend closing time" to move it later.' : ''));
                }
                unset($data[$col]);
            }
            unset($data['status']);
        } elseif (isset($data['status']) && $data['status'] !== 'draft') {
            abort(422, 'Use Publish to make a competition coming soon or live: publishing locks the draw in.');
        }
        $competition->update($data);

        return new CompetitionResource($competition);
    }

    /**
     * One way: publishes on Verity, fixes the terms and the drand round. With a future opening time it becomes
     * "coming soon" (shown, not enterable) and opens on its own at that time. Without one, it opens at once,
     * and only if the admin confirmed that (openNow), which is recorded in the competition's history.
     */
    public function publish(Request $request, Competition $competition, VerityDrawEngine $verity)
    {
        $openNow = $request->boolean('openNow');
        // The competition page, the cards and the reveal screen all need a photo of the prize.
        if (! collect($competition->images ?? [])->filter(fn ($i) => ! empty($i['src']))->count()) {
            throw new \App\Exceptions\EntryException('Upload at least one photo of the prize (Photos, then Save) before publishing.');
        }
        // When the skill question is asked (config raffle.skill_question; off since Dec 2026), a paid competition
        // needs one before publishing; it's locked with the other terms when published.
        if (Competition::skillQuestionAsked() && ! $competition->isFree() && ! $competition->skillQuestion()) {
            throw new \App\Exceptions\EntryException('Add the skill question (the question, 3 or 4 answers, and which one is correct), then Save, before publishing. It is locked with the other terms.');
        }
        $wasDue = $competition->opens_at?->toIso8601String();
        $competition = $verity->publish($competition, $openNow);
        $comingSoon = $competition->status === 'coming_soon';
        CompetitionEvent::record($competition, $request->user(), $comingSoon ? 'published' : 'published_open_now',
            $comingSoon
                ? "Published as {$competition->verity_ref} by {$request->user()->email}: coming soon, opens {$competition->opensLabel()} (UK time)."
                : "Published as {$competition->verity_ref} and opened for entries immediately by {$request->user()->email} (confirmed).",
            ['verity_ref' => $competition->verity_ref, 'opens_at' => $competition->opens_at?->toIso8601String(), 'opens_at_before' => $wasDue, 'confirmed_open_now' => $openNow]);

        return (new CompetitionResource($competition))->additional(['message' => $comingSoon
            ? "Published as {$competition->verity_ref}: coming soon. It opens for entries on its own at {$competition->opensLabel()} (UK time). The draw is locked in."
            : "Published as {$competition->verity_ref} and open for entries now. The draw is locked in."]);
    }

    /** "Open now": a coming-soon competition opens for entries early (confirmed), and its launch email is queued. */
    public function open(Request $request, Competition $competition, CompetitionLauncher $launcher)
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Confirm that you want to open entries now.']);
        $r = $launcher->open($competition, $request->user());

        return (new CompetitionResource($r['competition']))->additional([
            'message' => "Open for entries now. The launch email is queued for {$r['queued']} ".Str::plural('person', $r['queued']).'.',
        ]);
    }

    /** Admin's history for the competition (newest first). */
    public function history(Competition $competition)
    {
        return response()->json(['data' => $competition->events()->with('user:id,email')->latest('id')->limit(100)->get()->map(fn ($e) => [
            'at' => $e->created_at->toIso8601String(),
            'action' => $e->action,
            'summary' => $e->summary,
            'by' => $e->user?->email,
        ])]);
    }

    /**
     * Postpone (emergency only; the terms forbid extending because of sales). Moves the close later through
     * Verity, which records it with the public reason on the draw's audit chain; the live draw moves by the
     * same amount; every entrant is emailed the new times and the reason; the page shows a notice.
     */
    public function extend(Request $request, Competition $competition, VerityDrawEngine $verity)
    {
        $d = $request->validate([
            'closesAt' => ['required', 'date', 'after:now'],
            'reason' => ['required', 'string', 'min:20', 'max:300'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm this is an emergency postponement, not low sales.']);
        $from = $competition->closes_at?->copy();
        $drawAt = $competition->draw_at?->copy();
        // A datetime-local value from the admin form is UK time; a full ISO string keeps its own offset.
        $competition = $verity->extend($competition, Carbon::parse($d['closesAt'], 'Europe/London'), trim($d['reason']));

        $shift = $from ? $competition->closes_at->getTimestamp() - $from->getTimestamp() : 0;
        $competition->update([
            'postponed_at' => now(),
            'postponed_from' => $from,
            'postponement_reason' => trim($d['reason']),
            'draw_at' => $drawAt && $shift > 0 ? $drawAt->addSeconds($shift) : $competition->draw_at,
        ]);

        $emails = $competition->tickets()->active()->whereNotNull('email')->distinct()->pluck('email');
        foreach ($emails as $email) {
            Mail::to($email)->queue(new CompetitionPostponed($competition));
        }

        return (new CompetitionResource($competition))->additional([
            'message' => "Postponed. The reason is on the public audit record, the page shows a notice, and {$emails->count()} ".\Illuminate\Support\Str::plural('entrant', $emails->count()).' '.($emails->count() === 1 ? 'is' : 'are').' being emailed.',
        ]);
    }

    /** Columns that are part of the published draw terms. */
    private const LOCKED_AFTER_PUBLISH = [
        'draw_method' => 'The draw method',
        'total_tickets' => 'The number of tickets', 'ticket_price_pence' => 'The ticket price', 'max_per_person' => 'The maximum per person',
        'closes_at' => 'The closing time', 'opens_at' => 'The opening time', 'title' => 'The title',
        'skill_question' => 'The skill question',
    ];

    private static function same(mixed $current, mixed $new): bool
    {
        if (is_array($current) || is_array($new)) {
            // MySQL stores JSON objects with its own key order, so compare with keys sorted.
            return json_encode(self::sortKeys($current)) === json_encode(self::sortKeys($new));
        }
        if ($current instanceof \DateTimeInterface || $new instanceof \DateTimeInterface) {
            return $current && $new && Carbon::parse($current)->equalTo(Carbon::parse($new));
        }

        return (string) $current === (string) $new;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }

    public function uploadImage(Request $request)
    {
        $request->validate(['image' => ['required', 'image', 'max:8192']]);
        $path = \App\Support\UploadedPhoto::store($request->file('image'), 'competitions');

        return response()->json(['src' => asset('storage/'.$path)]);
    }

    private function validated(Request $request, ?Competition $existing = null): array
    {
        $d = $request->validate([
            'title' => [$existing ? 'sometimes' : 'required', 'string', 'max:160'],
            'slug' => ['nullable', 'alpha_dash', 'max:160', Rule::unique('competitions', 'slug')->ignore($existing?->id)],
            'strapline' => ['nullable', 'string', 'max:300'],
            'category' => [$existing ? 'sometimes' : 'required', Rule::in(['cars', 'parts', 'cash', 'merch'])],
            'badge' => ['nullable', 'string', 'max:40'],
            // Not needed on create: a new competition is always a draft (store()); it goes live only through publish().
            'status' => ['sometimes', Rule::in($existing ? Competition::STATUSES : ['draft'])],
            'images' => ['array'], 'images.*.src' => ['required', 'string'], 'images.*.alt' => ['nullable', 'string', 'max:200'],
            'description' => ['array'], 'description.*' => ['string', 'max:3000'],
            'specs' => ['array'], 'specs.*.label' => ['required', 'string', 'max:60'], 'specs.*.value' => ['required', 'string', 'max:120'],
            // 0 = a free competition ("Enter free", one online entry per verified account, no bundles).
            'ticketPrice' => [$existing ? 'sometimes' : 'required', 'numeric', 'max:1000', function ($attr, $value, $fail) {
                if ((float) $value !== 0.0 && (float) $value < 0.1) {
                    $fail('The ticket price is 0 (free) or at least £0.10.');
                }
            }],
            'bundles' => ['array'], 'bundles.*.qty' => ['required', 'integer', 'min:2'], 'bundles.*.price' => ['required', 'numeric', 'min:0.1'],
            'totalTickets' => [$existing ? 'sometimes' : 'required', 'integer', 'min:1', 'max:1000000'],
            'maxPerPerson' => ['sometimes', 'nullable', 'integer', 'min:1'], // empty = no cap
            'cashAlternative' => ['nullable', 'numeric', 'min:0'],
            'buildVideoUrl' => ['nullable', 'url'],
            'opensAt' => ['nullable', 'date'], 'closesAt' => ['nullable', 'date'],
            // Empty = the close, the same deadline as online entries (Competition::postalClosesAt()).
            'postalClosesAt' => ['nullable', 'date', ...($request->filled('closesAt') ? ['before_or_equal:closesAt'] : [])],
            // Optional on a draft (dates not confirmed yet); publishing requires it.
            'drawAt' => ['sometimes', 'nullable', 'date', ...($request->filled('closesAt') && $request->filled('drawAt') ? ['after_or_equal:closesAt'] : [])],
            'postalEntryEnabled' => ['boolean'], 'eventSalesEnabled' => ['boolean'], 'sortOrder' => ['integer'],
            'drawMethod' => ['sometimes', Rule::in(Competition::DRAW_METHODS)], // physical = numbered tokens, no tool link
            // An external draw's random number tool (e.g. random.org): sealed with the entry list when entries close.
            'drawToolName' => ['sometimes', 'nullable', 'string', 'max:80', 'not_regex:/[|\x00-\x1f]/'],
            'drawToolUrl' => ['sometimes', 'nullable', 'url:https', 'max:300', 'not_regex:/[\s|]/'],
            // Paid competitions: a multiple-choice question asked at checkout (null = none yet; required to publish).
            'skillQuestion' => ['sometimes', 'nullable', 'array'],
            'skillQuestion.question' => ['required_with:skillQuestion', 'string', 'max:200'],
            'skillQuestion.options' => ['required_with:skillQuestion', 'array', 'min:3', 'max:4'],
            'skillQuestion.options.*' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
            'skillQuestion.correct' => ['required_with:skillQuestion', 'integer', 'min:0', function ($attr, $value, $fail) use ($request) {
                if ((int) $value >= count((array) $request->input('skillQuestion.options', []))) {
                    $fail('Choose which answer is correct.');
                }
            }],
        ], [
            'skillQuestion.options.min' => 'Give the skill question 3 or 4 answers.',
            'skillQuestion.options.max' => 'Give the skill question 3 or 4 answers.',
            'skillQuestion.options.*.required' => 'Fill in every answer (or remove the empty one).',
            'skillQuestion.options.*.distinct' => 'Each answer must be different.',
        ]);

        $map = [
            'title' => 'title', 'strapline' => 'strapline', 'category' => 'category', 'badge' => 'badge', 'status' => 'status',
            'images' => 'images', 'description' => 'description', 'specs' => 'specs', 'totalTickets' => 'total_tickets',
            'maxPerPerson' => 'max_per_person', 'buildVideoUrl' => 'build_video_url', 'opensAt' => 'opens_at',
            'closesAt' => 'closes_at', 'postalClosesAt' => 'postal_closes_at', 'drawAt' => 'draw_at', 'postalEntryEnabled' => 'postal_entry_enabled',
            'eventSalesEnabled' => 'event_sales_enabled', 'sortOrder' => 'sort_order', 'drawMethod' => 'draw_method', 'drawToolName' => 'draw_tool_name', 'drawToolUrl' => 'draw_tool_url',
        ];
        $out = [];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $d)) $out[$col] = $d[$in];
        }
        if (array_key_exists('skillQuestion', $d)) {
            $q = $d['skillQuestion'];
            $out['skill_question'] = $q ? [
                'question' => trim($q['question']),
                'options' => array_values(array_map(fn ($o) => trim((string) $o), $q['options'])),
                'correct' => (int) $q['correct'],
            ] : null;
        }
        if (array_key_exists('ticketPrice', $d)) $out['ticket_price_pence'] = Money::pence($d['ticketPrice']);
        if (array_key_exists('cashAlternative', $d)) $out['cash_alternative_pence'] = Money::pence($d['cashAlternative']);
        if (array_key_exists('bundles', $d)) {
            $out['bundles'] = collect($d['bundles'])->map(fn ($b) => ['qty' => (int) $b['qty'], 'price_pence' => Money::pence($b['price'])])->sortBy('qty')->values()->all();
        }
        $price = $out['ticket_price_pence'] ?? $existing?->ticket_price_pence;
        if ($price !== null && (int) $price === 0 && ! empty($out['bundles'] ?? $existing?->bundles)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['bundles' => 'A free competition has no bundles.']);
        }

        if (! $existing || array_key_exists('slug', $d)) {
            $out['slug'] = $d['slug'] ?? Str::slug($d['title'] ?? $existing?->title);
        }

        return $out;
    }
}
