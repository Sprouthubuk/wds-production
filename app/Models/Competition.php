<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Larastan reads these columns as strings; the casts make them dates/arrays.
 *
 * @property \Illuminate\Support\Carbon|null $opens_at
 * @property \Illuminate\Support\Carbon|null $closes_at
 * @property \Illuminate\Support\Carbon|null $postal_closes_at
 * @property \Illuminate\Support\Carbon|null $draw_at
 * @property array<int, array{src?: string, alt?: string}>|null $images
 * @property array<string, mixed>|null $skill_question (as saved; skillQuestion() returns it only when complete)
 */
class Competition extends Model
{
    protected $fillable = [
        'slug', 'title', 'strapline', 'category', 'badge', 'status', 'images', 'description', 'specs',
        'ticket_price_pence', 'bundles', 'total_tickets', 'max_per_person', 'cash_alternative_pence',
        'build_video_url', 'opens_at', 'closes_at', 'postal_closes_at', 'draw_at', 'postal_entry_enabled', 'event_sales_enabled', 'sort_order', 'draw_method', 'draw_tool_name', 'draw_tool_url',
        'verity_ref', 'verity_status', 'published_at', 'postponed_at', 'postponed_from', 'postponement_reason', 'instant_win',
        'skill_question',
    ];

    /** Verity draws on drand ("Close & draw now" on stream, or automatically at the closing time). */
    public const DRAW_VERITY = 'verity';

    /** Verity seals the entries; the winner is drawn on the livestream with a named random number generator and recorded. */
    public const DRAW_EXTERNAL = 'external';

    /**
     * Verity seals the entries; the winner is drawn by hand from numbered tokens on the livestream, with an
     * independent witness, and recorded. To Verity it's an external draw (spec §16.2) whose "tool" is this
     * method, sealed with the entry list at the close: no random number generator link to give.
     */
    public const DRAW_PHYSICAL = 'physical';

    /** The draw methods an admin can choose, in the order the form shows them. */
    public const DRAW_METHODS = [self::DRAW_VERITY, self::DRAW_EXTERNAL, self::DRAW_PHYSICAL];

    /** A physical draw's method, as sealed with the entry list (Verity needs a name and an https link: our description of it). */
    public const PHYSICAL_TOOL = ['name' => 'Physical draw (numbered tokens)', 'url' => 'https://wdscompetitions.co.uk/live-draws#physical-draw'];

    /** A free competition (ticket price £0): "Enter free", one online entry per verified account, no payment. */
    public function isFree(): bool
    {
        return (int) $this->ticket_price_pence === 0;
    }

    /** Drawn on the livestream from the list Verity sealed (a random number generator or numbered tokens). */
    public function drawsExternally(): bool
    {
        return in_array($this->draw_method ?? self::DRAW_VERITY, [self::DRAW_EXTERNAL, self::DRAW_PHYSICAL], true);
    }

    public function drawsPhysically(): bool
    {
        return ($this->draw_method ?? self::DRAW_VERITY) === self::DRAW_PHYSICAL;
    }

    /** The method as Verity knows it: verity or external (a physical draw is an external one). */
    public function engineDrawMethod(): string
    {
        return $this->drawsExternally() ? self::DRAW_EXTERNAL : self::DRAW_VERITY;
    }

    /** For an external draw, how the pick is made: "rng" (a random number generator) or "physical" (numbered tokens). */
    public function externalKind(): ?string
    {
        return $this->drawsExternally() ? ($this->drawsPhysically() ? 'physical' : 'rng') : null;
    }

    /** What every external draw's certificate and verify page says (the engine's verifiers say the same). */
    public const EXTERNAL_STATEMENT = 'Verity verified the sealed entry list and that the winning ticket was on it. The random selection was made externally on the linked livestream.';

    /** A physical draw's certificate and verify page. */
    public const PHYSICAL_STATEMENT = 'Drawn by hand from numbered tokens on a live stream, supervised by an independent witness. Verity verified the sealed entry list and that the winning ticket was on it.';

    public function drawStatement(): ?string
    {
        return match ($this->externalKind()) {
            'physical' => self::PHYSICAL_STATEMENT,
            'rng' => self::EXTERNAL_STATEMENT,
            default => null,
        };
    }

    /**
     * @return array{name:string, url:string}|null the random number tool an external draw will be picked with;
     *                                             for a physical draw, the method itself (no admin input)
     */
    public function drawTool(): ?array
    {
        if ($this->drawsPhysically()) {
            return self::PHYSICAL_TOOL;
        }

        return $this->draw_tool_name && $this->draw_tool_url ? ['name' => $this->draw_tool_name, 'url' => $this->draw_tool_url] : null;
    }

    /** Set (never saved) when a draft is shown through a preview link; see PublicController. */
    public bool $previewing = false;

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'description' => 'array',
            'specs' => 'array',
            'bundles' => 'array',
            'skill_question' => 'array',
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'postal_closes_at' => 'datetime',
            'draw_at' => 'datetime',
            'postponed_at' => 'datetime',
            'instant_win' => 'boolean', // none yet; credit cards are refused on these (CreditCardCap)
            'postponed_from' => 'datetime',
            'published_at' => 'datetime',
            'postal_entry_enabled' => 'boolean',
            'event_sales_enabled' => 'boolean',
        ];
    }

    public function tickets(): HasMany { return $this->hasMany(Ticket::class); }
    public function orderLines(): HasMany { return $this->hasMany(OrderLine::class); }
    public function postalEntries(): HasMany { return $this->hasMany(PostalEntry::class); }
    public function draws(): HasMany { return $this->hasMany(Draw::class); }
    /** @return HasMany<CompetitionEvent, $this> */
    public function events(): HasMany { return $this->hasMany(CompetitionEvent::class); }

    /**
     * draft: hidden (only its teaser, and a preview link). coming_soon: published on Verity with the terms
     * locked, shown with a countdown and "Notify me", not enterable until opens_at (competitions:open-due
     * or Admin's "Open now"). live: taking entries. closed / drawn: follow Verity.
     */
    public const STATUSES = ['draft', 'coming_soon', 'live', 'closed', 'drawn'];

    public function scopeVisible(Builder $q): Builder
    {
        return $q->whereIn('status', ['coming_soon', 'live', 'closed', 'drawn']);
    }

    public function isComingSoon(): bool
    {
        return $this->status === 'coming_soon';
    }

    /** The opening time in words (UK time), e.g. "Tuesday 1 December 2026, 9:00am". */
    public function opensLabel(): ?string
    {
        return $this->opens_at ? self::ukDeadline($this->opens_at) : null;
    }

    /**
     * Why this competition can't take entries YET (draft, coming soon, or its opening time still ahead), or
     * null. Every way in (checkout, payment, reconcile, free entry, postal, event sales, the basket quote and
     * TicketAllocator itself) uses this one message, so the API refuses whatever the page shows.
     */
    public function notOpenYetReason(): ?string
    {
        if ($this->status === 'draft' || ! $this->isPublished()) {
            return "{$this->title} isn't open for entries yet.";
        }
        if ($this->status === 'coming_soon' || $this->status === 'scheduled' || $this->opens_at?->isFuture()) {
            return $this->opens_at
                ? "{$this->title} isn't open yet: entries open {$this->opensLabel()} (UK time)."
                : "{$this->title} isn't open for entries yet.";
        }

        return null;
    }

    /** Open for entries right now. */
    public function isOpen(): bool
    {
        return $this->status === 'live'
            && (! $this->opens_at || ! $this->opens_at->isFuture())
            && (! $this->closes_at || $this->closes_at->isFuture())
            && $this->draw_at?->isFuture() === true;
    }

    /** Tickets held by pending (unpaid, unexpired) online orders. */
    public function reservedPending(): int
    {
        return (int) OrderLine::query()
            ->where('competition_id', $this->id)
            ->whereHas('order', fn ($q) => $q->where('status', 'pending')->where('reserved_until', '>', now()))
            ->sum('qty');
    }

    /** Published on the Verity draw engine: the draw is locked in (terms fixed, drand round committed). */
    public function isPublished(): bool
    {
        return $this->verity_ref !== null;
    }

    /**
     * The free postal route has the same deadline as online entry (free entry no less favourable than paid):
     * postal entries are accepted until closes_at. An admin can set an earlier postal_closes_at on a draft, but
     * by default there is none. The website and FAQs word the rule the same way (web/src/lib/postal.ts).
     */
    public const POSTAL_PARITY_RULE = 'Postal entries must be received before the closing date and time shown on the competition page. This is the same deadline as online entries.';

    /** The rejection reason for an envelope received after the competition closed (the default postal deadline). */
    public const POSTAL_LATE_REASON = 'Received after the competition closed';

    /** Free postal entry is the free route for paid competitions only: free ones are entered online (one per verified account). */
    /** Shown at checkout when a wrong answer is given: nothing is created and no payment is taken. */
    public const SKILL_WRONG = "That answer isn't right. Have another look and try again. No payment has been taken.";

    /**
     * Whether paid online entries are asked the skill question at all (config raffle.skill_question). Off: nobody
     * is asked, nothing is checked and publishing doesn't need one; stored questions and answers are left as they are.
     */
    public static function skillQuestionAsked(): bool
    {
        return (bool) config('raffle.skill_question', false);
    }

    /**
     * The checkout skill question (paid competitions only): a question with 3 or 4 answers, one of them correct.
     * Null on a free competition, while a draft has none yet, or when the question isn't asked at all
     * (skillQuestionAsked(); then the saved question stays in skill_question, untouched).
     *
     * @return array{question: string, options: list<string>, correct: int}|null
     */
    public function skillQuestion(): ?array
    {
        $q = $this->skill_question;
        if (! self::skillQuestionAsked() || $this->isFree() || ! is_array($q) || trim((string) ($q['question'] ?? '')) === '') {
            return null;
        }
        $options = array_values(array_map('strval', (array) ($q['options'] ?? [])));
        $correct = (int) ($q['correct'] ?? -1);
        if (count($options) < 3 || count($options) > 4 || ! array_key_exists($correct, $options)) {
            return null;
        }

        return ['question' => (string) $q['question'], 'options' => $options, 'correct' => $correct];
    }

    /** Whether an answer (the option's position, from 0) is the correct one. True when there's no question to answer. */
    public function skillAnswerIsCorrect(mixed $answer): bool
    {
        $q = $this->skillQuestion();
        if (! $q) {
            return true;
        }

        return is_numeric($answer) && (string) (int) $answer === (string) $answer && (int) $answer === $q['correct'];
    }

    public function hasPostalRoute(): bool
    {
        return ! $this->isFree() && (bool) $this->postal_entry_enabled;
    }

    /** Postal entries must be received by this moment: closes_at, or an earlier postal_closes_at if an admin set one. */
    public function postalClosesAt(): ?\Illuminate\Support\Carbon
    {
        return $this->postal_closes_at ?? $this->closes_at?->copy();
    }

    /** Whether postal entries close when the competition closes (the default), not at an earlier time of their own. */
    public function postalClosesWithCompetition(): bool
    {
        return $this->postal_closes_at === null || ($this->closes_at !== null && $this->postal_closes_at->gte($this->closes_at));
    }

    /** A moment as the site shows deadlines, in UK time: "Tuesday 22 December 2026, 7:00pm" (web: ukDateTime()). */
    public static function ukDeadline(\DateTimeInterface $at): string
    {
        return \Illuminate\Support\Carbon::instance($at)->copy()->timezone('Europe/London')->format('l j F Y, g:ia');
    }

    /**
     * The postal deadline in words, with the exact UK date and time, for emails (the website builds the same
     * sentence in web/src/lib/postal.ts): "Postal entries must be received before the closing date and time shown
     * on the competition page. This is the same deadline as online entries. It closes Thursday 24 December 2026,
     * 7:00pm (UK time)."
     */
    public function postalDeadlineSentence(): ?string
    {
        $by = $this->postalClosesAt();
        if (! $by) {
            return null;
        }
        $when = self::ukDeadline($by);

        return $this->postalClosesWithCompetition()
            ? self::POSTAL_PARITY_RULE." It closes {$when} (UK time)."
            : "Postal entries must be received by {$when} (UK time).";
    }

    public function available(): int
    {
        return max(0, $this->total_tickets - $this->tickets_allocated - $this->reservedPending());
    }
}
