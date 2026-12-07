<?php

namespace App\Services;

use App\Exceptions\EntryException;
use App\Models\Competition;
use App\Models\CompetitionEvent;
use App\Models\User;
use App\Services\Draws\VerityDrawEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Sprouthub\Verity\Mail\PlainNotice;
use Sprouthub\Verity\Models\AuditEvent;

/**
 * Moves a published competition's postal deadline later, to the close, so free postal entry has the same deadline
 * as paid entry (competitions:amend-postal-close). It can only get more generous: never earlier, never past the
 * close, and only while entries are still open or haven't opened.
 *
 * Recorded openly, as an amended maximum is (PreOpeningAmendments): a competition.amended event on Verity's audit
 * chain, an email to the anchor recipients, an anchor, the competition's history in Admin, and the /verify page.
 * Verity itself has no postal deadline (it takes postal entries until it closes), so nothing in its own rows changes.
 */
class PostalCloseAmendments
{
    public function __construct(private VerityDrawEngine $verity, private PreOpeningAmendments $amendments) {}

    /**
     * Everything that stops moving this competition's postal deadline to its close, in words (empty = allowed).
     *
     * @return list<string>
     */
    public function problems(Competition $c): array
    {
        if (! $c->isPublished() || ! in_array($c->status, ['coming_soon', 'live'], true)) {
            return ["It's {$c->status}".($c->isPublished() ? '' : ' and not published').': only a published competition that is coming soon or live can be amended.'];
        }
        if (! $c->hasPostalRoute()) {
            return ['It has no free postal route.'];
        }
        if (! $c->closes_at?->isFuture()) {
            return ['Its closing time has passed.'];
        }
        $vc = $this->verity->verityCompetition($c);
        if (! in_array($vc->status, ['draft', 'live', 'paused'], true)) {
            return ["The draw engine has it as {$vc->status}: entries have closed."];
        }
        if ($c->postalClosesWithCompetition()) {
            return ['Postal entries already close when the competition closes ('.Competition::ukDeadline($c->closes_at).', UK time).'];
        }

        return [];
    }

    /** What stops any amendment being recorded and witnessed right now (empty = ready). */
    public function systemProblems(): array
    {
        return $this->amendments->systemProblems();
    }

    /** Move the postal deadline to the close, with its audit event and Admin's history, in one transaction. */
    public function apply(Competition $competition, string $reason, User $by): AuditEvent
    {
        $reason = PreOpeningAmendments::cleanReason($reason);
        if ($problems = $this->systemProblems()) {
            throw new EntryException(implode(' ', $problems));
        }

        return DB::transaction(function () use ($competition, $reason, $by) {
            // The lock every entry route (postal logging included) takes first.
            $c = Competition::query()->whereKey($competition->id)->lockForUpdate()->firstOrFail();
            if ($problems = $this->problems($c)) {
                throw new EntryException(implode(' ', $problems));
            }
            $from = $c->postal_closes_at->copy();
            $to = $c->closes_at->copy();
            $event = $this->verity->recordPostalCloseAmended($c, $from, $to, $reason, $by);
            // Empty = the close: an extension of the closing time then moves the postal deadline with it.
            $c->update(['postal_closes_at' => null]);
            CompetitionEvent::record($c, $by, 'terms_amended',
                self::publicSentence((array) $event->payload)." by {$by->email}. Audit record #{$event->seq}. Reason: {$reason}",
                ['field' => 'postal_closes_at', 'from' => $event->payload['from'], 'to' => $event->payload['to'], 'reason' => $reason,
                    'audit_seq' => (int) $event->seq, 'audit_hash' => $event->hash]);

            return $event;
        });
    }

    /** The witness email, sent straight away. False if it couldn't be sent. */
    public function emailWitnesses(AuditEvent $event, Competition $c): bool
    {
        try {
            Mail::to((array) config('verity.anchor_recipients'))->send(new PlainNotice("Verity audit record {$event->seq}", self::witnessText($event, $c)));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public static function witnessText(AuditEvent $event, Competition $c): string
    {
        $p = (array) $event->payload;

        return "Verity: postal deadline moved to the close for {$c->title} ({$c->verity_ref})\n\n"
            .self::publicSentence($p)."\n"
            ."Reason: {$p['reason']}\nBy: {$p['by']}\nAt: {$event->occurred_at}\nEntries at the time: {$p['entries']}\nCloses at: {$p['closes_at']}\n"
            ."Audit record: seq {$event->seq}, hash {$event->hash}\n\n"
            ."Keep this email. It shows free postal entry was given the same deadline as paid entry, openly.\n";
    }

    /**
     * As shown in Admin's history and on the public /verify page: "Postal deadline moved later, to the close:
     * Thursday 24 December 2026, 7:00pm UK time (was Tuesday 22 December 2026, 7:00pm)".
     *
     * @param  array<string, mixed>  $payload
     */
    public static function publicSentence(array $payload): string
    {
        $uk = fn ($iso) => Competition::ukDeadline(Carbon::parse((string) $iso));

        return "Postal deadline moved later, to the close: {$uk($payload['to'])} UK time (was {$uk($payload['from'])})";
    }
}
